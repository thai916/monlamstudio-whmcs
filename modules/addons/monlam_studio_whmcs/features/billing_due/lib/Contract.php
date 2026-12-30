<?php
/**
 * Monlam Studio WHMCS (Billing due date for websites) - contract v1 with the Monlam Studio website plugins (pure functions)
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\BillingDue;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Anything that changes here must change in the website plugins too. */
final class Contract
{
    const VERSION = 1;
    const MAX_SKEW = 300;
    const MODES = ['off' => 'Off', 'always' => 'Always', '1_month' => '1 month before due date', '2_months' => '2 months before due date'];
    const WINDOW_DAYS = ['1_month' => 31, '2_months' => 62];
    /** Cycles no longer than a window: right after payment the next date is already inside it again. Longest length in days. */
    const SHORT_CYCLE_DAYS = ['monthly' => 31];
    const HTTP_STATUS = ['bad_request' => 400, 'stale_request' => 401, 'bad_signature' => 401, 'disabled' => 403, 'not_found' => 404, 'rate_limited' => 429];
    /** Billing cycles that never have a next due date. */
    const NO_DUE_DATE_CYCLES = ['free', 'free account', 'one time', 'onetime'];

    /** Optional, unsigned "platform" field of either request: a label for the administrator, never used to decide anything. */
    const PLATFORMS = ['wordpress' => 'WordPress', 'prestashop' => 'PrestaShop'];

    /** @return string|null a key of PLATFORMS, or null when not stated (missing, unknown or not a string) */
    public static function platform(string $body): ?string
    {
        $in = json_decode($body, true, 8);
        $p = is_array($in) ? ($in['platform'] ?? null) : null;
        return is_string($p) && isset(self::PLATFORMS[$p]) ? $p : null;
    }

    public static function isMode($mode): bool
    {
        return is_string($mode) && isset(self::MODES[$mode]);
    }

    /** Lowercase host without scheme, path, port or leading "www.". */
    public static function normaliseDomain(string $value): string
    {
        $d = strtolower(trim($value));
        $d = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $d);
        $d = preg_replace('#[/?\#].*$#s', '', $d);
        $d = preg_replace('#:\d*$#', '', $d);
        return preg_replace('#^www\.#', '', rtrim($d, '.'));
    }

    /** @return array|null ['domain' => string, 'ts' => int, 'sig' => string], or null for a malformed request */
    public static function parse(string $body): ?array
    {
        $in = json_decode($body, true, 8);
        if (!is_array($in) || !isset($in['v'], $in['domain'], $in['ts'], $in['sig']) || $in['v'] !== self::VERSION) {
            return null;
        }
        if (!is_string($in['domain']) || !is_int($in['ts']) || !is_string($in['sig'])) {
            return null;
        }
        $domain = $in['domain'];
        if (strlen($domain) > 253 || !preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/D', $domain) || self::normaliseDomain($domain) !== $domain) {
            return null;
        }
        return ['domain' => $domain, 'ts' => $in['ts'], 'sig' => $in['sig']];
    }

    public static function isFresh(int $ts, int $now): bool
    {
        return $ts >= $now - self::MAX_SKEW && $ts <= $now + self::MAX_SKEW;
    }

    public static function sign(string $domain, int $ts, string $key): string
    {
        return hash_hmac('sha256', $domain . "\n" . $ts, $key);
    }

    public static function verify(string $domain, int $ts, string $sig, string $key): bool
    {
        return $key !== '' && hash_equals(self::sign($domain, $ts, $key), $sig);
    }

    /** @return string|null YYYY-MM-DD, or null when the service has no due date */
    public static function dueDate($nextDueDate, string $billingCycle): ?string
    {
        $date = substr((string) $nextDueDate, 0, 10);
        if (in_array(strtolower(trim($billingCycle)), self::NO_DUE_DATE_CYCLES, true)
            || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return $date;
    }

    /** Whole calendar days; negative when overdue. Both dates are YYYY-MM-DD. */
    public static function daysUntil(string $dueDate, string $today): int
    {
        $utc = new \DateTimeZone('UTC');
        return (int) (new \DateTimeImmutable($today, $utc))->diff(new \DateTimeImmutable($dueDate, $utc))->format('%r%a');
    }

    /** In the window modes, a service on a short cycle is shown only while an invoice for it is unpaid. */
    public static function show(string $mode, ?int $daysUntilDue, string $billingCycle = '', bool $unpaidInvoice = false): bool
    {
        if ($mode === 'always') {
            return true;
        }
        if (!isset(self::WINDOW_DAYS[$mode]) || $daysUntilDue === null || $daysUntilDue > self::WINDOW_DAYS[$mode]) {
            return false;
        }
        $length = self::SHORT_CYCLE_DAYS[strtolower(trim($billingCycle))] ?? null;
        return $unpaidInvoice || $length === null || $length > self::WINDOW_DAYS[$mode];
    }
}
