<?php
/**
 * Monlam Studio WHMCS - "Updates" tab: shows the latest GitHub release, installs it, keeps the access token
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/Updater.php';

final class UpdatesPage
{
    const KV_TOKEN = 'update:token';
    const KV_CHECK = 'update:check';
    const KV_INSTALL = 'update:install';
    /** WHMCS's built-in "Full Administrator" role. */
    const FULL_ADMIN_ROLE = 1;

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function alert(string $level, string $text): string
    {
        return '<div class="alert alert-' . $level . '">' . self::e($text) . '</div>';
    }

    private static function log(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('Monlam Studio WHMCS: updates - ' . substr($message, 0, 400));
        }
    }

    /** Replacing code on the billing site is for full administrators only. Fails closed. */
    private static function allowed(): bool
    {
        try {
            $role = (int) \WHMCS\Database\Capsule::table('tbladmins')->where('id', Access::adminId())->value('roleid');
        } catch (\Throwable $e) {
            return false;
        }
        return $role === self::FULL_ADMIN_ROLE && Access::can('Configure Addon Modules');
    }

    private static function updater(): Updater
    {
        return new Updater(dirname(MONLAM_STUDIO_DIR), MONLAM_STUDIO_VERSION, self::token());
    }

    // ---- token: encrypted with WHMCS's encrypt(), never shown again ------------------------------------------------

    private static function token(): string
    {
        $stored = Kv::get(self::KV_TOKEN);
        $token = strpos($stored, 'e1:') === 0 && function_exists('decrypt') ? decrypt(substr($stored, 3)) : '';
        return is_string($token) && self::isToken($token) ? $token : '';
    }

    private static function isToken(string $token): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_]{20,255}$/D', $token);
    }

    private static function saveToken(string $token): void
    {
        if (!function_exists('encrypt') || !function_exists('decrypt')) {
            throw new UpdateError('WHMCS encryption is unavailable; the token was not saved.');
        }
        $sealed = encrypt($token);
        if (decrypt($sealed) !== $token) {
            throw new UpdateError('WHMCS encryption failed its self-test; the token was not saved.');
        }
        Kv::set(self::KV_TOKEN, 'e1:' . $sealed);
    }

    // ---- checking ------------------------------------------------------------------------------------------------

    private static function stored(string $key): array
    {
        $data = json_decode(Kv::get($key), true);
        return is_array($data) ? $data : array();
    }

    private static function store(string $key, array $data): void
    {
        Kv::set($key, (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
    }

    /** Asks GitHub and remembers the answer. */
    private static function check(): void
    {
        $result = array('at' => date('Y-m-d H:i'), 'error' => '');
        try {
            $latest = self::updater()->latest();
            $result += array('version' => $latest['version'], 'published' => substr($latest['published'], 0, 10), 'notes' => mb_substr($latest['notes'], 0, 5000, 'UTF-8'));
        } catch (UpdateError $e) {
            $result['error'] = $e->getMessage();
            $result += self::stored(self::KV_CHECK); // a passing network problem does not hide a version already found
        }
        self::store(self::KV_CHECK, $result);
    }

    public static function dailyCheck(): void
    {
        if (Kv::tableExists()) {
            self::check();
        }
    }

    /** The newer version found by the last check, or ''. */
    public static function available(): string
    {
        $version = (string) (self::stored(self::KV_CHECK)['version'] ?? '');
        return $version !== '' && version_compare($version, MONLAM_STUDIO_VERSION, '>') ? $version : '';
    }

    // ---- page ----------------------------------------------------------------------------------------------------

    private static function perform(array $in, string $link): string
    {
        try {
            $tokenOk = function_exists('check_token') && check_token('WHMCS.admin.default');
        } catch (\Throwable $e) {
            $tokenOk = false;
        }
        if (!$tokenOk) {
            return self::alert('danger', 'Security token invalid or expired. Reload the page and try again.');
        }
        if (!self::allowed()) {
            return self::alert('danger', 'Only administrators with the Full Administrator role can do this.');
        }
        $admin = ' by admin #' . Access::adminId();
        try {
            switch ((string) $in['monlam_update_action']) {
                case 'check':
                    self::check();
                    return '';
                case 'save_token':
                    $token = is_string($in['github_token'] ?? null) ? trim($in['github_token']) : '';
                    if (!self::isToken($token)) {
                        return self::alert('danger', 'That does not look like a GitHub token. Copy the whole value, which starts with github_pat_.');
                    }
                    self::saveToken($token);
                    self::log('GitHub token saved' . $admin);
                    self::check();
                    return self::alert('success', 'Token saved.');
                case 'remove_token':
                    Kv::set(self::KV_TOKEN, '');
                    self::log('GitHub token removed' . $admin);
                    return self::alert('success', 'Token removed.');
                case 'install':
                    return self::install(is_string($in['version'] ?? null) ? $in['version'] : '', $admin, $link);
            }
        } catch (UpdateError $e) {
            return self::alert('danger', $e->getMessage());
        }
        return self::alert('danger', 'Unknown action.');
    }

    private static function install(string $version, string $admin, string $link): string
    {
        @set_time_limit(300);
        ignore_user_abort(true); // closing the tab must not stop the update half-way
        try {
            $done = self::updater()->install($version);
        } catch (UpdateError $e) {
            self::log('update from ' . MONLAM_STUDIO_VERSION . ' to ' . $version . ' failed' . $admin . ': ' . $e->getMessage());
            throw $e;
        }
        self::log('updated from ' . MONLAM_STUDIO_VERSION . ' to ' . $done['version'] . $admin . '; backup ' . $done['backup']);
        self::store(self::KV_INSTALL, array('at' => date('Y-m-d H:i'), 'from' => MONLAM_STUDIO_VERSION, 'to' => $done['version'], 'backup' => $done['backup']));
        // This request still runs the old code. WHMCS calls the addon's upgrade function when the page is opened next, so open it right away.
        return self::alert('success', 'Version ' . $done['version'] . ' is installed. Finishing the update...')
            . '<p><a class="btn btn-primary" href="' . self::e($link) . '">Finish update</a></p>'
            . '<script>setTimeout(function(){location.replace(' . json_encode($link, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');},2500);</script>';
    }

    private static function form(string $action, string $fields, string $button, string $class, string $confirm = ''): string
    {
        $token = function_exists('generate_token') ? (string) generate_token('plain') : '';
        return '<form method="post" class="form-inline" style="display:inline-block"' . ($confirm === '' ? '' : ' onsubmit="if(!confirm(\'' . self::e($confirm) . '\')){return false;}var b=this.querySelector(\'button\');b.disabled=true;b.textContent=\'Working...\';"') . '>'
            . '<input type="hidden" name="token" value="' . self::e($token) . '"><input type="hidden" name="monlam_update_action" value="' . self::e($action) . '">'
            . $fields . '<button type="submit" class="btn btn-sm btn-' . $class . '">' . self::e($button) . '</button></form> ';
    }

    public static function render(string $base): string
    {
        $link = $base . '&feature=updates';
        $out = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['monlam_update_action'])) {
            $out = self::perform($_POST, $link);
            if (strpos($out, '<script>') !== false) {
                return $out;
            }
        }
        $allowed = self::allowed();
        $check = self::stored(self::KV_CHECK);
        $install = self::stored(self::KV_INSTALL);
        $available = self::available();
        $problems = self::updater()->problems();

        if (($check['error'] ?? '') !== '') {
            $out .= self::alert('warning', 'Last check: ' . $check['error']);
        }
        if ($available !== '') {
            $out .= '<div class="panel panel-primary"><div class="panel-heading"><strong>Version ' . self::e($available) . ' is available</strong>'
                . (($check['published'] ?? '') !== '' ? ' (published ' . self::e($check['published']) . ')' : '') . '</div><div class="panel-body">'
                . (trim((string) ($check['notes'] ?? '')) !== '' ? '<div style="white-space:pre-wrap;max-height:300px;overflow:auto;margin-bottom:12px">' . self::e($check['notes']) . '</div>' : '')
                . ($allowed && !$problems
                    ? self::form('install', '<input type="hidden" name="version" value="' . self::e($available) . '">', 'Update now', 'success', 'Install version ' . $available . ' now? The current version is backed up first.')
                    : '')
                . '</div></div>';
        }
        foreach ($problems as $problem) {
            $out .= self::alert('warning', 'One-click updates are not possible here: ' . $problem);
        }
        if (!$allowed) {
            $out .= self::alert('info', 'Only administrators with the Full Administrator role can check for updates, install them or change the token.');
        }
        $out .= '<table class="table" style="max-width:760px"><tbody><tr><td style="width:200px"><strong>Installed version</strong></td><td>' . self::e(MONLAM_STUDIO_VERSION)
            . ($available === '' && ($check['version'] ?? '') !== '' ? ' <span class="label label-success">up to date</span>' : '') . '</td></tr>'
            . '<tr><td><strong>Last check</strong><br><span class="text-muted small">Runs daily with the WHMCS cron</span></td><td>' . self::e($check['at'] ?? 'never') . ' '
            . ($allowed ? self::form('check', '', 'Check now', 'default') : '') . '</td></tr>';
        if ($install) {
            $out .= '<tr><td><strong>Last update</strong></td><td>' . self::e($install['at'] . ', ' . $install['from'] . ' to ' . $install['to']) . '<br><span class="text-muted small">Backup: modules/addons/'
                . self::e(Updater::BACKUPS . '/' . $install['backup']) . '. To go back, extract it in the WHMCS folder.</span></td></tr>';
        }
        if ($allowed) {
            $saved = self::token() !== '';
            $out .= '<tr><td><strong>GitHub access token</strong><br><span class="text-muted small">Needed while the repository is private</span></td><td><p>'
                . ($saved ? '<span class="label label-success">saved, encrypted</span>' : (Kv::get(self::KV_TOKEN) !== '' ? '<span class="label label-danger">unreadable, save it again</span>' : '<span class="label label-default">none</span>')) . '</p>'
                . self::form('save_token', '<input type="password" name="github_token" class="form-control input-sm" style="width:320px" autocomplete="new-password" placeholder="github_pat_..."> ', $saved ? 'Replace' : 'Save', 'primary')
                . ($saved ? self::form('remove_token', '', 'Remove', 'default') : '')
                . '<p class="text-muted small" style="margin-top:6px">Use a fine-grained token limited to ' . self::e(Updater::REPO) . ' with Contents: Read-only. It is sent only to api.github.com.</p></td></tr>';
        }
        return $out . '</tbody></table>';
    }
}
