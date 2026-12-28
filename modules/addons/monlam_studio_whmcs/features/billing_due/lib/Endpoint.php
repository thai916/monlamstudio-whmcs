<?php
/**
 * Monlam Studio WHMCS (Billing due date for WordPress sites) - public endpoint logic (called from billing.php)
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\BillingDue;

use MonlamStudioWhmcs\Core\Features;
use WHMCS\Database\Capsule;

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
        // The key says which client is asking. Once products are ticked, a key from an ended service of the domain still identifies them.
        $combine = Products::ticked() !== [];
        $service = null;
        $row = null;
        foreach ($combine ? Services::forDomain($domain, true) : $services as $candidate) {
            $row = SiteKeys::row((int) $candidate->id);
            if ($row !== null && Contract::verify($domain, $request['ts'], $request['sig'], SiteKeys::plain($row))) {
                $service = $candidate;
                break;
            }
        }
        if ($service === null) {
            return self::refuse('bad_signature', $now, $domain);
        }
        // Only this client's services: another client's invoice must never be shown.
        $own = array_values(array_filter($services, function ($s) use ($service) {
            return (int) $s->userid === (int) $service->userid;
        }));
        if ($own === []) {
            return self::refuse('bad_signature', $now, $domain);
        }
        // Counted per IP and service together: many client sites share one hosting server's IP address.
        if (!RateLimiter::hit('request|' . RateLimiter::clientIp() . '|' . $service->id, self::REQUESTS_PER_HOUR, 3600, $now)) {
            return self::refuse('rate_limited', $now, $domain);
        }
        $today = date('Y-m-d', $now);
        $counted = $combine ? Services::counted($own) : [];
        if ($counted !== []) {
            $payload = self::mostUrgent($counted, $today);
        } elseif (in_array($service->domainstatus, Services::STATUSES, true)) {
            $payload = self::payload($service, Modes::effective($row), $today); // the key's own service
        } else {
            return self::refuse('bad_signature', $now, $domain);
        }
        SiteKeys::touch((int) $service->id);
        return [200, $payload];
    }

    /**
     * One answer for several services: one that shows a message first, then one with an unpaid invoice (earliest invoice first),
     * then the nearest due date. Services set to Off are left out; when all are Off, the answer is "off".
     */
    private static function mostUrgent(array $services, string $today): array
    {
        $best = null;
        $bestRank = null;
        foreach ($services as $service) {
            $mode = Modes::effective(SiteKeys::row((int) $service->id));
            if ($mode === 'off') {
                continue;
            }
            $payload = self::payload($service, $mode, $today);
            $invoiceDue = '9999-99-99';
            if ($payload['unpaid_invoice']) {
                $invoiceDue = (string) Capsule::table('tblinvoices')->where('id', Services::oldestUnpaidInvoice($service))->value('duedate');
            }
            $rank = [$payload['show'] ? 0 : 1, $payload['unpaid_invoice'] ? 0 : 1, $invoiceDue, $payload['next_due_date'] ?? '9999-99-99', (int) $service->id];
            if ($bestRank === null || $rank < $bestRank) {
                $best = $payload;
                $bestRank = $rank;
            }
        }
        return $best ?? self::payload($services[0], 'off', $today);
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
