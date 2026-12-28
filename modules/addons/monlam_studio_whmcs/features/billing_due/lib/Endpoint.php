<?php
/**
 * Monlam Studio WHMCS (Billing due date for WordPress sites) - public endpoint logic (called from billing.php)
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\BillingDue;

use MonlamStudioWhmcs\Core\Features;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class Endpoint
{
    const MAX_BODY = 4096;
    const REQUESTS_PER_HOUR = 30;
    const LOGGED_FAILURES_PER_HOUR = 30;

    public static function handle(): void
    {
        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        list($status, $payload) = self::respond((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $body, time());
        self::send($status, $payload);
    }

    public static function send(int $status, array $payload): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if ($status === 429) {
            header('Retry-After: 3600');
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    }

    /** @return array [int HTTP status, array payload] */
    public static function respond(string $method, string $body, int $now): array
    {
        $request = $method === 'POST' && strlen($body) <= self::MAX_BODY ? Contract::parse($body) : null;
        if ($request === null) {
            return self::refuse('bad_request', $now);
        }
        $domain = $request['domain'];
        if (!Contract::isFresh($request['ts'], $now)) {
            return self::refuse('stale_request', $now, $domain);
        }
        if (!Features::newOperationsAllowed('billing_due')) {
            return self::refuse('disabled', $now, $domain);
        }
        $services = Services::forDomain($domain);
        if ($services === []) {
            return self::refuse('not_found', $now, $domain);
        }
        // Two services can share a domain (e.g. an old and a new plan); the key says which one is asking.
        $service = null;
        $row = null;
        foreach ($services as $candidate) {
            $row = SiteKeys::row((int) $candidate->id);
            if ($row !== null && Contract::verify($domain, $request['ts'], $request['sig'], SiteKeys::plain($row))) {
                $service = $candidate;
                break;
            }
        }
        if ($service === null) {
            return self::refuse('bad_signature', $now, $domain);
        }
        // Counted per IP and service together: many client sites share one hosting server's IP address.
        if (!RateLimiter::hit('request|' . RateLimiter::clientIp() . '|' . $service->id, self::REQUESTS_PER_HOUR, 3600, $now)) {
            return self::refuse('rate_limited', $now, $domain);
        }
        $payload = self::payload($service, Modes::effective($row), date('Y-m-d', $now));
        SiteKeys::touch((int) $service->id);
        return [200, $payload];
    }

    private static function payload(\stdClass $service, string $mode, string $today): array
    {
        $out = ['ok' => true, 'show' => false, 'mode' => $mode, 'next_due_date' => null, 'days_until_due' => null, 'billing_cycle' => null, 'unpaid_invoice' => false, 'pay_url' => null];
        if ($mode === 'off') {
            return $out; // nothing is displayed, so nothing is disclosed
        }
        $cycle = trim((string) $service->billingcycle);
        $due = Contract::dueDate($service->nextduedate, $cycle);
        $days = $due === null ? null : Contract::daysUntil($due, $today);
        $out['next_due_date'] = $due;
        $out['days_until_due'] = $days;
        $out['billing_cycle'] = $cycle === '' ? null : $cycle;
        $invoiceId = Services::oldestUnpaidInvoice($service);
        $out['unpaid_invoice'] = $invoiceId > 0;
        $out['show'] = Contract::show($mode, $days, $cycle, $invoiceId > 0);
        $out['pay_url'] = $invoiceId > 0 ? Urls::payInvoice($invoiceId) : null;
        return $out;
    }

    private static function refuse(string $error, int $now, string $domain = ''): array
    {
        $ip = RateLimiter::clientIp();
        // The endpoint is public: cap what one address can write to the Activity Log.
        if (RateLimiter::hit('failure|' . $ip, self::LOGGED_FAILURES_PER_HOUR, 3600, $now)) {
            Log::activity('request refused: ' . $error . ($domain === '' ? '' : ' for ' . $domain) . ' from ' . $ip);
        }
        return [Contract::HTTP_STATUS[$error], ['ok' => false, 'error' => $error]];
    }
}
