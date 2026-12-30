<?php
/**
 * Monlam Studio WHMCS (websites) - support forms of the website plugins become WHMCS tickets ("ticket contract v1")
 *
 * See docs/SUPPORT-TICKETS.md. The visitor's name and email are unverified, so the ticket is never opened on a client's account.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\BillingDue;

use MonlamStudioWhmcs\Core\Access;
use MonlamStudioWhmcs\Core\Features;
use MonlamStudioWhmcs\Core\Kv;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Anything that changes here must change in the website plugins (WordPress and PrestaShop) too. */
final class Tickets
{
    const VERSION = 1;
    const KV = 'billing_due:tickets';
    const KV_DEPARTMENT = 'billing_due:tickets_department';
    const KV_CONFIRM = 'billing_due:tickets_confirm';
    const MAX_BODY = 40960;
    const KV_FILES = 'billing_due:tickets_files';
    const MAX_FILES = 3;
    const MAX_FILE_BYTES = 5242880;
    const MAX_TOTAL_BYTES = 10485760;
    /** More entries than this is a broken request rather than a visitor's choice. */
    const MAX_LISTED = 10;
    /** extension => PHP image type, or 0 for PDF. Only these, whatever else WHMCS allows. */
    const TYPES = ['jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP, 'pdf' => 0];
    const HTTP_STATUS = ['bad_request' => 400, 'invalid_field' => 422, 'stale_request' => 401, 'bad_signature' => 401, 'disabled' => 403, 'too_large' => 413,
        'not_found' => 404, 'in_progress' => 409, 'rate_limited' => 429, 'ticket_failed' => 503];
    /** field => longest length in characters */
    const FIELDS = ['name' => 100, 'email' => 254, 'website' => 200, 'message' => 5000];
    const PER_SERVICE_HOUR = 10;
    const PER_SERVICE_DAY = 30;
    const PER_EMAIL_HOUR = 3;
    const PER_IP_HOUR = 100;
    /** After this long an unfinished attempt is taken to have died, and a retry may try again. */
    const CLAIM_SECONDS = 300;

    /** Off until an administrator switches it on. */
    public static function enabled(): bool
    {
        return Kv::get(self::KV, '0') === '1';
    }

    public static function confirmationEmail(): bool
    {
        return Kv::get(self::KV_CONFIRM, '1') === '1';
    }

    public static function filesEnabled(): bool
    {
        return Kv::get(self::KV_FILES, '1') === '1';
    }

    /** The safe types, reduced to WHMCS's "Allowed File Attachment Types" when that is set. */
    private static function types(): array
    {
        $setting = strtolower((string) \WHMCS\Config\Setting::getValue('TicketAllowedFileTypes'));
        $allowed = array_filter(array_map(function ($t) { return trim($t, " .\t\r\n"); }, explode(',', $setting)), 'strlen');
        $safe = array_keys(self::TYPES);
        return $allowed === [] ? $safe : array_values(array_intersect($safe, $allowed));
    }

    private static function phpBytes(string $name): int
    {
        $v = trim((string) ini_get($name));
        $n = (int) $v;
        $unit = strtolower(substr($v, -1));
        return $n * ($unit === 'g' ? 1073741824 : ($unit === 'm' ? 1048576 : ($unit === 'k' ? 1024 : 1)));
    }

    /** @param int|null $postMax PHP's post_max_size in bytes, 0 = no limit */
    public static function limits(?int $postMax = null): array
    {
        $postMax = $postMax ?? self::phpBytes('post_max_size');
        $total = $postMax > 0 ? min(self::MAX_TOTAL_BYTES, max(0, (int) floor(($postMax - self::MAX_BODY) * 3 / 4) - 1024)) : self::MAX_TOTAL_BYTES;
        $types = self::filesEnabled() ? self::types() : [];
        return ['max_count' => $types === [] || $total === 0 ? 0 : self::MAX_FILES, 'max_bytes' => min(self::MAX_FILE_BYTES, $total),
            'max_total_bytes' => $total, 'types' => $types];
    }

    private static function maxBody(): int
    {
        return self::MAX_BODY + (int) ceil(self::MAX_TOTAL_BYTES * 4 / 3) + 4096;
    }

    /** @return \stdClass[] id and name, in WHMCS's own order */
    public static function departments(): array
    {
        $out = [];
        foreach (Capsule::table('tblticketdepartments')->orderBy('order')->orderBy('id')->get(['id', 'name']) as $row) {
            $out[] = (object) (array) $row;
        }
        return $out;
    }

    /** The chosen department; while none is chosen (or it was deleted) the one named Support, else the first. 0 = there is none. */
    public static function department(): int
    {
        $all = self::departments();
        $chosen = (int) Kv::get(self::KV_DEPARTMENT, '0');
        $support = 0;
        foreach ($all as $d) {
            if ((int) $d->id === $chosen) {
                return $chosen;
            }
            if ($support === 0 && strcasecmp(trim((string) $d->name), 'Support') === 0) {
                $support = (int) $d->id;
            }
        }
        return $support !== 0 ? $support : (int) (isset($all[0]) ? $all[0]->id : 0);
    }

    public static function handle(): void
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        $postMax = self::phpBytes('post_max_size');
        if ($method === 'POST' && ($length > self::maxBody() || ($postMax > 0 && $length > $postMax))) {
            list($status, $payload) = self::refuse('too_large', time());
        } else {
            $body = (string) file_get_contents('php://input', false, null, 0, self::maxBody() + 1);
            list($status, $payload) = self::respond($method, $body, time());
        }
        Endpoint::send($status, $payload);
    }

    /** @return array|string the request (strings exactly as sent), the name of a wrong visitor field, or '' for a malformed request */
    public static function parse(string $body)
    {
        $in = json_decode($body, true, 8);
        if (!is_array($in) || !isset($in['v'], $in['domain'], $in['ts'], $in['request_id'], $in['sig']) || $in['v'] !== self::VERSION
            || !is_string($in['domain']) || !is_int($in['ts']) || !is_string($in['sig'])
            || !is_string($in['request_id']) || !preg_match('/^[a-f0-9]{32}$/D', $in['request_id'])) {
            return '';
        }
        $domain = $in['domain'];
        if (strlen($domain) > 253 || !preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/D', $domain) || Contract::normaliseDomain($domain) !== $domain) {
            return '';
        }
        $out = ['domain' => $domain, 'ts' => $in['ts'], 'request_id' => $in['request_id'], 'sig' => $in['sig']];
        foreach (self::FIELDS as $field => $max) {
            $value = $in[$field] ?? ($field === 'website' ? '' : null);
            if (!is_string($value) || mb_strlen($value, 'UTF-8') > $max || ($field !== 'website' && trim($value) === '')
                || ($field === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false)) {
                return $field;
            }
            $out[$field] = $value;
        }
        $files = $in['files'] ?? [];
        if (!is_array($files) || count($files) > self::MAX_LISTED || array_values($files) !== $files) {
            return 'files';
        }
        $out['files'] = [];
        foreach ($files as $file) {
            $data = is_array($file) && is_string($file['data'] ?? null) ? base64_decode($file['data'], true) : false;
            if ($data === false || !is_string($file['name'] ?? null) || mb_strlen($file['name'], 'UTF-8') > 255) {
                return 'files';
            }
            $out['files'][] = ['name' => $file['name'], 'data' => $data];
        }
        // Without files the body keeps its old, small limit.
        if ($out['files'] === [] && strlen($body) > self::MAX_BODY) {
            return '';
        }
        return $out;
    }

    public static function sign(array $request, string $key): string
    {
        $lines = ['ticket-v1', $request['domain'], $request['ts'], $request['request_id']];
        foreach (array_keys(self::FIELDS) as $field) {
            $lines[] = hash('sha256', $request[$field]);
        }
        foreach ($request['files'] ?? [] as $file) {
            $lines[] = hash('sha256', $file['name']) . ' ' . hash('sha256', $file['data']);
        }
        return hash_hmac('sha256', implode("\n", $lines), $key);
    }

    /** @return array [list of ['name', 'data' => bytes] to attach, list of ['index', 'reason'] left out] */
    public static function screen(array $files, array $limits): array
    {
        $accepted = [];
        $refused = [];
        $total = 0;
        foreach ($files as $index => $file) {
            $name = str_replace('\\', '/', $file['name']);
            $name = substr($name, (int) strrpos('/' . $name, '/'));
            $dot = strrpos($name, '.');
            $ext = $dot === false ? '' : strtolower(substr($name, $dot + 1));
            $size = strlen($file['data']);
            $reason = '';
            if ($limits['max_count'] === 0) {
                $reason = 'disabled';
            } elseif (count($accepted) >= $limits['max_count']) {
                $reason = 'too_many';
            } elseif (!in_array($ext, $limits['types'], true)) {
                $reason = 'type';
            } elseif ($size > $limits['max_bytes']) {
                $reason = 'too_large';
            } elseif (!self::looksLike($file['data'], $ext)) {
                $reason = 'content';
            } elseif ($total + $size > $limits['max_total_bytes']) {
                $reason = 'total_too_large';
            }
            if ($reason !== '') {
                $refused[] = ['index' => $index, 'reason' => $reason];
                continue;
            }
            $total += $size;
            $stem = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', substr($name, 0, $dot)), '_');
            $accepted[] = ['name' => ($stem === '' ? 'attachment' : substr($stem, 0, 60)) . '.' . $ext, 'data' => $file['data']];
        }
        return [$accepted, $refused];
    }

    private static function looksLike(string $data, string $ext): bool
    {
        if (self::TYPES[$ext] === 0) {
            return strncmp($data, '%PDF-', 5) === 0;
        }
        $info = $data === '' ? false : @getimagesizefromstring($data);
        return is_array($info) && $info[2] === self::TYPES[$ext];
    }

    /**
     * @param callable|null $open fn(array $values): array, WHMCS's OpenTicket
     * @return array [int HTTP status, array payload]
     */
    public static function respond(string $method, string $body, int $now, ?callable $open = null): array
    {
        if ($method === 'GET') {
            return Features::newOperationsAllowed('billing_due') && self::enabled()
                ? [200, ['ok' => true, 'files' => self::limits()]] : [self::HTTP_STATUS['disabled'], ['ok' => false, 'error' => 'disabled']];
        }
        $request = $method === 'POST' && strlen($body) <= self::maxBody() ? self::parse($body) : '';
        if ($request === '') {
            return self::refuse('bad_request', $now);
        }
        if (is_string($request)) {
            return self::refuse('invalid_field', $now, '', ['field' => $request]);
        }
        $domain = $request['domain'];
        if (!Contract::isFresh($request['ts'], $now)) {
            return self::refuse('stale_request', $now, $domain);
        }
        if (!Features::newOperationsAllowed('billing_due') || !self::enabled()) {
            return self::refuse('disabled', $now, $domain);
        }
        $live = Services::forDomain($domain);
        if ($live === []) {
            return self::refuse('not_found', $now, $domain);
        }
        // As for billing: a key of an ended service of the domain still identifies a client who has a current one there.
        $service = null;
        foreach (Services::forDomain($domain, true) as $candidate) {
            $row = SiteKeys::row((int) $candidate->id);
            $key = $row === null ? '' : SiteKeys::plain($row);
            if ($key !== '' && hash_equals(self::sign($request, $key), $request['sig'])) {
                foreach ($live as $current) {
                    if ((int) $current->userid === (int) $candidate->userid) {
                        $service = $candidate;
                    }
                }
                if ($service !== null) {
                    break;
                }
            }
        }
        if ($service === null) {
            return self::refuse('bad_signature', $now, $domain);
        }
        $ip = RateLimiter::clientIp();
        if (!RateLimiter::hit('ticket-ip|' . $ip, self::PER_IP_HOUR, 3600, $now)) {
            return self::refuse('rate_limited', $now, $domain);
        }
        $id = $request['request_id'];
        $done = TicketLog::find($domain, $id);
        if ($done !== null && $done->tid !== null) {
            $files = json_decode((string) ($done->files ?? ''), true);
            return [200, ['ok' => true, 'ticket' => (string) $done->tid, 'duplicate' => true] + (is_array($files) ? ['files' => $files] : [])];
        }
        if (!TicketLog::claim($domain, $id, $now)) {
            return self::refuse('in_progress', $now, $domain);
        }
        $sid = (int) $service->id;
        if (!RateLimiter::hit('ticket-email|' . $sid . '|' . strtolower($request['email']), self::PER_EMAIL_HOUR, 3600, $now)
            || !RateLimiter::hit('ticket-hour|' . $sid, self::PER_SERVICE_HOUR, 3600, $now)
            || !RateLimiter::hit('ticket-day|' . $sid, self::PER_SERVICE_DAY, 86400, $now)) {
            TicketLog::release($domain, $id);
            return self::refuse('rate_limited', $now, $domain);
        }
        $why = '';
        $tid = '';
        $attached = [];
        $refused = [];
        try {
            $department = self::department();
            if ($department === 0) {
                $why = 'there is no support department';
            } else {
                $values = self::ticket($request, $department, Contract::platform($body));
                list($attached, $refused) = self::screen($request['files'], self::limits());
                $open = $open ?? function (array $v) { return localAPI('OpenTicket', $v); };
                if ($attached !== []) {
                    $encoded = array_map(function ($f) { return ['name' => $f['name'], 'data' => base64_encode($f['data'])]; }, $attached);
                    $result = $open($values + ['attachments' => base64_encode((string) json_encode($encoded))]);
                    // An explicit error means nothing was created: the message must not be lost over its files.
                    if (($result['result'] ?? '') === 'error') {
                        Log::activity('WHMCS refused the attachments of a support form from ' . $domain . ': ' . (string) ($result['message'] ?? ''));
                        foreach (array_keys($request['files']) as $index) {
                            if (!in_array($index, array_column($refused, 'index'), true)) {
                                $refused[] = ['index' => $index, 'reason' => 'whmcs'];
                            }
                        }
                        $attached = [];
                        $result = $open($values);
                    }
                } else {
                    $result = $open($values);
                }
                if (($result['result'] ?? '') === 'success' && (string) ($result['tid'] ?? '') !== '') {
                    $tid = (string) $result['tid'];
                } else {
                    $why = (string) ($result['message'] ?? 'OpenTicket did not succeed');
                }
            }
        } catch (\Throwable $e) {
            $why = get_class($e);
        }
        if ($tid === '') {
            TicketLog::release($domain, $id);
            Log::activity('support ticket from ' . $domain . ' could not be opened: ' . $why);
            return [self::HTTP_STATUS['ticket_failed'], ['ok' => false, 'error' => 'ticket_failed']];
        }
        $files = $request['files'] === [] ? null : ['attached' => count($attached), 'refused' => $refused];
        TicketLog::done($domain, $id, $tid);
        if ($files !== null) {
            TicketLog::files($domain, $id, $files);
        }
        SiteKeys::touch($sid);
        Log::activity('support ticket #' . $tid . ' opened from the website form of ' . $domain . ' (service #' . $sid . ')');
        return [200, ['ok' => true, 'ticket' => $tid, 'duplicate' => false] + ($files === null ? [] : ['files' => $files])];
    }

    /** Values for OpenTicket. No clientid: the address is unverified. */
    private static function ticket(array $request, int $department, ?string $platform): array
    {
        // Visitor text must never become markup in the admin area or in emails.
        $clean = function (string $text, bool $oneLine) {
            $text = str_replace(["\r\n", "\r"], "\n", $text);
            $text = (string) preg_replace($oneLine ? '/[\x00-\x1F\x7F]+/' : '/[\x00-\x08\x0B-\x1F\x7F]+/', ' ', $text);
            return trim(str_replace(['<', '>'], ['‹', '›'], $text));
        };
        $website = $clean($request['website'], true);
        $label = Contract::PLATFORMS[(string) $platform] ?? '';
        return [
            'deptid' => $department,
            'subject' => 'Website support request: ' . $request['domain'],
            'name' => $clean($request['name'], true),
            'email' => $request['email'],
            'message' => 'Sent from the support form of ' . $request['domain'] . ($label === '' ? '' : ' (' . $label . ')') . ". The name and email are not verified.\n"
                . 'Website entered: ' . ($website === '' ? '(none)' : $website) . "\n\n" . $clean($request['message'], false),
            'priority' => 'Medium',
            'markdown' => false,
            'noemail' => !self::confirmationEmail(),
        ];
    }

    private static function refuse(string $error, int $now, string $domain = '', array $extra = []): array
    {
        $ip = RateLimiter::clientIp();
        // The endpoint is public: cap what one address can write to the Activity Log.
        if ($error !== 'invalid_field' && RateLimiter::hit('ticket-failure|' . $ip, Endpoint::LOGGED_FAILURES_PER_HOUR, 3600, $now)) {
            Log::activity('support form refused: ' . $error . ($domain === '' ? '' : ' for ' . $domain) . ' from ' . $ip);
        }
        return [self::HTTP_STATUS[$error], ['ok' => false, 'error' => $error] + $extra];
    }
}

/** One row per form submission, so that a retry never opens a second ticket. Holds no visitor data. */
final class TicketLog
{
    const KEEP_DAYS = 30;

    public static function find(string $domain, string $requestId): ?\stdClass
    {
        $row = self::query($domain, $requestId)->first();
        return $row === null ? null : (object) (array) $row;
    }

    /** @return bool true when this request may now open the ticket */
    public static function claim(string $domain, string $requestId, int $now): bool
    {
        $at = date('Y-m-d H:i:s', $now);
        if (Capsule::table(Schema::TICKETS)->insertOrIgnore(['domain' => $domain, 'request_id' => $requestId, 'created_at' => $at])) {
            return true;
        }
        return self::query($domain, $requestId)->whereNull('tid')
            ->where('created_at', '<', date('Y-m-d H:i:s', $now - Tickets::CLAIM_SECONDS))->update(['created_at' => $at]) === 1;
    }

    public static function done(string $domain, string $requestId, string $tid): void
    {
        self::query($domain, $requestId)->update(['tid' => substr($tid, 0, 32)]);
    }

    public static function files(string $domain, string $requestId, array $files): void
    {
        try {
            self::query($domain, $requestId)->update(['files' => json_encode($files)]);
        } catch (\Throwable $e) {
            // The column appears when the upgrade runs; until then a retry answers without the file details.
        }
    }

    public static function release(string $domain, string $requestId): void
    {
        self::query($domain, $requestId)->whereNull('tid')->delete();
    }

    public static function purge(): void
    {
        Capsule::table(Schema::TICKETS)->where('created_at', '<', date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400))->delete();
    }

    private static function query(string $domain, string $requestId)
    {
        return Capsule::table(Schema::TICKETS)->where('domain', $domain)->where('request_id', $requestId);
    }
}
