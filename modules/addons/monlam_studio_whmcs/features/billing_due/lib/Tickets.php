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
    const HTTP_STATUS = ['bad_request' => 400, 'invalid_field' => 422, 'stale_request' => 401, 'bad_signature' => 401, 'disabled' => 403,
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
        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        list($status, $payload) = self::respond((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $body, time());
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
        return $out;
    }

    public static function sign(array $request, string $key): string
    {
        $lines = ['ticket-v1', $request['domain'], $request['ts'], $request['request_id']];
        foreach (array_keys(self::FIELDS) as $field) {
            $lines[] = hash('sha256', $request[$field]);
        }
        return hash_hmac('sha256', implode("\n", $lines), $key);
    }

    /**
     * @param callable|null $open fn(array $values): array, WHMCS's OpenTicket
     * @return array [int HTTP status, array payload]
     */
    public static function respond(string $method, string $body, int $now, ?callable $open = null): array
    {
        $request = $method === 'POST' && strlen($body) <= self::MAX_BODY ? self::parse($body) : '';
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
            return [200, ['ok' => true, 'ticket' => (string) $done->tid, 'duplicate' => true]];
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
        try {
            $department = self::department();
            if ($department === 0) {
                $why = 'there is no support department';
            } else {
                $values = self::ticket($request, $department, Contract::platform($body));
                $result = $open === null ? localAPI('OpenTicket', $values) : $open($values);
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
        TicketLog::done($domain, $id, $tid);
        SiteKeys::touch($sid);
        Log::activity('support ticket #' . $tid . ' opened from the website form of ' . $domain . ' (service #' . $sid . ')');
        return [200, ['ok' => true, 'ticket' => $tid, 'duplicate' => false]];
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
