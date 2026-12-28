<?php
/**
 * Billing due date endpoint and admin pages over real HTTP and MySQL, with a stand-in for WHMCS (init.php, admin.php). NOT a WHMCS runtime test.
 *
 * Needs a vendor directory with illuminate/database and an EMPTY scratch database:
 *   composer require illuminate/database:^8.83 -d /tmp/stub
 *   CREATE DATABASE mdbs_stub; CREATE USER mdbs_stub@'127.0.0.1' IDENTIFIED BY 'mdbs_stub'; GRANT ALL ON mdbs_stub.* TO mdbs_stub@'127.0.0.1';
 *   MDBS_STUB_VENDOR=/tmp/stub/vendor php tests/billing_due/http/run.php        (--keep leaves the web server's folder and data in place)
 */
require dirname(__DIR__, 2) . '/quick_pay/unit/harness.php';
$root = dirname(__DIR__, 3);
$web = sys_get_temp_dir() . '/mdbs_stub_web';
exec('rm -rf ' . escapeshellarg($web) . ' && mkdir -p ' . escapeshellarg("$web/admin") . ' ' . escapeshellarg("$web/modules/addons")
    . ' && cp -r ' . escapeshellarg("$root/modules/addons/monlam_whmcssuite") . ' ' . escapeshellarg("$web/modules/addons/"));
copy(__DIR__ . '/init.php', "$web/init.php");
copy(__DIR__ . '/admin.php', "$web/admin/addonmodules.php");

ob_start();
require "$web/init.php";
ob_end_clean();

use WHMCS\Database\Capsule as DB;

$s = DB::schema();
$s->dropAllTables();
$pdo = DB::connection()->getPdo();
foreach ([
    'tblconfiguration (setting varchar(64), value text)', 'tbladdonmodules (id int auto_increment primary key, module varchar(64), setting varchar(64), value text)',
    'tblactivitylog (id int auto_increment primary key, date datetime, description text)', 'tbladmins (id int, roleid int)', 'tblproducts (id int, name varchar(64))',
    "tblhosting (id int primary key, userid int, packageid int, domain varchar(255), domainstatus varchar(20), nextduedate date, billingcycle varchar(20))",
    'tblinvoices (id int primary key, userid int, status varchar(20), duedate date)', 'tblinvoiceitems (id int auto_increment primary key, invoiceid int, userid int, type varchar(20), relid int)',
] as $ddl) {
    $pdo->exec("CREATE TABLE $ddl ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
$pdo->exec("SET sql_mode=''");
DB::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://billing.example.net/']);
DB::table('tbladdonmodules')->insert([['module' => 'monlam_whmcssuite', 'setting' => 'version', 'value' => '0.3.5'], ['module' => 'monlam_whmcssuite', 'setting' => 'access', 'value' => '1']]);
DB::table('tbladmins')->insert([['id' => 1, 'roleid' => 1], ['id' => 2, 'roleid' => 2]]);
DB::table('tblproducts')->insert(['id' => 1, 'name' => 'Business Hosting']);
$in = function (int $days) { return date('Y-m-d', strtotime(sprintf("%+d days", $days))); };
$svc = function ($id, $user, $domain, $status, $due, $cycle) { DB::table('tblhosting')->insert(['id' => $id, 'userid' => $user, 'packageid' => 1, 'domain' => $domain, 'domainstatus' => $status, 'nextduedate' => $due, 'billingcycle' => $cycle]); };
$svc(1, 10, 'https://www.Example.org/', 'Active', $in(20), 'Annually');
$svc(2, 11, 'suspended.org', 'Suspended', $in(-3), 'Monthly');
$svc(3, 12, 'gone.org', 'Terminated', $in(20), 'Monthly');
$svc(4, 13, 'free.org', 'Active', '0000-00-00', 'Free Account');
$svc(5, 14, 'notexample.org', 'Active', $in(50), 'Annually');
$svc(6, 15, 'twice.org', 'Active', $in(10), 'Monthly');
$svc(7, 15, 'twice.org', 'Active', $in(40), 'Annually');
$inv = function ($id, $user, $status, $due, $relid, $type = 'Hosting') { DB::table('tblinvoices')->insert(['id' => $id, 'userid' => $user, 'status' => $status, 'duedate' => $due]); DB::table('tblinvoiceitems')->insert(['invoiceid' => $id, 'userid' => $user, 'type' => $type, 'relid' => $relid]); };
$inv(100, 10, 'Paid', $in(-400), 1);
$inv(101, 10, 'Unpaid', $in(20), 1);
$inv(102, 10, 'Unpaid', $in(5), 1);
$inv(103, 10, 'Unpaid', $in(1), 1, 'Addon');

$port = 8791;
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $web], [['file', '/dev/null', 'r'], ['file', "$web/server.log", 'a'], ['file', "$web/server.log", 'a']], $pipes, $web, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']));
register_shutdown_function(function () use ($server) { proc_terminate($server); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$http = function (string $path, ?string $body, array $headers = [], string $method = '') use ($port) {
    $c = curl_init("http://127.0.0.1:$port$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROXY => '', CURLOPT_CUSTOMREQUEST => $method !== '' ? $method : ($body === null ? 'GET' : 'POST')]);
    if ($body !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $body);
    }
    $r = curl_exec($c);
    return [curl_getinfo($c, CURLINFO_HTTP_CODE), $r, curl_getinfo($c, CURLINFO_CONTENT_TYPE)];
};
$api = '/modules/addons/monlam_whmcssuite/billing.php';
$raw = function (string $body, string $method = 'POST') use ($http, $api) { $r = $http($api, $body, ['Content-Type: application/json'], $method); return [$r[0], json_decode($r[1], true)]; };
$key = function (int $id): string { return decrypt(substr(DB::table('mod_monlam_sitekeys')->where('serviceid', $id)->value('sitekey'), 3)); };
$ask = function (string $domain, string $k, ?int $ts = null) use ($raw) { $ts = $ts ?? time(); return $raw(json_encode(['v' => 1, 'domain' => $domain, 'ts' => $ts, 'sig' => hash_hmac('sha256', "$domain\n$ts", $k)])); };
$err = function (string $code, int $status) { return [$status, ['ok' => false, 'error' => $code]]; };
$admin = function (string $query, ?array $post = null, string $cookie = 'admin=1') use ($http) { return $http('/admin/addonmodules.php?' . $query, $post === null ? null : http_build_query($post), ["Cookie: $cookie"]); };
$tab = 'module=monlam_whmcssuite&feature=billing_due';
$reset = function () { DB::table('mod_monlam_billing_hits')->delete(); };

group('Upgrade');
t('before the upgrade has run, the endpoint answers "disabled"', function () use ($ask, $err) {
    eq($err('disabled', 503), $ask('example.org', 'x'));
});
require "$web/modules/addons/monlam_whmcssuite/monlam_whmcssuite.php";
t('upgrade creates the tables, keeps other feature states and leaves the new feature off; repeating it is harmless', function () use ($ask, $err) {
    MonlamWhmcsSuite\Core\Kv::install();
    MonlamWhmcsSuite\Core\Kv::set('state:quick_pay', 'enabled');
    monlam_whmcssuite_upgrade(['version' => '0.3.5']);
    monlam_whmcssuite_upgrade(['version' => '0.3.5']);
    eq(['enabled', 'disabled', 'disabled'], array_map(['MonlamWhmcsSuite\Core\Features', 'state'], ['quick_pay', 'pause_reminders', 'billing_due']));
    eq($err('disabled', 403), $ask('example.org', 'x'));
});

group('Admin');
t('name, tab, endpoint URL and list; keys are created and masked; enabling works', function () use ($admin, $tab, $key) {
    $r = $admin('module=monlam_whmcssuite&feature=settings', ['token' => 'stub-token', 'mdbs_action' => 'set_state', 'feature' => 'billing_due', 'state' => 'enabled']);
    ok(strpos($r[1], 'is now enabled') !== false);
    $r = $admin($tab);
    ok(strpos($r[1], '<h1>Monlam Studio WHMCS</h1>') !== false && strpos($r[1], 'Monlam WHMCS Suite') === false, 'name');
    ok(strpos($r[1], 'https://billing.example.net/modules/addons/monlam_whmcssuite/billing.php') !== false, 'endpoint');
    ok(strpos($r[1], 'suspended.org') !== false && strpos($r[1], 'gone.org') === false, 'only active and suspended');
    ok((bool) preg_match('/^[a-f0-9]{64}$/', $key(1)) && $key(1) !== $key(2), 'keys');
    ok(strpos($r[1], '&bull;</code>') === false && strpos($r[1], substr($key(1), -4) . '</code>') !== false, 'masked key');
    ok(strpos(DB::table('mod_monlam_sitekeys')->where('serviceid', 1)->value('sitekey'), $key(1)) === false, 'encrypted at rest');
});
t('search, single-service view and other tabs render', function () use ($admin, $tab) {
    $r = $admin($tab . '&q=twice');
    ok(strpos($r[1], 'twice.org') !== false && strpos($r[1], 'free.org') === false);
    $r = $admin($tab . '&service=2');
    ok(strpos($r[1], 'suspended.org') !== false && strpos($r[1], 'twice.org') === false);
    foreach (['overview', 'settings', 'logs', 'pause_reminders'] as $f) {
        $r = $admin('module=monlam_whmcssuite&feature=' . $f);
        ok($r[0] === 200 && strpos($r[1], 'unexpected error') === false && strpos($r[1], 'v0.4.0') !== false, $f);
    }
});
t('changes need the token, addon access and the permission', function () use ($admin, $tab) {
    $post = ['monlam_billing_action' => 'set_default', 'mode' => 'always'];
    ok(strpos($admin($tab, $post)[1], 'Security token invalid') !== false);
    ok(strpos($admin($tab, $post + ['token' => 'stub-token'], 'admin=1; deny=1')[1], 'You need the role permission') !== false);
    ok(strpos($admin($tab, $post + ['token' => 'stub-token'], 'admin=2')[1], 'does not have access') !== false);
    ok(strpos($admin($tab, ['token' => 'stub-token', 'mode' => 'weekly'] + $post)[1], 'Unknown display setting') !== false);
    eq(null, DB::table('mod_md_bsuite_kv')->where('k', 'billing_due:default_mode')->value('v'));
});
t('service page: shows key and mode, saves the mode, hides both without addon access', function () use ($admin, $key) {
    $r = $admin('service_page=5');
    ok(strpos($r[1], 'value="' . $key(5) . '"') !== false && strpos($r[1], 'monlamRegenerate') !== false);
    $admin('service_page=5', ['monlam_billing_service' => 5, 'monlam_billing_mode' => '2_months']);
    eq('2_months', DB::table('mod_monlam_sitekeys')->where('serviceid', 5)->value('mode'));
    $admin('service_page=5', ['monlam_billing_service' => 5, 'monlam_billing_mode' => 'off'], 'admin=1; deny=1');
    $admin('service_page=5', ['monlam_billing_service' => 5, 'monlam_billing_mode' => 'off'], 'admin=2');
    $admin('service_page=5', ['unrelated' => 1]);
    eq('2_months', DB::table('mod_monlam_sitekeys')->where('serviceid', 5)->value('mode'));
    ok(strpos($admin('service_page=5', null, 'admin=2')[1], 'site key') === false);
});

group('Endpoint');
t('an unpaid invoice is reported without a link when the System URL is not HTTPS', function () use ($ask, $key) {
    DB::table('mod_monlam_sitekeys')->where('serviceid', 1)->update(['mode' => 'always']);
    DB::table('tblconfiguration')->update(['value' => 'http://billing.example.net']);
    $r = $ask('example.org', $key(1))[1];
    DB::table('tblconfiguration')->update(['value' => 'https://billing.example.net/']);
    DB::table('mod_monlam_sitekeys')->where('serviceid', 1)->update(['mode' => null]);
    eq([true, null], [$r['unpaid_invoice'], $r['pay_url']]);
});
$off = ['ok' => true, 'show' => false, 'mode' => 'off', 'next_due_date' => null, 'days_until_due' => null, 'billing_cycle' => null, 'unpaid_invoice' => false, 'pay_url' => null];
t('mode off (the default): 200 with show=false, last seen updated', function () use ($ask, $key, $off) {
    eq([200, $off], $ask('example.org', $key(1)));
    ok(DB::table('mod_monlam_sitekeys')->where('serviceid', 1)->value('last_seen_at') !== null);
    eq(null, DB::table('mod_monlam_sitekeys')->where('serviceid', 2)->value('last_seen_at'));
});
t('the answer is clean JSON although WHMCS printed something while booting', function () use ($http, $api) {
    $r = $http($api, '{}');
    eq([400, '{"ok":false,"error":"bad_request"}', 'application/json'], $r);
});
t('global default applies; date, days, cycle and the OLDEST unpaid hosting invoice', function () use ($admin, $tab, $ask, $key, $in) {
    ok(strpos($admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_default', 'mode' => '1_month'])[1], 'Global default saved') !== false);
    eq([200, ['ok' => true, 'show' => true, 'mode' => '1_month', 'next_due_date' => $in(20), 'days_until_due' => 20, 'billing_cycle' => 'Annually',
        'unpaid_invoice' => true, 'pay_url' => 'https://billing.example.net/viewinvoice.php?id=102']], $ask('example.org', $key(1)));
});
t('per-service setting wins over the default; suspended and overdue works; no pay_url without an unpaid invoice', function () use ($admin, $tab, $ask, $key, $in) {
    eq([200, ['ok' => true, 'show' => true, 'mode' => '1_month', 'next_due_date' => $in(-3), 'days_until_due' => -3, 'billing_cycle' => 'Monthly',
        'unpaid_invoice' => false, 'pay_url' => null]], $ask('suspended.org', $key(2)));
    $admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_mode', 'service' => 2, 'mode' => 'off']);
    eq('off', $ask('suspended.org', $key(2))[1]['mode']);
    $r = $ask('notexample.org', $key(5))[1];
    eq(['2_months', true, 50], [$r['mode'], $r['show'], $r['days_until_due']]);
    $admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_mode', 'service' => 5, 'mode' => '']);
    $r = $ask('notexample.org', $key(5))[1];
    eq(['1_month', false, 50], [$r['mode'], $r['show'], $r['days_until_due']]);
});
t('free service has no date', function () use ($ask, $key) {
    $r = $ask('free.org', $key(4))[1];
    eq([false, null, null, 'Free Account'], [$r['show'], $r['next_due_date'], $r['days_until_due'], $r['billing_cycle']]);
});
t('two services on one domain: the key decides', function () use ($ask, $key) {
    eq([10, 40], [$ask('twice.org', $key(6))[1]['days_until_due'], $ask('twice.org', $key(7))[1]['days_until_due']]);
});
t('refusals', function () use ($raw, $ask, $key, $err) {
    eq($err('bad_request', 400), $raw('', 'GET'));
    eq($err('bad_request', 400), $raw('{"v":1', 'POST'));
    eq($err('bad_request', 400), $raw(str_repeat(' ', 5000) . '{}', 'POST'));
    eq($err('bad_request', 400), $ask('www.example.org', $key(1)));
    eq($err('stale_request', 401), $ask('example.org', $key(1), time() - 310));
    eq($err('stale_request', 401), $ask('example.org', $key(1), time() + 310));
    eq($err('not_found', 404), $ask('gone.org', $key(1)));
    eq($err('not_found', 404), $ask('ample.org', $key(1)));
    eq($err('bad_signature', 401), $ask('example.org', $key(2)));
});
t('regenerating replaces the key at once', function () use ($admin, $tab, $ask, $key, $err) {
    $old = $key(1);
    ok(strpos($admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'regenerate', 'service' => 1])[1], 'New site key created') !== false);
    ok($old !== $key(1));
    eq($err('bad_signature', 401), $ask('example.org', $old));
    eq(200, $ask('example.org', $key(1))[0]);
});
t('the sign-request script gets an answer', function () use ($port, $api, $key, $root) {
    $env = 'MONLAM_SITE_KEY=' . $key(1) . ' no_proxy=127.0.0.1 ';
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/tools/sign-billing-request.php") . ' ' . escapeshellarg("http://127.0.0.1:$port$api") . ' https://www.Example.org/';
    ok(strpos((string) shell_exec($env . $cmd . ' --send'), '"ok":true') !== false, 'send');
    ok(strpos((string) shell_exec($env . 'sh -c ' . escapeshellarg('eval "$(' . $cmd . ')"')), '"ok":true') !== false, 'printed curl command');
});
t('30 signed requests an hour per IP and service, then 429; other services are unaffected', function () use ($ask, $key, $err, $reset) {
    if (time() % 3600 > 3570) {
        sleep(31); // do not straddle the hourly window
    }
    $reset();
    for ($i = 0; $i < 30; $i++) {
        eq(200, $ask('example.org', $key(1))[0], "request $i");
    }
    eq($err('rate_limited', 429), $ask('example.org', $key(1)));
    eq(200, $ask('twice.org', $key(6))[0]);
});
t('failures are logged without key or signature, at most 30 per address and hour', function () use ($ask, $err, $key, $reset) {
    $reset();
    DB::table('tblactivitylog')->delete();
    for ($i = 0; $i < 35; $i++) {
        eq($err('bad_signature', 401), $ask('example.org', 'wrong'));
    }
    $log = DB::table('tblactivitylog')->pluck('description')->all();
    eq(30, count($log));
    eq('Monlam Studio WHMCS: WordPress due date - request refused: bad_signature for example.org from 127.0.0.1', $log[0]);
    foreach ($log as $line) {
        ok(!preg_match('/[a-f0-9]{32}/', $line));
    }
});
t('daily cron removes old counters', function () {
    DB::table('mod_monlam_billing_hits')->insert(['bucket' => 'old', 'window_start' => time() - 90000, 'cnt' => 1]);
    MonlamWhmcsSuite\Core\Features::reset();
    MonlamWhmcsSuite\Core\Hooks::dailyCron();
    ok(!DB::table('mod_monlam_billing_hits')->where('bucket', 'old')->exists() && DB::table('mod_monlam_billing_hits')->count() > 0);
});
$log = (string) file_get_contents("$web/server.log");
t('no PHP warnings on the server', function () use ($log) {
    ok(!preg_match('/PHP (Warning|Notice|Deprecated|Fatal)[^\n]*monlam_whmcssuite[^\n]*/', $log, $m), $m[0] ?? '');
});
finish();
