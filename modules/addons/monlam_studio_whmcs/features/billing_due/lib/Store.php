<?php
/**
 * Monlam Studio WHMCS (Billing due date for websites) - site keys, display modes, rate limits and WHMCS lookups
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

final class Schema
{
    const KEYS = 'mod_monlam_sitekeys';
    const HITS = 'mod_monlam_billing_hits';
    const PAIRS = 'mod_monlam_pairing';
    const TICKETS = 'mod_monlam_tickets';

    /** Idempotent. Never drops anything. */
    public static function install(): void
    {
        $s = Capsule::schema();
        if (!$s->hasTable(self::KEYS)) {
            $s->create(self::KEYS, function ($t) {
                self::base($t);
                $t->unsignedInteger('serviceid')->primary();
                $t->text('sitekey');
                $t->string('mode', 10)->nullable();
                $t->dateTime('created_at')->nullable();
                $t->dateTime('last_seen_at')->nullable();
            });
        }
        if (!$s->hasTable(self::HITS)) {
            $s->create(self::HITS, function ($t) {
                self::base($t);
                $t->string('bucket', 64);
                $t->unsignedInteger('window_start');
                $t->unsignedInteger('cnt')->default(0);
                $t->primary(['bucket', 'window_start']);
            });
        }
        if (!$s->hasTable(self::PAIRS)) {
            $s->create(self::PAIRS, function ($t) {
                self::base($t);
                $t->string('domain', 191)->primary();
                $t->unsignedInteger('serviceid')->nullable();
                $t->dateTime('connected_at')->nullable();
                $t->string('error', 20)->nullable();
                $t->string('detail', 255)->nullable();
                $t->dateTime('error_at')->nullable();
                $t->string('platform', 12)->nullable();
            });
        } elseif (!$s->hasColumn(self::PAIRS, 'platform')) {
            $s->table(self::PAIRS, function ($t) {
                $t->string('platform', 12)->nullable();
            });
        }
        if (!$s->hasTable(self::TICKETS)) {
            $s->create(self::TICKETS, function ($t) {
                self::base($t);
                $t->string('domain', 191);
                $t->char('request_id', 32);
                $t->string('tid', 32)->nullable();
                $t->dateTime('created_at');
                $t->primary(['domain', 'request_id']);
                $t->text('files')->nullable();
            });
        } elseif (!$s->hasColumn(self::TICKETS, 'files')) {
            $s->table(self::TICKETS, function ($t) {
                $t->text('files')->nullable();
            });
        }
    }

    private static function base($t): void
    {
        $t->engine = 'InnoDB';
        $t->charset = 'utf8mb4';
        $t->collation = 'utf8mb4_unicode_ci';
    }
}

/** One random key per hosting service, encrypted with WHMCS's encrypt(). */
final class SiteKeys
{
    /** Creates the row and key on first use; an existing key is never replaced. */
    public static function ensure(int $serviceId): \stdClass
    {
        $row = self::row($serviceId);
        if ($row === null) {
            Capsule::table(Schema::KEYS)->insertOrIgnore([
                'serviceid' => $serviceId, 'sitekey' => self::seal(self::generate()), 'mode' => null, 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $row = self::row($serviceId); // a concurrent request may have created it first: use what is stored
        }
        if ($row === null) {
            throw new \RuntimeException('Site key could not be stored');
        }
        return $row;
    }

    public static function row(int $serviceId): ?\stdClass
    {
        $row = Capsule::table(Schema::KEYS)->where('serviceid', $serviceId)->first();
        return $row === null ? null : (object) (array) $row;
    }

    public static function regenerate(int $serviceId): void
    {
        self::ensure($serviceId);
        Capsule::table(Schema::KEYS)->where('serviceid', $serviceId)
            ->update(['sitekey' => self::seal(self::generate()), 'created_at' => date('Y-m-d H:i:s'), 'last_seen_at' => null]);
    }

    /** @param string|null $mode null = follow the global default */
    public static function setMode(int $serviceId, ?string $mode): void
    {
        self::ensure($serviceId);
        Capsule::table(Schema::KEYS)->where('serviceid', $serviceId)->update(['mode' => $mode]);
    }

    public static function touch(int $serviceId): void
    {
        Capsule::table(Schema::KEYS)->where('serviceid', $serviceId)->update(['last_seen_at' => date('Y-m-d H:i:s')]);
    }

    /** @return string the plain key, or '' when it cannot be decrypted */
    public static function plain(\stdClass $row): string
    {
        $stored = (string) $row->sitekey;
        $key = strpos($stored, 'e1:') === 0 && function_exists('decrypt') ? decrypt(substr($stored, 3)) : '';
        return is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) ? $key : '';
    }

    private static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function seal(string $key): string
    {
        if (!function_exists('encrypt') || !function_exists('decrypt')) {
            throw new \RuntimeException('WHMCS encrypt()/decrypt() are unavailable');
        }
        $sealed = encrypt($key);
        if (decrypt($sealed) !== $key) {
            throw new \RuntimeException('Site key storage self-test failed');
        }
        return 'e1:' . $sealed;
    }
}

final class Modes
{
    const KV = 'billing_due:default_mode';

    public static function globalDefault(): string
    {
        $mode = Kv::get(self::KV, 'off');
        return Contract::isMode($mode) ? $mode : 'off';
    }

    public static function setGlobalDefault(string $mode): void
    {
        Kv::set(self::KV, $mode);
    }

    public static function effective(?\stdClass $row): string
    {
        return $row !== null && Contract::isMode($row->mode) ? $row->mode : self::globalDefault();
    }
}

final class RateLimiter
{
    /** @return bool true while the caller is within the limit */
    public static function hit(string $name, int $limit, int $windowSeconds, int $now): bool
    {
        $bucket = hash('sha256', $name);
        $window = intdiv($now, $windowSeconds) * $windowSeconds;
        Capsule::connection()->statement(
            'INSERT INTO ' . Schema::HITS . ' (bucket, window_start, cnt) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE cnt = cnt + 1',
            [$bucket, $window]
        );
        return (int) Capsule::table(Schema::HITS)->where('bucket', $bucket)->where('window_start', $window)->value('cnt') <= $limit;
    }

    public static function purge(): void
    {
        Capsule::table(Schema::HITS)->where('window_start', '<', time() - 86400)->delete();
    }

    /** Socket address, or the proxy header chosen in the addon's existing "visitor IP source" setting. */
    public static function clientIp(): string
    {
        $source = (string) Capsule::table('tbladdonmodules')->where('module', Access::MODULE)->where('setting', 'ip_source')->value('value');
        $header = '';
        if ($source === 'cf-connecting-ip') {
            $header = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        } elseif ($source === 'x-forwarded-for') {
            // the last entry is the one our own proxy appended; earlier ones are client-supplied
            $parts = explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
            $header = trim((string) end($parts));
        }
        return filter_var($header, FILTER_VALIDATE_IP) !== false ? $header : (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }
}

/** The products whose services count when a domain has several (hosting and AMC, not domain renewals or one-off work). */
final class Products
{
    const KV = 'billing_due:products';

    /** @return int[] empty = not chosen yet: every service counts and the site key alone says which one is asking */
    public static function ticked(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', Kv::get(self::KV, '')))));
    }

    public static function set(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        sort($ids);
        Kv::set(self::KV, implode(',', $ids));
    }
}

final class Services
{
    const STATUSES = ['Active', 'Suspended'];

    /** @return \stdClass[] every service on this (already normalised) domain, Active or Suspended unless $anyStatus */
    public static function forDomain(string $domain, bool $anyStatus = false): array
    {
        $query = Capsule::table('tblhosting')->where('domain', 'like', '%' . $domain . '%');
        if (!$anyStatus) {
            $query->whereIn('domainstatus', self::STATUSES);
        }
        $rows = $query->orderBy('id')->get(['id', 'userid', 'packageid', 'domain', 'domainstatus', 'nextduedate', 'billingcycle']);
        $out = [];
        foreach ($rows as $row) {
            if (Contract::normaliseDomain((string) $row->domain) === $domain) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return \stdClass[] those whose product is ticked; all of them while nothing is ticked */
    public static function counted(array $services): array
    {
        $ticked = Products::ticked();
        return $ticked === [] ? $services : array_values(array_filter($services, function ($s) use ($ticked) {
            return in_array((int) $s->packageid, $ticked, true);
        }));
    }

    /**
     * Id of the oldest unpaid invoice for this service, or 0. An invoice counts when a line is linked to the service, or when a line
     * typed by hand (no link) names the service's domain. Always the same client's invoices only.
     */
    public static function oldestUnpaidInvoice(\stdClass $service): int
    {
        $domain = Contract::normaliseDomain((string) $service->domain);
        $rows = Capsule::table('tblinvoiceitems')->join('tblinvoices', 'tblinvoices.id', '=', 'tblinvoiceitems.invoiceid')
            ->where('tblinvoices.userid', (int) $service->userid)->where('tblinvoices.status', 'Unpaid')
            ->orderBy('tblinvoices.duedate')->orderBy('tblinvoices.id')
            ->get(['tblinvoices.id', 'tblinvoiceitems.type', 'tblinvoiceitems.relid', 'tblinvoiceitems.description']);
        foreach ($rows as $line) {
            $type = (string) $line->type;
            if ($type === 'Hosting' && (int) $line->relid === (int) $service->id) {
                return (int) $line->id;
            }
            // '' = typed on the invoice by hand, 'Item' = a billable item
            if (($type === '' || $type === 'Item') && self::names((string) $line->description, (string) $domain)) {
                return (int) $line->id;
            }
        }
        return 0;
    }

    /** True when the text names exactly this domain (or www. of it), not a subdomain, a longer domain or an email address. */
    private static function names(string $text, string $domain): bool
    {
        return $domain !== '' && preg_match('/(?<![\w.@-])(?:www\.)?' . preg_quote($domain, '/') . '(?![\w@-]|\.\w)/iu', $text) === 1;
    }
}

final class Urls
{
    public static function system(): string
    {
        $ssl = trim((string) \WHMCS\Config\Setting::getValue('SystemSSLURL'));
        return rtrim($ssl !== '' ? $ssl : trim((string) \WHMCS\Config\Setting::getValue('SystemURL')), '/');
    }

    /** Quick Pay guest link (the one in invoice emails), else the client-area invoice page. HTTPS only, otherwise null. */
    public static function payInvoice(int $invoiceId): ?string
    {
        $guest = Features::run('quick_pay', function () use ($invoiceId) {
            return \MonlamStudioWhmcs\QuickPay\HookHandlers::paymentUrl($invoiceId);
        });
        if (is_string($guest) && stripos($guest, 'https://') === 0) {
            return $guest;
        }
        $base = self::system();
        return stripos($base, 'https://') === 0 ? $base . '/viewinvoice.php?id=' . $invoiceId : null;
    }

    public static function endpoint(): string
    {
        return self::system() . '/modules/addons/' . Access::MODULE . '/billing.php';
    }
}

final class Log
{
    /** WHMCS Activity Log. Never pass a key or a signature. */
    public static function activity(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('Monlam Studio WHMCS: Website due date - ' . substr($message, 0, 400));
        }
    }
}
