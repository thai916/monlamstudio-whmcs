<?php
/**
 * Monlam Studio WHMCS (Billing due date for websites) - automatic pairing ("pairing v1") with the Monlam Studio website plugins
 *
 * A site asks for its key with the SHA-256 of a random secret. WHMCS calls the site's own domain and asks for that secret:
 * only the real site has it. The key is then returned in the reply to the site's request.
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
final class Pairing
{
    const VERSION = 1;
    const KV = 'billing_due:pairing';
    const HTTP_STATUS = ['bad_request' => 400, 'stale_request' => 401, 'disabled' => 403, 'not_found' => 404, 'ambiguous' => 409, 'confirm_failed' => 424, 'rate_limited' => 429];
    /** Many client sites share one hosting server's address, so the per-address limit is generous. */
    const PER_IP_HOUR = 200;
    const PER_DOMAIN_AND_IP_HOUR = 6;
    const PER_DOMAIN_HOUR = 20;

    /** Off until an administrator switches it on. */
    public static function enabled(): bool
    {
        return Kv::get(self::KV, '0') === '1';
    }

    public static function setEnabled(bool $on): void
    {
        Kv::set(self::KV, $on ? '1' : '0');
    }

    public static function url(): string
    {
        return Urls::system() . '/modules/addons/' . Access::MODULE . '/pair.php';
    }

    public static function handle(): void
    {
        $body = (string) file_get_contents('php://input', false, null, 0, Endpoint::MAX_BODY + 1);
        list($status, $payload) = self::respond((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $body, time());
        Endpoint::send($status, $payload);
    }

    /** @return array|null ['domain' => string, 'ts' => int, 'challenge' => string], or null for a malformed request */
    public static function parse(string $body): ?array
    {
        $in = json_decode($body, true, 8);
        if (!is_array($in) || !isset($in['v'], $in['domain'], $in['ts'], $in['challenge']) || $in['v'] !== self::VERSION) {
            return null;
        }
        if (!is_string($in['domain']) || !is_int($in['ts']) || !is_string($in['challenge']) || !preg_match('/^[a-f0-9]{64}$/D', $in['challenge'])) {
            return null;
        }
        $domain = $in['domain'];
        if (strlen($domain) > 253 || !preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/D', $domain) || Contract::normaliseDomain($domain) !== $domain) {
            return null;
        }
        return ['domain' => $domain, 'ts' => $in['ts'], 'challenge' => $in['challenge']];
    }

    /**
     * @param callable|null $confirm fn(string $domain, string $challenge): string, '' when the site proved itself, else why not
     * @return array [int HTTP status, array payload]
     */
    public static function respond(string $method, string $body, int $now, ?callable $confirm = null): array
    {
        $request = $method === 'POST' && strlen($body) <= Endpoint::MAX_BODY ? self::parse($body) : null;
        if ($request === null) {
            return self::refuse('bad_request', $now);
        }
        $domain = $request['domain'];
        $platform = Contract::platform($body);
        if (!Features::newOperationsAllowed('billing_due') || !self::enabled()) {
            return self::refuse('disabled', $now, $domain);
        }
        $ip = RateLimiter::clientIp();
        if (!RateLimiter::hit('pair-ip|' . $ip, self::PER_IP_HOUR, 3600, $now)
            || !RateLimiter::hit('pair|' . $ip . '|' . $domain, self::PER_DOMAIN_AND_IP_HOUR, 3600, $now)
            || !RateLimiter::hit('pair-domain|' . $domain, self::PER_DOMAIN_HOUR, 3600, $now)) {
            return self::refuse('rate_limited', $now, $domain);
        }
        if (!Contract::isFresh($request['ts'], $now)) {
            return self::refuse('stale_request', $now, $domain, 0, '', $platform);
        }
        $onDomain = Services::forDomain($domain);
        $services = Services::counted($onDomain);
        if ($services === []) {
            return self::refuse('not_found', $now, $domain, 0, $onDomain === [] ? '' : 'the services on this domain are not of a ticked product: ' . self::ids($onDomain), $platform);
        }
        // With products ticked, one client's services share one answer; without, or across clients, a person has to choose.
        $clients = array_unique(array_map(function ($s) { return (int) $s->userid; }, $services));
        if (count($services) > 1 && (Products::ticked() === [] || count($clients) > 1)) {
            return self::refuse('ambiguous', $now, $domain, 0, self::ids($services), $platform);
        }
        $shown = array_values(array_filter($services, function ($s) { return Modes::effective(SiteKeys::row((int) $s->id)) !== 'off'; }));
        $serviceId = (int) ($shown[0] ?? $services[0])->id;
        $why = $confirm === null ? Callback::confirm($domain, $request['challenge']) : $confirm($domain, $request['challenge']);
        if ($why !== '') {
            return self::refuse('confirm_failed', $now, $domain, $serviceId, $why, $platform);
        }
        // Creates a key only for a service that has none; an existing key is never replaced.
        $key = SiteKeys::plain(SiteKeys::ensure($serviceId));
        if ($key === '') {
            Attempts::failed($domain, $serviceId, 'disabled', 'the stored site key cannot be read: regenerate it, then pair again', $now);
            Attempts::platform($domain, $platform, false);
            Log::activity('automatic pairing failed for ' . $domain . ': the site key of service #' . $serviceId . ' cannot be read');
            return [503, ['ok' => false, 'error' => 'disabled']];
        }
        Attempts::connected($domain, $serviceId, $now);
        Attempts::platform($domain, $platform, true);
        Log::activity('automatic pairing: ' . $domain . ' connected to service #' . $serviceId);
        return [200, ['ok' => true, 'domain' => $domain, 'endpoint' => Urls::endpoint(), 'site_key' => $key]];
    }

    private static function ids(array $services): string
    {
        return implode(', ', array_map(function ($s) { return '#' . (int) $s->id; }, $services));
    }

    /** @param int|null $serviceId null = do not list the attempt on the admin page */
    private static function refuse(string $error, int $now, string $domain = '', ?int $serviceId = null, string $detail = '', ?string $platform = null): array
    {
        $ip = RateLimiter::clientIp();
        // The endpoint is public: cap what one address can write to the Activity Log and to the attempts list.
        if (RateLimiter::hit('pair-failure|' . $ip, self::PER_IP_HOUR, 3600, $now)) {
            if ($serviceId !== null) {
                Attempts::failed($domain, $serviceId, $error, $detail, $now);
                Attempts::platform($domain, $platform, false);
            }
            Log::activity('automatic pairing refused: ' . $error . ($domain === '' ? '' : ' for ' . $domain) . ($detail === '' ? '' : ' (' . $detail . ')') . ' from ' . $ip);
        }
        return [self::HTTP_STATUS[$error], ['ok' => false, 'error' => $error]];
    }
}

/** The call back to the site. Only public addresses, HTTPS with verification, no redirects, and the checked address is the one used. */
final class Callback
{
    const PATH = '/?rest_route=/monlam-studio/v1/pair-confirm';
    const CONNECT_TIMEOUT = 5;
    const TIMEOUT = 12;
    const MAX_RESPONSE = 4096;
    /** A dotted name with a letter top-level domain: no IP address in any spelling, no single-label local name. */
    const PUBLIC_NAME = '/\.(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/D';

    /**
     * @param callable|null $resolve fn(string $host): string[] addresses
     * @param callable|null $fetch   fn(string $host, string $ip, string $body): array [string $why, int $status, string $response]
     * @return string '' when the site returned the secret behind the challenge, otherwise the reason(s)
     */
    public static function confirm(string $domain, string $challenge, ?callable $resolve = null, ?callable $fetch = null): string
    {
        $body = (string) json_encode(['v' => Pairing::VERSION, 'challenge' => $challenge]);
        $reasons = [];
        // Checked on the domain itself, so that "www." cannot make a local name or a number look like a public one.
        if (!preg_match(self::PUBLIC_NAME, $domain)) {
            return $domain . ': not a public host name';
        }
        foreach ([$domain, 'www.' . $domain] as $host) {
            $why = self::attempt($host, $challenge, $body, $resolve ?? [self::class, 'resolve'], $fetch ?? [self::class, 'fetch']);
            if ($why === '') {
                return '';
            }
            $reasons[] = $host . ': ' . $why;
        }
        return implode('; ', $reasons);
    }

    private static function attempt(string $host, string $challenge, string $body, callable $resolve, callable $fetch): string
    {
        $ips = $resolve($host);
        if ($ips === []) {
            return 'the name does not resolve';
        }
        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                return 'the name points to a private or reserved address';
            }
        }
        list($why, $status, $response) = $fetch($host, $ips[0], $body);
        if ($why !== '') {
            return $why;
        }
        if ($status !== 200) {
            return 'HTTP ' . $status . ($status >= 300 && $status < 400 ? ' (redirects are not followed)' : '');
        }
        $in = json_decode($response, true, 4);
        if (!is_array($in) || ($in['ok'] ?? null) !== true || !is_string($in['nonce'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $in['nonce'])) {
            return 'the answer is not the expected JSON';
        }
        return hash_equals($challenge, hash('sha256', $in['nonce'])) ? '' : 'wrong nonce';
    }

    /** @return string[] IPv4 addresses first */
    public static function resolve(string $host): array
    {
        $ips = gethostbynamel($host . '.') ?: [];
        foreach ((function_exists('dns_get_record') ? @dns_get_record($host . '.', DNS_AAAA) : []) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        return $ips;
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $bin = (string) inet_pton($ip);
        if (strlen($bin) === 4) {
            $blocked = ['0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3'];
        } else {
            // Only global unicast, without the ranges that wrap or tunnel an IPv4 address.
            if (!self::inRange($bin, '2000::/3')) {
                return false;
            }
            $blocked = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];
        }
        foreach ($blocked as $range) {
            if (self::inRange($bin, $range)) {
                return false;
            }
        }
        return true;
    }

    private static function inRange(string $bin, string $cidr): bool
    {
        list($net, $bits) = explode('/', $cidr);
        $net = (string) inet_pton($net);
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (strlen($net) !== strlen($bin) || substr($bin, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        return $rest === 0 || (ord($bin[$bytes]) >> (8 - $rest)) === (ord($net[$bytes]) >> (8 - $rest));
    }

    /** @return array [string $why ('' when an HTTP answer arrived), int $status, string $response] */
    public static function fetch(string $host, string $ip, string $body, int $port = 443, string $caFile = ''): array
    {
        if (!function_exists('curl_init')) {
            return ['the PHP curl extension is missing', 0, ''];
        }
        $response = '';
        $tooLarge = false;
        $c = curl_init('https://' . $host . ($port === 443 ? '' : ':' . $port) . self::PATH);
        curl_setopt_array($c, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Expect:'],
            CURLOPT_USERAGENT => 'MonlamStudioWHMCS-Pairing/1',
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ip],
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$response, &$tooLarge) {
                if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE) {
                    $tooLarge = true;
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ] + ($caFile === '' ? [] : [CURLOPT_CAINFO => $caFile]));
        $ok = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        $errno = curl_errno($c);
        curl_close($c);
        if ($tooLarge) {
            return ['the answer is too large', $status, ''];
        }
        if ($ok === false) {
            return ['connection failed (curl error ' . $errno . ')', 0, ''];
        }
        return ['', $status, $response];
    }
}

/** What happened to each domain that asked, for the admin page. Never holds a secret or a key. */
final class Attempts
{
    const MAX_ROWS = 1000;
    const KEEP_FAILED_DAYS = 90;

    public static function connected(string $domain, int $serviceId, int $now): void
    {
        self::save($domain, ['serviceid' => $serviceId, 'connected_at' => date('Y-m-d H:i:s', $now), 'error' => null, 'detail' => null, 'error_at' => null]);
    }

    /** A later failure does not erase an earlier successful connection. */
    public static function failed(string $domain, int $serviceId, string $error, string $detail, int $now): void
    {
        $data = ['error' => $error, 'detail' => substr($detail, 0, 250), 'error_at' => date('Y-m-d H:i:s', $now)];
        if ($serviceId > 0) {
            $data['serviceid'] = $serviceId;
        }
        self::save($domain, $data);
    }

    /** A failed attempt never relabels a connected domain: the field is unsigned. */
    public static function platform(string $domain, ?string $platform, bool $connected): void
    {
        try {
            $query = Capsule::table(Schema::PAIRS)->where('domain', $domain);
            if (!$connected) {
                $query->whereNull('connected_at');
            }
            $query->update(['platform' => $platform]);
        } catch (\Throwable $e) {
            // The column appears when the upgrade runs; until then pairing works without the label.
        }
    }

    private static function save(string $domain, array $data): void
    {
        $table = function () { return Capsule::table(Schema::PAIRS); };
        if (!$table()->where('domain', $domain)->exists()) {
            if ($table()->count() >= self::MAX_ROWS && !isset($data['connected_at'])) {
                return; // full of junk: connections are still recorded
            }
            $table()->insertOrIgnore(['domain' => $domain]);
        }
        $table()->where('domain', $domain)->update($data);
    }

    /** @return \stdClass[] failures first, then connections, newest first */
    public static function recent(int $limit): array
    {
        $out = [];
        foreach (Capsule::table(Schema::PAIRS)->orderByRaw('(error IS NULL), COALESCE(error_at, connected_at) DESC, domain')->limit($limit)->get() as $row) {
            $out[] = (object) (array) $row;
        }
        return $out;
    }

    public static function counts(): array
    {
        return [
            Capsule::table(Schema::PAIRS)->whereNotNull('connected_at')->count(),
            Capsule::table(Schema::PAIRS)->whereNull('connected_at')->count(),
        ];
    }

    public static function purge(): void
    {
        Capsule::table(Schema::PAIRS)->whereNull('connected_at')->where('error_at', '<', date('Y-m-d H:i:s', time() - self::KEEP_FAILED_DAYS * 86400))->delete();
    }
}
