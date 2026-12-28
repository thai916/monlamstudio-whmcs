<?php
/**
 * Monlam Studio WHMCS - installs a newer release from GitHub: download, verify, back up, swap folders.
 * No database access and no WHMCS calls; UpdatesPage supplies the token and stores the results.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Its message is written for the administrator and never contains the token. */
final class UpdateError extends \RuntimeException
{
}

final class Updater
{
    const REPO = 'thai916/monlamstudio-whmcs';
    const API_HOST = 'api.github.com';
    const MAIN = 'monlam_studio_whmcs';
    /** Forwards payment links already sent and the Razorpay webhook. Files are updated in place; nothing is ever removed. */
    const STUB = 'monlam_whmcssuite';
    const BACKUPS = 'monlam_studio_whmcs_backups';
    const KEEP_BACKUPS = 3;
    const MAX_DOWNLOAD = 20971520;
    const MAX_UNPACKED = 104857600;
    const MAX_ENTRIES = 5000;
    /** Without these the addon, or an address in use outside WHMCS, would stop working. */
    const REQUIRED = array('monlam_studio_whmcs.php', 'hooks.php', 'core/bootstrap.php', 'pay.php', 'webhook.php', 'billing.php');

    private $addonsDir;
    private $current;
    private $token;
    private $transport;

    /**
     * @param callable|null $transport function (string $url, string[] $headers, ?string $saveTo): array [int status, string body, string location]
     */
    public function __construct(string $addonsDir, string $currentVersion, string $token = '', ?callable $transport = null)
    {
        $this->addonsDir = rtrim(str_replace('\\', '/', $addonsDir), '/');
        $this->current = $currentVersion;
        $this->token = $token;
        $this->transport = $transport !== null ? $transport : array(__CLASS__, 'curl');
    }

    /** "v0.6" and "0.6.0" both give "0.6.0"; anything else gives ''. */
    public static function normaliseVersion(string $tag): string
    {
        if (!preg_match('/^v?(\d{1,5})\.(\d{1,5})(?:\.(\d{1,5}))?$/iD', trim($tag), $m)) {
            return '';
        }
        return (int) $m[1] . '.' . (int) $m[2] . '.' . (isset($m[3]) ? (int) $m[3] : 0);
    }

    // ---- GitHub -------------------------------------------------------------------------------------------------

    /**
     * The release marked "Latest" on GitHub (never a draft or pre-release).
     * @return array version, tag, notes, published, and asset (id, name, size, sha256) or null when this version is not newer
     */
    public function latest(): array
    {
        list($status, $body) = $this->request('/repos/' . self::REPO . '/releases/latest', 'application/vnd.github+json');
        if ($status === 404) {
            // GitHub gives the same answer for "no release yet" and "you may not see this repository"
            list($repoStatus) = $this->request('/repos/' . self::REPO, 'application/vnd.github+json');
            if ($repoStatus === 200) {
                throw new UpdateError('No release has been published on GitHub yet.');
            }
            throw new UpdateError($this->token === ''
                ? 'GitHub did not show the repository. If it is private, save an access token below.'
                : 'GitHub did not show the repository. The token must be allowed to read ' . self::REPO . ' (Contents: Read-only).');
        }
        $release = json_decode($body, true);
        if ($status !== 200 || !is_array($release) || !is_string($release['tag_name'] ?? null)) {
            throw new UpdateError('Unexpected answer from GitHub (HTTP ' . $status . '). Try again later.');
        }
        $version = self::normaliseVersion($release['tag_name']);
        if ($version === '') {
            throw new UpdateError('The latest release has the tag "' . substr($release['tag_name'], 0, 60) . '". Tags must look like v0.6.0.');
        }
        return array(
            'version' => $version,
            'tag' => $release['tag_name'],
            'notes' => is_string($release['body'] ?? null) ? $release['body'] : '',
            'published' => is_string($release['published_at'] ?? null) ? $release['published_at'] : '',
            'asset' => version_compare($version, $this->current, '>') ? self::pickAsset($release) : null,
        );
    }

    private static function pickAsset(array $release): array
    {
        $found = array();
        foreach (is_array($release['assets'] ?? null) ? $release['assets'] : array() as $asset) {
            if (is_string($asset['name'] ?? null) && preg_match('/^' . self::MAIN . '.*\.zip$/iD', $asset['name'])) {
                $found[] = $asset;
            }
        }
        $tag = $release['tag_name'];
        if (count($found) !== 1) {
            throw new UpdateError('Release ' . $tag . ' must have exactly one file named ' . self::MAIN . '<version>.zip attached; it has ' . count($found) . '.');
        }
        $asset = $found[0];
        if (!is_string($asset['digest'] ?? null) || !preg_match('/^sha256:([a-f0-9]{64})$/D', $asset['digest'], $m)) {
            throw new UpdateError('GitHub has no checksum for the file of release ' . $tag . '. Delete the file from the release and attach it again.');
        }
        if ((int) ($asset['size'] ?? 0) < 1 || (int) $asset['size'] > self::MAX_DOWNLOAD) {
            throw new UpdateError('The file of release ' . $tag . ' has an unexpected size.');
        }
        return array('id' => (int) $asset['id'], 'name' => $asset['name'], 'size' => (int) $asset['size'], 'sha256' => $m[1]);
    }

    /** Follows redirects itself, so that the token only ever goes to api.github.com. @return array [int status, string body] */
    private function request(string $path, string $accept, ?string $saveTo = null): array
    {
        $url = 'https://' . self::API_HOST . $path;
        for ($hop = 0; $hop < 5; $hop++) {
            $parts = parse_url($url);
            $host = strtolower((string) ($parts['host'] ?? ''));
            $isApi = $host === self::API_HOST;
            if (($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user']) || (!$isApi && !preg_match('/^[a-z0-9-]+\.githubusercontent\.com$/D', $host))) {
                throw new UpdateError('GitHub pointed to an unexpected address; nothing was downloaded from there.');
            }
            $headers = array('User-Agent: monlam-studio-whmcs-updater');
            if ($isApi) {
                $headers[] = 'Accept: ' . $accept;
                $headers[] = 'X-GitHub-Api-Version: 2022-11-28';
                if ($this->token !== '') {
                    $headers[] = 'Authorization: Bearer ' . $this->token;
                }
            }
            list($status, $body, $location) = call_user_func($this->transport, $url, $headers, $saveTo);
            if (in_array($status, array(301, 302, 303, 307, 308), true)) {
                $url = (string) $location;
                continue;
            }
            if ($status === 401) {
                throw new UpdateError('GitHub refused the access token. It may have expired or been revoked: create a new one and save it below.');
            }
            if ($status === 403 || $status === 429) {
                throw new UpdateError('GitHub refused the request (HTTP ' . $status . '): too many requests from this server, or the token may not read this repository. Try again in an hour.');
            }
            return array((int) $status, (string) $body);
        }
        throw new UpdateError('GitHub redirected too often.');
    }

    /** One HTTPS request without following redirects. */
    public static function curl(string $url, array $headers, ?string $saveTo): array
    {
        $file = null;
        if ($saveTo !== null) {
            $file = @fopen($saveTo, 'wb');
            if ($file === false) {
                throw new UpdateError('The download could not be saved on this server.');
            }
        }
        $body = '';
        $received = 0;
        $location = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $saveTo === null ? 15 : 90,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$location) {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$body, &$received, $file) {
                $received += strlen($data);
                if ($received > Updater::MAX_DOWNLOAD) {
                    return 0; // makes curl stop with an error
                }
                if ($file !== null) {
                    return (int) fwrite($file, $data);
                }
                $body .= $data;
                return strlen($data);
            },
        ));
        $ok = curl_exec($ch);
        $error = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($file !== null) {
            $ok = fclose($file) && $ok;
        }
        if (!$ok) {
            throw new UpdateError('GitHub could not be reached or the transfer broke off (curl error ' . $error . '). Check that this server may connect to api.github.com, then try again.');
        }
        return array($status, $body, $location);
    }

    // ---- installation -------------------------------------------------------------------------------------------

    /** @return string[] reasons why this server cannot update itself; empty when it can */
    public function problems(): array
    {
        $live = $this->addonsDir . '/' . self::MAIN;
        $out = array();
        if (!extension_loaded('curl')) {
            $out[] = 'The PHP extension "curl" is missing.';
        }
        if (!class_exists('ZipArchive')) {
            $out[] = 'The PHP extension "zip" is missing.';
        }
        if (is_link($live) || file_exists($live . '/.git')) {
            $out[] = 'The addon folder is a link or a Git checkout (a developer copy). Update it with Git.';
        }
        foreach (array('', '/' . self::MAIN, '/' . self::STUB, '/' . self::BACKUPS) as $dir) {
            $path = $this->addonsDir . $dir;
            if (file_exists($path) && !is_writable($path)) {
                $out[] = 'WHMCS may not write to the folder modules/addons' . $dir . '. Ask your hosting provider to make it writable for PHP.';
            }
        }
        return $out;
    }

    /**
     * Installs the latest release. Until the swap nothing in use is touched; a failing swap is undone.
     * @param string $expected the version the administrator confirmed
     * @return array version, backup (file name)
     */
    public function install(string $expected): array
    {
        $problems = $this->problems();
        if ($problems) {
            throw new UpdateError(implode(' ', $problems));
        }
        $release = $this->latest();
        if ($release['asset'] === null) {
            throw new UpdateError('Version ' . $this->current . ' is already the latest.');
        }
        if ($release['version'] !== $expected) {
            throw new UpdateError('A different version (' . $release['version'] . ') is now the latest. Check its notes and confirm again.');
        }
        $backups = $this->addonsDir . '/' . self::BACKUPS;
        self::makeDir($backups);
        self::write($backups . '/index.php', "<?php\n// Silence is golden.\n");
        self::write($backups . '/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        $lock = @fopen($backups . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new UpdateError('Another update is running. Wait a minute and reload this page.');
        }
        try {
            foreach (glob($backups . '/.work-*', GLOB_ONLYDIR) ?: array() as $stale) {
                self::removeTree($stale); // left behind by an interrupted update
            }
            return $this->installLocked($release, $backups);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function installLocked(array $release, string $backups): array
    {
        $work = $backups . '/.work-' . bin2hex(random_bytes(8));
        self::makeDir($work);
        $keepWork = false;
        try {
            $package = $work . '/package.zip';
            $asset = $release['asset'];
            list($status) = $this->request('/repos/' . self::REPO . '/releases/assets/' . $asset['id'], 'application/octet-stream', $package);
            if ($status !== 200) {
                throw new UpdateError('The download failed (HTTP ' . $status . '). Nothing was changed.');
            }
            clearstatcache();
            if (filesize($package) !== $asset['size'] || !hash_equals($asset['sha256'], (string) hash_file('sha256', $package))) {
                throw new UpdateError('The downloaded file does not match the checksum from GitHub. Nothing was changed; try again.');
            }
            self::unpack($package, $work . '/new');
            self::checkPackage($work . '/new', $release['version']);
            $backup = $this->backUp($backups);
            $this->swap($work, $keepWork);
        } finally {
            if (!$keepWork) {
                self::removeTree($work);
            }
        }
        self::refreshOpcache($this->addonsDir . '/' . self::MAIN);
        self::refreshOpcache($this->addonsDir . '/' . self::STUB);
        self::pruneBackups($backups);
        return array('version' => $release['version'], 'backup' => $backup);
    }

    private static function unpack(string $package, string $target): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($package) !== true || $zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new UpdateError('The release file is not a usable ZIP. Nothing was changed.');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = $stat === false ? '' : (string) $stat['name'];
            // every path segment must start with a normal character or a single dot, which rules out ".." and absolute paths
            if (!preg_match('#^modules/(addons/((' . self::MAIN . '|' . self::STUB . ')/((\.?[A-Za-z0-9_][A-Za-z0-9._ -]*/)*(\.?[A-Za-z0-9_][A-Za-z0-9._ -]*)?)?)?)?$#D', $name, $m)) {
                throw new UpdateError('The release file contains an unexpected path (' . substr($name, 0, 80) . '). Nothing was changed.');
            }
            if (substr($name, -1) === '/') {
                continue;
            }
            $total += (int) $stat['size'];
            if ($total > self::MAX_UNPACKED) {
                throw new UpdateError('The release file is unexpectedly large. Nothing was changed.');
            }
            $content = $zip->getFromIndex($i);
            if ($content === false) {
                throw new UpdateError('The release file is damaged. Nothing was changed.');
            }
            $file = $target . '/' . substr($name, strlen('modules/addons/'));
            self::makeDir(dirname($file));
            self::write($file, $content);
        }
        $zip->close();
    }

    private static function checkPackage(string $new, string $version): void
    {
        foreach (self::REQUIRED as $file) {
            if (!is_file($new . '/' . self::MAIN . '/' . $file)) {
                throw new UpdateError('The release file has no ' . self::MAIN . '/' . $file . '. Nothing was changed.');
            }
        }
        $bootstrap = (string) file_get_contents($new . '/' . self::MAIN . '/core/bootstrap.php');
        $found = preg_match("/define\('MONLAM_STUDIO_VERSION', '([0-9.]+)'\)/", $bootstrap, $m) ? $m[1] : 'unknown';
        if ($found !== $version) {
            throw new UpdateError('The release is tagged ' . $version . ' but its file contains version ' . $found . '. Nothing was changed.');
        }
        foreach (self::files($new) as $rel) {
            if (substr($rel, -4) !== '.php') {
                continue;
            }
            try {
                token_get_all((string) file_get_contents($new . '/' . $rel), TOKEN_PARSE);
            } catch (\ParseError $e) {
                throw new UpdateError('The new version does not run on this server\'s PHP ' . PHP_VERSION . ' (' . $rel . ', line ' . $e->getLine() . '). Nothing was changed.');
            }
        }
    }

    /** One ZIP laid out like a release, so extracting it in the WHMCS folder restores this version. */
    private function backUp(string $backups): string
    {
        $name = self::MAIN . $this->current . '-' . date('Ymd-His') . '.zip';
        $zip = new \ZipArchive();
        $ok = $zip->open($backups . '/' . $name, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true;
        $count = 0;
        foreach (array(self::MAIN, self::STUB) as $dir) {
            foreach (self::files($this->addonsDir . '/' . $dir) as $rel) {
                $ok = $ok && $zip->addFile($this->addonsDir . '/' . $dir . '/' . $rel, 'modules/addons/' . $dir . '/' . $rel);
                $count++;
            }
        }
        $ok = $ok && @$zip->close();
        $check = new \ZipArchive();
        if (!$ok || $check->open($backups . '/' . $name, \ZipArchive::CHECKCONS) !== true || $check->numFiles !== $count) {
            @unlink($backups . '/' . $name);
            throw new UpdateError('The current version could not be backed up (is the disk full?). Nothing was changed.');
        }
        $check->close();
        return $name;
    }

    private function swap(string $work, bool &$keepWork): void
    {
        $live = $this->addonsDir . '/' . self::MAIN;
        if (!@rename($live, $work . '/old')) {
            throw new UpdateError('The addon folder could not be replaced. Nothing was changed.');
        }
        $written = array();
        try {
            if (!@rename($work . '/new/' . self::MAIN, $live)) {
                throw new UpdateError('The new version could not be put in place.');
            }
            foreach (self::files($work . '/new/' . self::STUB) as $rel) {
                $file = $this->addonsDir . '/' . self::STUB . '/' . $rel;
                $before = is_file($file) ? (string) file_get_contents($file) : null;
                $content = (string) file_get_contents($work . '/new/' . self::STUB . '/' . $rel);
                if ($before === $content) {
                    continue;
                }
                $written[$file] = $before;
                self::makeDir(dirname($file));
                self::write($file . '.new', $content);
                if (!@rename($file . '.new', $file)) {
                    throw new UpdateError('The old addon folder could not be updated.');
                }
            }
        } catch (\Throwable $e) {
            foreach ($written as $file => $before) {
                @unlink($file . '.new');
                if ($before === null) {
                    @unlink($file);
                } elseif (@file_get_contents($file) !== $before) {
                    @file_put_contents($file, $before);
                }
            }
            if ((file_exists($live) && !@rename($live, $work . '/failed')) || !@rename($work . '/old', $live)) {
                $keepWork = true; // it holds the only unpacked copy of the working version
                throw new UpdateError('The update failed and the previous version could not be put back automatically. Extract the newest ZIP from modules/addons/' . self::BACKUPS
                    . ' into the WHMCS folder now.');
            }
            throw new UpdateError(($e instanceof UpdateError ? $e->getMessage() : 'The update failed (' . get_class($e) . ').') . ' The previous version is back in place.');
        }
    }

    // ---- files --------------------------------------------------------------------------------------------------

    /** @return string[] sorted paths relative to $dir; empty when it does not exist */
    private static function files(string $dir): array
    {
        $out = array();
        if (is_dir($dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $out[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
                }
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    private static function makeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            if (!is_dir(dirname($dir))) {
                self::makeDir(dirname($dir));
            }
            if (!@mkdir($dir) && !is_dir($dir)) {
                throw new UpdateError('A folder could not be created in modules/addons.');
            }
            @chmod($dir, 0755);
        }
    }

    private static function write(string $file, string $content): void
    {
        if (@file_put_contents($file, $content) !== strlen($content)) {
            throw new UpdateError('A file could not be written in modules/addons (is the disk full?).');
        }
        @chmod($file, 0644);
    }

    private static function removeTree(string $dir): void
    {
        foreach (@scandir($dir) ?: array() as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private static function pruneBackups(string $backups): void
    {
        $zips = glob($backups . '/' . self::MAIN . '*.zip') ?: array();
        usort($zips, function ($a, $b) {
            return array(filemtime($b), $b) <=> array(filemtime($a), $a);
        });
        foreach (array_slice($zips, self::KEEP_BACKUPS) as $old) {
            @unlink($old);
        }
    }

    private static function refreshOpcache(string $dir): void
    {
        clearstatcache(true);
        if (function_exists('opcache_invalidate')) {
            foreach (self::files($dir) as $rel) {
                if (substr($rel, -4) === '.php') {
                    @opcache_invalidate($dir . '/' . $rel, true);
                }
            }
        }
    }
}
