<?php
/**
 * Automatic pairing: request parsing, address rules, the call back with simulated sites, and the real HTTPS fetch
 * against a throw-away local server (needs the openssl and python3 programs). No WHMCS, no database.
 *   php tests/billing_due/pairing.php
 */
define('WHMCS', true);
require dirname(__DIR__) . '/quick_pay/unit/harness.php';
$lib = dirname(__DIR__, 2) . '/modules/addons/monlam_studio_whmcs/features/billing_due/lib/';
require $lib . 'Contract.php';
require $lib . 'Pairing.php';

use MonlamStudioWhmcs\BillingDue\Callback;
use MonlamStudioWhmcs\BillingDue\Pairing;

$nonce = str_repeat('0123456789abcdef', 4);
$challenge = 'a8ae6e6ee929abea3afcfc5258c8ccd6f85273e0d4626d26c7279f3250f77c8e';

group('Request');
$good = ['v' => 1, 'domain' => 'example.org', 'ts' => 1767000000, 'challenge' => $challenge];
t('the shared test vector', function () use ($nonce, $challenge) {
    eq($challenge, hash('sha256', $nonce));
});
t('accepts a well-formed request and rejects anything else', function () use ($good) {
    eq(['domain' => 'example.org', 'ts' => 1767000000, 'challenge' => $good['challenge']], Pairing::parse(json_encode($good)));
    foreach ([['v' => 2], ['v' => '1'], ['ts' => '1767000000'], ['domain' => 'www.example.org'], ['domain' => 'https://example.org'], ['domain' => 'example.org:8080'],
        ['challenge' => 'abc'], ['challenge' => strtoupper($good['challenge'])], ['challenge' => null]] as $change) {
        eq(null, Pairing::parse(json_encode($change + $good)), json_encode($change));
    }
});

group('Addresses');
t('only public addresses', function () {
    foreach (['93.184.216.34', '8.8.8.8', '103.21.244.1', '2606:4700::1111', '2a00:1450:4009::200e'] as $ip) {
        ok(Callback::isPublic($ip), $ip);
    }
    foreach (['0.0.0.0', '10.0.0.1', '127.0.0.1', '100.64.0.1', '169.254.169.254', '172.16.0.1', '192.168.1.1', '192.0.2.1', '198.18.0.1', '224.0.0.1', '255.255.255.255',
        '::', '::1', 'fe80::1', 'fc00::1', 'fd12::1', '::ffff:127.0.0.1', '::ffff:8.8.8.8', '64:ff9b::7f00:1', '2002:7f00:1::', '2001:db8::1', '2001::1', 'ff02::1', 'nonsense'] as $ip) {
        ok(!Callback::isPublic($ip), $ip);
    }
});

group('Call back (simulated sites)');
$public = function () { return ['93.184.216.34']; };
$answer = function (int $status, $body, array &$calls = null) {
    return function ($host, $ip, $sent) use ($status, $body, &$calls) {
        $calls[] = [$host, $ip, $sent];
        return ['', $status, is_string($body) ? $body : json_encode($body)];
    };
};
t('the right nonce confirms; the request carries the challenge and goes to the checked address', function () use ($public, $answer, $nonce, $challenge) {
    $calls = [];
    eq('', Callback::confirm('example.org', $challenge, $public, $answer(200, ['ok' => true, 'nonce' => $nonce], $calls)));
    eq([['example.org', '93.184.216.34', '{"v":1,"challenge":"' . $challenge . '"}']], $calls);
});
t('a site whose main address uses www', function () use ($public, $nonce, $challenge) {
    $fetch = function ($host) use ($nonce) { return $host === 'www.example.org' ? ['', 200, json_encode(['ok' => true, 'nonce' => $nonce])] : ['', 301, '']; };
    eq('', Callback::confirm('example.org', $challenge, $public, $fetch));
});
t('every kind of wrong answer is refused, after trying both names', function () use ($public, $answer, $challenge) {
    foreach ([[404, ['ok' => false], 'HTTP 404'], [302, '', 'redirects are not followed'], [200, '<html>', 'not the expected JSON'], [200, ['ok' => true], 'not the expected JSON'],
        [200, ['ok' => 'true', 'nonce' => str_repeat('a', 64)], 'not the expected JSON'], [200, ['ok' => true, 'nonce' => str_repeat('a', 64)], 'wrong nonce']] as [$status, $body, $expect]) {
        $calls = [];
        $why = Callback::confirm('example.org', $challenge, $public, $answer($status, $body, $calls));
        ok(strpos($why, $expect) !== false, $why);
        eq(2, count($calls));
    }
});
t('private addresses, IP literals and unknown names are never contacted', function () use ($challenge) {
    $never = function () { throw new RuntimeException('contacted'); };
    foreach (['127.0.0.1', '10.1.2.3', '2130706433.0x7f', 'localhost'] as $domain) {
        ok(strpos(Callback::confirm($domain, $challenge, function () { return ['93.184.216.34']; }, $never), 'not a public host name') !== false, $domain);
    }
    ok(strpos(Callback::confirm('intranet.example', $challenge, function () { return ['93.184.216.34', '10.0.0.5']; }, $never), 'private or reserved') !== false);
    ok(strpos(Callback::confirm('gone.example', $challenge, function () { return []; }, $never), 'does not resolve') !== false);
});

group('HTTPS fetch (local server)');
$dir = sys_get_temp_dir() . '/mdbs_pair_tls_' . getmypid();
mkdir($dir);
exec('openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=site.test -addext subjectAltName=DNS:site.test -keyout ' . escapeshellarg("$dir/key.pem") . ' -out ' . escapeshellarg("$dir/cert.pem") . ' 2>/dev/null');
file_put_contents("$dir/server.py", <<<'PY'
import http.server, ssl, sys, json, os
d = sys.argv[1]
mode = lambda: open(os.path.join(d, 'mode')).read()
class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_POST(self):
        sent = self.rfile.read(int(self.headers['Content-Length'])).decode()
        m = mode()
        if m == 'redirect':
            self.send_response(302); self.send_header('Location', 'https://example.org/'); self.end_headers(); return
        out = json.dumps({'path': self.path, 'host': self.headers['Host'], 'sent': sent}) if m == 'echo' else 'x' * 100000
        self.send_response(200); self.end_headers()
        try: self.wfile.write(out.encode())
        except Exception: pass
s = http.server.ThreadingHTTPServer(('127.0.0.1', 0), H)
c = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); c.load_cert_chain(os.path.join(d, 'cert.pem'), os.path.join(d, 'key.pem'))
s.socket = c.wrap_socket(s.socket, server_side=True)
open(os.path.join(d, 'port'), 'w').write(str(s.server_port))
s.serve_forever()
PY);
file_put_contents("$dir/mode", 'echo');
$server = proc_open(['python3', '-I', "$dir/server.py", $dir], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($server, $dir) { proc_terminate($server); exec('rm -rf ' . escapeshellarg($dir)); });
for ($i = 0; $i < 50 && !is_file("$dir/port"); $i++) {
    usleep(100000);
}
usleep(100000);
$port = (int) file_get_contents("$dir/port");
t('connects to the given address under the site name, at the pair-confirm route', function () use ($port, $dir) {
    $r = Callback::fetch('site.test', '127.0.0.1', '{"v":1}', $port, "$dir/cert.pem");
    eq(['', 200], [$r[0], $r[1]]);
    eq(['path' => '/?rest_route=/monlam-studio/v1/pair-confirm', 'host' => "site.test:$port", 'sent' => '{"v":1}'], json_decode($r[2], true));
});
t('verifies the certificate and the name', function () use ($port, $dir) {
    ok(Callback::fetch('site.test', '127.0.0.1', '{}', $port)[0] !== '', 'untrusted certificate');
    ok(Callback::fetch('other.test', '127.0.0.1', '{}', $port, "$dir/cert.pem")[0] !== '', 'wrong name');
});
t('does not follow redirects and stops at the size limit', function () use ($port, $dir) {
    file_put_contents("$dir/mode", 'redirect');
    eq(['', 302], array_slice(Callback::fetch('site.test', '127.0.0.1', '{}', $port, "$dir/cert.pem"), 0, 2));
    file_put_contents("$dir/mode", 'big');
    eq('the answer is too large', Callback::fetch('site.test', '127.0.0.1', '{}', $port, "$dir/cert.pem")[0]);
});
finish();
