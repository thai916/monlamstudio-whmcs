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
    . ' && cp -r ' . escapeshellarg("$root/modules/addons/monlam_studio_whmcs") . ' ' . escapeshellarg("$root/modules/addons/monlam_whmcssuite") . ' ' . escapeshellarg("$web/modules/addons/"));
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
    'tblactivitylog (id int auto_increment primary key, date datetime, description text)', 'tblticketdepartments (id int primary key, name varchar(64), `order` int)', 'tbladmins (id int, roleid int)', 'tblproducts (id int, name varchar(64))',
    "tblhosting (id int primary key, userid int, packageid int, domain varchar(255), domainstatus varchar(20), nextduedate date, billingcycle varchar(20))",
    'tblclients (id int, currency int)', 'tblcurrencies (id int, code char(3))', 'tblinvoices (id int primary key, userid int, status varchar(20), duedate date, paymentmethod varchar(20) default "razorpay")', 'tblpaymentgateways (gateway varchar(20), setting varchar(20), value text)', 'tblinvoiceitems (id int auto_increment primary key, invoiceid int, userid int, type varchar(20), relid int, description text)',
] as $ddl) {
    $pdo->exec("CREATE TABLE $ddl ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
$pdo->exec("SET sql_mode=''");
DB::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://billing.example.net/']);
DB::table('tbladdonmodules')->insert([['module' => 'monlam_studio_whmcs', 'setting' => 'version', 'value' => '0.3.5'], ['module' => 'monlam_studio_whmcs', 'setting' => 'access', 'value' => '1']]);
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
$server = proc_open([PHP_BINARY, '-d', 'post_max_size=32M', '-S', "127.0.0.1:$port", '-t', $web], [['file', '/dev/null', 'r'], ['file', "$web/server.log", 'a'], ['file', "$web/server.log", 'a']], $pipes, $web, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']));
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
$api = '/modules/addons/monlam_studio_whmcs/billing.php';
$raw = function (string $body, string $method = 'POST') use ($http, $api) { $r = $http($api, $body, ['Content-Type: application/json'], $method); return [$r[0], json_decode($r[1], true)]; };
$key = function (int $id): string { return decrypt(substr(DB::table('mod_monlam_sitekeys')->where('serviceid', $id)->value('sitekey'), 3)); };
$ask = function (string $domain, string $k, ?int $ts = null) use ($raw) { $ts = $ts ?? time(); return $raw(json_encode(['v' => 1, 'domain' => $domain, 'ts' => $ts, 'sig' => hash_hmac('sha256', "$domain\n$ts", $k)])); };
$err = function (string $code, int $status) { return [$status, ['ok' => false, 'error' => $code]]; };
$admin = function (string $query, ?array $post = null, string $cookie = 'admin=1') use ($http) { return $http('/admin/addonmodules.php?' . $query, $post === null ? null : http_build_query($post), ["Cookie: $cookie"]); };
$tab = 'module=monlam_studio_whmcs&feature=billing_due';
$reset = function () { DB::table('mod_monlam_billing_hits')->delete(); };

group('Upgrade');
t('before the upgrade has run, the endpoint answers "disabled"', function () use ($ask, $err) {
    eq($err('disabled', 503), $ask('example.org', 'x'));
});
require "$web/modules/addons/monlam_studio_whmcs/monlam_studio_whmcs.php";
t('upgrade creates the tables, keeps other feature states and leaves the new feature off; repeating it is harmless', function () use ($ask, $err) {
    MonlamStudioWhmcs\Core\Kv::install();
    MonlamStudioWhmcs\Core\Kv::set('state:quick_pay', 'enabled');
    monlam_studio_whmcs_upgrade(['version' => '0.3.5']);
    monlam_studio_whmcs_upgrade(['version' => '0.3.5']);
    eq(['enabled', 'disabled', 'disabled'], array_map(['MonlamStudioWhmcs\Core\Features', 'state'], ['quick_pay', 'pause_reminders', 'billing_due']));
    eq($err('disabled', 403), $ask('example.org', 'x'));
});

group('Admin');
t('name, tab, endpoint URL and list; keys are created and masked; enabling works', function () use ($admin, $tab, $key) {
    $r = $admin('module=monlam_studio_whmcs&feature=settings', ['token' => 'stub-token', 'mdbs_action' => 'set_state', 'feature' => 'billing_due', 'state' => 'enabled']);
    ok(strpos($r[1], 'is now enabled') !== false);
    $r = $admin($tab);
    ok(strpos($r[1], '<h1>Monlam Studio WHMCS</h1>') !== false && strpos($r[1], 'Monlam WHMCS Suite') === false, 'name');
    ok(strpos($r[1], 'https://billing.example.net/modules/addons/monlam_studio_whmcs/billing.php') !== false, 'endpoint');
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
        $r = $admin('module=monlam_studio_whmcs&feature=' . $f);
        ok($r[0] === 200 && strpos($r[1], 'unexpected error') === false && strpos($r[1], 'v' . MONLAM_STUDIO_VERSION) !== false, $f);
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
t('a monthly service stops showing once no invoice is unpaid; paid, cancelled and refunded never count, also on a shared invoice', function () use ($ask, $key, $inv) {
    $show = function () use ($ask, $key) { $r = $ask('suspended.org', $key(2))[1]; return [$r['show'], $r['unpaid_invoice'], $r['pay_url'] !== null]; };
    eq([false, false, false], $show());
    $inv(200, 11, 'Unpaid', date('Y-m-d'), 2);
    DB::table('tblinvoiceitems')->insert(['invoiceid' => 200, 'userid' => 11, 'type' => 'Hosting', 'relid' => 999]); // one invoice, two services
    eq([true, true, true], $show());
    foreach (['Paid', 'Cancelled', 'Refunded'] as $status) {
        DB::table('tblinvoices')->where('id', 200)->update(['status' => $status]);
        eq([false, false, false], $show(), $status);
    }
    DB::table('tblinvoiceitems')->where('invoiceid', 200)->delete();
    DB::table('tblinvoices')->where('id', 200)->delete();
});
t('an invoice made by hand counts when a line names the domain, for the same client only', function () use ($ask, $key) {
    $line = function (int $user, string $text, string $type = '') use ($ask, $key) {
        DB::table('tblinvoices')->insert(['id' => 300, 'userid' => $user, 'status' => 'Unpaid', 'duedate' => date('Y-m-d')]);
        DB::table('tblinvoiceitems')->insert(['invoiceid' => 300, 'userid' => $user, 'type' => $type, 'relid' => 0, 'description' => $text]);
        $unpaid = $ask('suspended.org', $key(2))[1]['unpaid_invoice'];
        DB::table('tblinvoiceitems')->where('invoiceid', 300)->delete();
        DB::table('tblinvoices')->where('id', 300)->delete();
        return $unpaid;
    };
    foreach (['Hosting suspended.org 2027', 'Renewal for WWW.Suspended.ORG.', 'https://suspended.org/ hosting', '(suspended.org)'] as $text) {
        eq(true, $line(11, $text), $text);
    }
    eq(true, $line(11, 'Hosting suspended.org', 'Item'), 'billable item');
    foreach (['Website hosting', 'shop.suspended.org', 'notsuspended.org', 'suspended.org.np', 'mail to info@suspended.org'] as $text) {
        eq(false, $line(11, $text), $text);
    }
    eq(false, $line(10, 'Hosting suspended.org'), 'another client');
    eq(false, $line(11, 'Hosting suspended.org', 'DomainRegister'), 'domain renewal');
});
t('per-service setting wins over the default; suspended and overdue works; no pay_url without an unpaid invoice', function () use ($admin, $tab, $ask, $key, $in) {
    eq([200, ['ok' => true, 'show' => false, 'mode' => '1_month', 'next_due_date' => $in(-3), 'days_until_due' => -3, 'billing_cycle' => 'Monthly',
        'unpaid_invoice' => false, 'pay_url' => null]], $ask('suspended.org', $key(2)));
    $admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_mode', 'service' => 2, 'mode' => 'off']);
    eq('off', $ask('suspended.org', $key(2))[1]['mode']);
    $r = $ask('notexample.org', $key(5))[1];
    eq(['2_months', true, 50], [$r['mode'], $r['show'], $r['days_until_due']]);
    $admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_mode', 'service' => 5, 'mode' => '']);
    $r = $ask('notexample.org', $key(5))[1];
    eq(['1_month', false, 50], [$r['mode'], $r['show'], $r['days_until_due']]);
});
t('pay_url is the Quick Pay link when there is one, else the invoice page', function () use ($ask, $key, $http) {
    DB::table('tblclients')->insert(['id' => 10, 'currency' => 1]);
    DB::table('tblcurrencies')->insert(['id' => 1, 'code' => 'INR']);
    $page = 'https://billing.example.net/viewinvoice.php?id=102';
    $url = function () use ($ask, $key) { return $ask('example.org', $key(1))[1]['pay_url']; };
    eq($page, $url(), 'Razorpay gateway not active');
    DB::table('tblpaymentgateways')->insert(['gateway' => 'razorpay', 'setting' => 'type', 'value' => 'CC']);
    $guest = $url();
    ok((bool) preg_match('#^https://billing\.example\.net(/modules/addons/monlam_studio_whmcs/pay\.php\?token=[A-Za-z0-9_-]{43})$#', $guest, $m), $guest);
    eq($guest, $url(), 'permanent');
    eq(['md_payment_url' => $guest], (function () {
        DB::schema()->create('tblemailtemplates', function ($t) { $t->string('name'); $t->string('type'); });
        DB::table('tblemailtemplates')->insert(['name' => 'Invoice Created', 'type' => 'invoice']);
        MonlamStudioWhmcs\Core\Features::reset();
        MonlamStudioWhmcs\Core\Features::load('quick_pay');
        return MonlamStudioWhmcs\QuickPay\HookHandlers::emailPreSend(['messagename' => 'Invoice Created', 'relid' => 102]);
    })(), 'same link as in emails');
    $r = $http($m[1], null);
    ok($r[0] === 200 && strpos($r[1], '1,180.00') !== false, 'the link opens without a login: ' . $r[0] . ' ' . substr(strip_tags($r[1]), 0, 200));
    DB::table('tblinvoices')->where('id', 102)->update(['paymentmethod' => 'banktransfer']);
    eq($page, $url(), 'other payment method');
    DB::table('tblinvoices')->where('id', 102)->update(['paymentmethod' => 'razorpay']);
    DB::table('mod_md_quickpay_tokens')->where('invoice_id', 102)->update(['status' => 'revoked']);
    eq($page, $url(), 'revoked');
    DB::table('mod_md_quickpay_tokens')->where('invoice_id', 102)->update(['status' => 'active']);
    DB::table('mod_md_bsuite_kv')->where('k', 'state:quick_pay')->update(['v' => 'disabled']);
    eq($page, $url(), 'Quick Pay off');
    DB::table('mod_md_bsuite_kv')->where('k', 'state:quick_pay')->update(['v' => 'enabled']);
    eq($guest, $url());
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
    eq('Monlam Studio WHMCS: Website due date - request refused: bad_signature for example.org from 127.0.0.1', $log[0]);
    foreach ($log as $line) {
        ok(!preg_match('/[a-f0-9]{32}/', $line));
    }
});
t('daily cron removes old counters', function () {
    DB::table('mod_monlam_billing_hits')->insert(['bucket' => 'old', 'window_start' => time() - 90000, 'cnt' => 1]);
    MonlamStudioWhmcs\Core\Features::reset();
    MonlamStudioWhmcs\Core\Hooks::dailyCron();
    ok(!DB::table('mod_monlam_billing_hits')->where('bucket', 'old')->exists() && DB::table('mod_monlam_billing_hits')->count() > 0);
});
group('Automatic pairing');
$pairApi = '/modules/addons/monlam_studio_whmcs/pair.php';
$pairBody = function (string $domain, ?int $ts = null) { return json_encode(['v' => 1, 'domain' => $domain, 'ts' => $ts ?? time(), 'challenge' => hash('sha256', 'n')]); };
$pairHttp = function (string $body) use ($http, $pairApi) { $r = $http($pairApi, $body, ['Content-Type: application/json']); return [$r[0], json_decode($r[1], true)]; };
$pair = function (string $domain, string $why = '', ?int $ts = null) use ($pairBody) {
    MonlamStudioWhmcs\Core\Features::reset();
    return MonlamStudioWhmcs\BillingDue\Pairing::respond('POST', $pairBody($domain, $ts), time(), function () use ($why) { return $why; });
};
$attempt = function (string $domain) { $r = DB::table('mod_monlam_pairing')->where('domain', $domain)->first(); return $r === null ? null : (array) $r; };
t('off by default; switching it on needs the token and the permission', function () use ($admin, $tab, $pairHttp, $pairBody, $err, $reset) {
    $reset();
    eq($err('disabled', 403), $pairHttp($pairBody('example.org')));
    $post = ['monlam_billing_action' => 'set_pairing', 'pairing' => '1'];
    ok(strpos($admin($tab, $post)[1], 'Security token invalid') !== false);
    ok(strpos($admin($tab, $post + ['token' => 'stub-token'], 'admin=1; deny=1')[1], 'You need the role permission') !== false);
    eq($err('disabled', 403), $pairHttp($pairBody('example.org')));
    ok(strpos($admin($tab, $post + ['token' => 'stub-token'])[1], 'Automatic pairing is now on') !== false);
});
t('over HTTP: clean JSON refusals, and a local name is not called', function () use ($pairHttp, $pairBody, $err, $reset, $svc, $in, $attempt) {
    $reset();
    eq($err('bad_request', 400), $pairHttp('{}'));
    eq($err('stale_request', 401), $pairHttp($pairBody('example.org', time() - 400)));
    eq($err('not_found', 404), $pairHttp($pairBody('nobody.org')));
    eq($err('ambiguous', 409), $pairHttp($pairBody('twice.org')));
    $svc(20, 20, 'localhost.localdomain', 'Active', $in(20), 'Monthly');
    eq($err('confirm_failed', 424), $pairHttp($pairBody('localhost.localdomain')));
    ok(strpos($attempt('localhost.localdomain')['detail'], 'does not resolve') !== false, $attempt('localhost.localdomain')['detail']);
});
t('success returns the existing key and never changes it', function () use ($pair, $key, $reset, $attempt) {
    $reset();
    $before = $key(1);
    eq([200, ['ok' => true, 'domain' => 'example.org', 'endpoint' => 'https://billing.example.net/modules/addons/monlam_studio_whmcs/billing.php', 'site_key' => $before]], $pair('example.org'));
    eq([200, $before], [$pair('example.org')[0], $key(1)]);
    ok($attempt('example.org')['connected_at'] !== null && $attempt('example.org')['error'] === null);
});
t('a service without a key gets one; a failed confirmation creates none', function () use ($pair, $reset, $svc, $in, $key, $err) {
    $reset();
    $svc(21, 21, 'fresh.org', 'Active', $in(20), 'Monthly');
    eq($err('confirm_failed', 424), $pair('fresh.org', 'wrong nonce'));
    ok(!DB::table('mod_monlam_sitekeys')->where('serviceid', 21)->exists());
    $r = $pair('fresh.org');
    eq([200, $key(21)], [$r[0], $r[1]['site_key']]);
});
t('a later failure keeps the connection; the admin page lists sites and reasons', function () use ($pair, $reset, $attempt, $admin, $tab, $key) {
    $reset();
    $pair('example.org', 'HTTP 404');
    ok($attempt('example.org')['connected_at'] !== null && $attempt('example.org')['error'] === 'confirm_failed');
    $html = $admin($tab)[1];
    foreach (['Later attempt failed', 'nobody.org', 'No Active or Suspended service has this domain', 'More than one service', 'fresh.org'] as $text) {
        ok(strpos($html, $text) !== false, $text);
    }
    ok(strpos($html, $key(21) . '</td>') === false);
});
t('about 40 sites pair from one address; one domain is limited', function () use ($pair, $reset, $svc, $in, $err) {
    $reset();
    for ($i = 100; $i < 145; $i++) {
        $svc($i, $i, "site$i.org", 'Active', $in(20), 'Monthly');
        eq(200, $pair("site$i.org")[0], "site $i");
    }
    for ($i = 0; $i < 5; $i++) {
        eq(200, $pair('site100.org')[0]);
    }
    eq($err('rate_limited', 429), $pair('site100.org'));
    eq(200, $pair('site101.org')[0]);
});
t('products that count: one answer for a domain with several services, and pairing works for it', function () use ($pair, $reset, $admin, $tab, $ask, $key, $in, $err, $inv) {
    $reset();
    DB::table('tblproducts')->insert([['id' => 2, 'name' => 'AMC'], ['id' => 3, 'name' => '.COM Domain Registration']]);
    $add = function ($id, $user, $product, $days, $cycle = 'Annually', $status = 'Active') use ($in) {
        DB::table('tblhosting')->insert(['id' => $id, 'userid' => $user, 'packageid' => $product, 'domain' => 'multi.org', 'domainstatus' => $status, 'nextduedate' => $in($days), 'billingcycle' => $cycle]);
    };
    $add(300, 30, 3, 2); // domain renewal, nearest of all but not ticked
    $add(301, 30, 1, 25);
    $add(302, 30, 2, 12);
    eq($err('ambiguous', 409), $pair('multi.org'));
    ok(strpos($admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_products', 'products' => ['1', '2']])[1], 'Products saved') !== false);
    $r = $pair('multi.org');
    eq(200, $r[0]);
    $site = $r[1]['site_key'];
    eq($key(301), $site);
    $get = function () use ($ask, &$site) { $r = $ask('multi.org', $site)[1]; return [$r['days_until_due'] ?? null, $r['unpaid_invoice'] ?? null]; };
    eq([12, false], $get(), 'nearest due date');
    $inv(300, 30, 'Unpaid', $in(25), 301);
    eq([25, true], $get(), 'unpaid first');
    DB::table('tblinvoices')->where('id', 300)->update(['status' => 'Paid']);
    DB::table('tblhosting')->where('id', 301)->update(['domainstatus' => 'Terminated']);
    eq([12, false], $get(), 'the key keeps working after its service ended');
    DB::table('mod_monlam_sitekeys')->where('serviceid', 302)->update(['mode' => 'off']);
    eq('off', $ask('multi.org', $site)[1]['mode'], 'all Off');
    $add(303, 31, 1, 5); // another client on the same domain
    eq([null, false], $get(), 'never another client');
    eq($err('ambiguous', 409), $pair('multi.org'));
    DB::table('tblhosting')->where('id', 302)->update(['domainstatus' => 'Terminated']);
    DB::table('tblhosting')->where('id', 300)->update(['domainstatus' => 'Terminated']);
    eq($err('bad_signature', 401), $ask('multi.org', $site), 'client has nothing left there');
    $admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_products']);
    MonlamStudioWhmcs\Core\Features::reset();
    eq([], MonlamStudioWhmcs\BillingDue\Products::ticked());
});
t('free first year, and a client with only an AMC', function () use ($pair, $reset, $admin, $tab, $ask, $in) {
    $reset();
    $add = function ($id, $product, $domain, $due, $cycle) { DB::table('tblhosting')->insert(['id' => $id, 'userid' => 40, 'packageid' => $product, 'domain' => $domain, 'domainstatus' => 'Active', 'nextduedate' => $due, 'billingcycle' => $cycle]); };
    $admin($tab, ['token' => 'stub-token', 'monlam_billing_action' => 'set_products', 'products' => ['1', '2']]);
    $add(400, 1, 'free-year.org', '0000-00-00', 'Free Account');
    $add(401, 2, 'free-year.org', $in(200), 'Annually');
    $add(402, 2, 'amc-only.org', $in(20), 'Annually');
    $add(403, 1, 'all-free.org', '0000-00-00', 'Free Account');
    $add(404, 2, 'all-free.org', '0000-00-00', 'Free Account');
    $get = function (string $domain, string $mode) use ($pair, $ask) {
        MonlamStudioWhmcs\BillingDue\Modes::setGlobalDefault($mode);
        $r = $ask($domain, $pair($domain)[1]['site_key'])[1];
        return [$r['show'], $r['next_due_date']];
    };
    MonlamStudioWhmcs\Core\Features::reset();
    eq([false, $in(200)], $get('free-year.org', '1_month'), 'the dated service answers, not the free one');
    eq([true, $in(200)], $get('free-year.org', 'always'));
    eq([true, $in(20)], $get('amc-only.org', '1_month'));
    eq([false, null], $get('all-free.org', '1_month'));
    eq([true, null], $get('all-free.org', 'always'));
    MonlamStudioWhmcs\BillingDue\Modes::setGlobalDefault('1_month');
});
t('platform: optional, a label only; unknown or wrongly typed values are ignored', function () use ($raw, $key, $pairHttp, $reset, $attempt, $admin, $tab, $pairBody) {
    $reset();
    $ask = function (array $extra) use ($raw, $key) { $ts = time(); return $raw(json_encode(['v' => 1, 'domain' => 'example.org', 'ts' => $ts, 'sig' => hash_hmac('sha256', "example.org\n$ts", $key(1))] + $extra)); };
    $plain = $ask([]);
    eq(200, $plain[0]);
    $pair = function (array $extra, string $why = '') use ($pairBody) {
        return MonlamStudioWhmcs\BillingDue\Pairing::respond('POST', json_encode(json_decode($pairBody('example.org'), true) + $extra), time(), function () use ($why) { return $why; });
    };
    $before = $pair([]);
    eq(null, $attempt('example.org')['platform']);
    foreach (['prestashop', 'joomla', 7, ['x'], null] as $value) {
        eq($plain, $ask(['platform' => $value]), 'billing ' . json_encode($value));
        eq($before, $pair(['platform' => $value]), 'pair ' . json_encode($value));
        eq($value === 'prestashop' ? 'prestashop' : null, $attempt('example.org')['platform']);
    }
    $reset();
    eq(200, $pair(['platform' => 'prestashop'])[0]);
    $pair(['platform' => 'wordpress'], 'HTTP 404');
    eq('prestashop', $attempt('example.org')['platform']);
    ok(strpos($admin($tab)[1], '<td>example.org</td><td>PrestaShop</td>') !== false, 'listed');
});
t('upgrade adds the platform column and keeps rows and keys', function () use ($key, $attempt) {
    $was = [$key(1), $attempt('example.org')['connected_at']];
    DB::schema()->table('mod_monlam_pairing', function ($t) { $t->dropColumn('platform'); });
    MonlamStudioWhmcs\BillingDue\Attempts::platform('example.org', 'wordpress', true); // before the upgrade: ignored, no error
    MonlamStudioWhmcs\BillingDue\Schema::install();
    eq($was, [$key(1), $attempt('example.org')['connected_at']]);
    eq(null, $attempt('example.org')['platform']);
});

t('the log holds no key or challenge', function () {
    foreach (DB::table('tblactivitylog')->pluck('description') as $line) {
        ok(!preg_match('/[a-f0-9]{32}/', $line), $line);
    }
});
group('Move from the old folder (monlam_whmcssuite)');
$old = "$web/modules/addons/monlam_whmcssuite";
$settings = function (string $module): array { return DB::table('tbladdonmodules')->where('module', $module)->orderBy('setting')->pluck('value', 'setting')->all(); };
$kept = function () use ($key): array {
    return [$key(1), DB::table('mod_md_quickpay_kv')->pluck('v', 'k')->all(), DB::table('mod_md_bsuite_kv')->where('k', 'like', 'state:%')->pluck('v', 'k')->all()];
};
t('activation is refused while the old folder still holds the old code', function () use ($old, $settings) {
    DB::table('tbladdonmodules')->delete();
    foreach (['version' => '0.3.5', 'access' => '1,3', 'expiry_days' => '14', 'allow_test_keys' => ''] as $name => $value) {
        DB::table('tbladdonmodules')->insert(['module' => 'monlam_whmcssuite', 'setting' => $name, 'value' => $value]);
    }
    $stub = file_get_contents("$old/hooks.php");
    file_put_contents("$old/hooks.php", '<?php // old code');
    $r = monlam_studio_whmcs_activate();
    file_put_contents("$old/hooks.php", $stub);
    eq('error', $r['status']);
    ok(strpos($r['description'], 'Do not deactivate the old entry yet') !== false);
    eq([], $settings('monlam_studio_whmcs'));
});
t('activation copies fields and access roles, keeps secrets, site keys and feature states, and never overwrites', function () use ($settings, $kept, $web) {
    $before = $kept();
    $whatsapp = "$web/modules/addons/lknhooknotification/src/Notifications";
    mkdir($whatsapp, 0777, true);
    $r = monlam_studio_whmcs_activate();
    eq('success', $r['status'], $r['description']);
    ok(strpos((string) @file_get_contents("$whatsapp/Custom/MonlamLateInvoiceNotifications.php"), '/monlam_studio_whmcs/features/') !== false, 'WhatsApp adapter points to the new folder');
    eq(['access' => '1,3', 'allow_test_keys' => '', 'expiry_days' => '14'], $settings('monlam_studio_whmcs'));
    DB::table('tbladdonmodules')->where('module', 'monlam_studio_whmcs')->where('setting', 'expiry_days')->update(['value' => '30']);
    monlam_studio_whmcs_activate();
    eq('30', $settings('monlam_studio_whmcs')['expiry_days']);
    eq($before, $kept());
});
t('old addresses answer like the new ones, before and after the old entry is deactivated', function () use ($http, $reset, $key) {
    DB::table('mod_monlam_sitekeys')->where('serviceid', 1)->update(['mode' => 'always']);
    $token = MonlamStudioWhmcs\QuickPay\TokenService::tokenFor(100, 10); // invoice 100 is paid
    $body = '{"event":"some.other_event"}';
    $signature = hash_hmac('sha256', $body, MonlamStudioWhmcs\QuickPay\Secrets::get('webhook_secret'));
    foreach (['old entry active', 'old entry deactivated'] as $phase) {
        $reset();
        foreach (['/modules/addons/monlam_studio_whmcs', '/modules/addons/monlam_whmcssuite'] as $dir) {
            $r = $http("$dir/pay.php?token=$token", null);
            ok($r[0] === 200 && strpos($r[1], 'already been paid') !== false, "$phase: $dir/pay.php answered {$r[0]}");
            eq(401, $http("$dir/webhook.php", $body, ['X-Razorpay-Signature: wrong'])[0], "$phase: $dir/webhook.php, bad signature");
            eq(200, $http("$dir/webhook.php", $body, ["X-Razorpay-Signature: $signature", 'Content-Type: application/json'])[0], "$phase: $dir/webhook.php, signed");
            $ts = time();
            $r = $http("$dir/billing.php", json_encode(['v' => 1, 'domain' => 'example.org', 'ts' => $ts, 'sig' => hash_hmac('sha256', "example.org\n$ts", $key(1))]));
            ok($r[0] === 200 && json_decode($r[1], true)['show'] === true, "$phase: $dir/billing.php answered {$r[0]}");
        }
        DB::table('tbladdonmodules')->where('module', 'monlam_whmcssuite')->delete();
    }
});
t('the old folder registers no hooks; its entry can be deactivated but not activated', function () use ($old) {
    $GLOBALS['stub_hooks'] = [];
    require "$old/hooks.php";
    require "$old/monlam_whmcssuite.php";
    eq([], $GLOBALS['stub_hooks']);
    eq(['error', 'success'], [monlam_whmcssuite_activate()['status'], monlam_whmcssuite_deactivate()['status']]);
});
$log = (string) file_get_contents("$web/server.log");
t('no PHP warnings on the server', function () use ($log) {
    ok(!preg_match('/PHP (Warning|Notice|Deprecated|Fatal)[^\n]*monlam_studio_whmcs[^\n]*/', $log, $m), $m[0] ?? '');
});
group('Support tickets');
$pdo->exec("INSERT INTO tblticketdepartments VALUES (1, 'Billing', 1), (2, 'Support', 2)");
$ticketBody = function (string $domain, string $k, array $change = []) {
    $r = $change + ['v' => 1, 'domain' => $domain, 'ts' => time(), 'request_id' => bin2hex(random_bytes(16)), 'name' => 'Visitor <b>', 'email' => 'v@example.com', 'website' => '', 'message' => "Help <script>\nplease"];
    $signed = $r;
    foreach ($signed['files'] ?? [] as $n => $file) {
        $signed['files'][$n]['data'] = base64_decode($file['data']);
    }
    $r['sig'] = MonlamStudioWhmcs\BillingDue\Tickets::sign($signed, $k);
    return json_encode($r);
};
$opened = [];
$send = function (string $body, ?array $answer = null) use (&$opened) {
    MonlamStudioWhmcs\Core\Features::reset();
    return MonlamStudioWhmcs\BillingDue\Tickets::respond('POST', $body, time(), function ($values) use (&$opened, $answer) {
        $opened[] = $values;
        return $answer ?? ['result' => 'success', 'tid' => 'ABC-' . count($opened)];
    });
};
$mkey = function () use ($key, $admin, $tab) { $admin($tab); return $key(1); };
t('off by default; settings need the token; the department defaults to Support', function () use ($admin, $tab, $send, $ticketBody, $err, $reset, $mkey) {
    $reset();
    $k = $mkey();
    eq($err('disabled', 403), $send($ticketBody('example.org', $k)));
    eq(2, MonlamStudioWhmcs\BillingDue\Tickets::department());
    $post = ['monlam_billing_action' => 'set_tickets', 'tickets' => '1', 'confirm' => '1', 'files' => '1', 'department' => '2'];
    ok(strpos($admin($tab, $post)[1], 'Security token invalid') !== false);
    ok(strpos($admin($tab, $post + ['token' => 'stub-token'])[1], 'Support ticket settings saved') !== false);
});
t('opens one ticket, unverified and without a client; a retry returns the same number', function () use ($send, $ticketBody, $err, $key, $reset, &$opened) {
    $reset();
    $body = $ticketBody('example.org', $key(1));
    eq([200, ['ok' => true, 'ticket' => 'ABC-1', 'duplicate' => false]], $send($body));
    eq([200, ['ok' => true, 'ticket' => 'ABC-1', 'duplicate' => true]], $send($body));
    eq(1, count($opened));
    $v = $opened[0];
    eq([2, 'Visitor ‹b›', 'v@example.com', false, false], [$v['deptid'], $v['name'], $v['email'], $v['markdown'], $v['noemail']]);
    ok(!isset($v['clientid']) && strpos($v['message'], '<') === false && strpos($v['message'], 'support form of example.org') !== false);
    eq($err('bad_signature', 401), $send($ticketBody('example.org', 'wrong')));
    eq($err('bad_signature', 401), $send(str_replace('please', 'changed', $ticketBody('example.org', $key(1)))));
    eq($err('not_found', 404), $send($ticketBody('nobody.org', $key(1))));
});
t('a failed OpenTicket can be retried; limits per email address', function () use ($send, $ticketBody, $err, $key, $reset) {
    $reset();
    $body = $ticketBody('example.org', $key(1));
    eq($err('ticket_failed', 503), $send($body, ['result' => 'error', 'message' => 'x']));
    eq(200, $send($body)[0]);
    eq(200, $send($ticketBody('example.org', $key(1)))[0]);
    eq($err('rate_limited', 429), $send($ticketBody('example.org', $key(1))));
    eq(200, $send($body)[0]);
    eq(200, $send($ticketBody('example.org', $key(1), ['email' => 'other@example.com']))[0]);
});
t('files: good ones are attached, bad ones are named, the ticket still opens, a retry repeats the answer', function () use ($send, $ticketBody, $err, $key, $reset, &$opened, $http) {
    $reset();
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    $files = [['name' => '../Error page (1).PNG', 'data' => $png], ['name' => 'run.php', 'data' => $png], ['name' => 'fake.jpg', 'data' => $png],
        ['name' => 'a.pdf', 'data' => base64_encode('%PDF-1.4 x')], ['name' => 'big.pdf', 'data' => base64_encode('%PDF-' . str_repeat('a', 5242880))]];
    $body = $ticketBody('example.org', $key(1), ['files' => $files, 'email' => 'f@example.com']);
    $want = ['attached' => 2, 'refused' => [['index' => 1, 'reason' => 'type'], ['index' => 2, 'reason' => 'content'], ['index' => 4, 'reason' => 'too_large']]];
    $r = $send($body);
    eq([200, $want], [$r[0], $r[1]['files']]);
    $sent = json_decode(base64_decode(end($opened)['attachments']), true);
    eq(['Error_page_1.png', 'a.pdf'], array_column($sent, 'name'));
    eq($png, $sent[0]['data']);
    $again = $send($body);
    eq([true, $want], [$again[1]['duplicate'], $again[1]['files']]);
    eq($err('bad_signature', 401), $send(str_replace('run.php', 'run.png', $body)));
    DB::table('tblconfiguration')->insert(['setting' => 'TicketAllowedFileTypes', 'value' => '.jpg,.gif,.pdf']);
    eq(['jpg', 'gif', 'pdf'], MonlamStudioWhmcs\BillingDue\Tickets::limits()['types']);
    $get = $http('/modules/addons/monlam_studio_whmcs/ticket.php', null);
    ok($get[0] === 200 && json_decode($get[1], true)['files']['types'] === ['jpg', 'gif', 'pdf'], $get[1]);
    DB::table('tblconfiguration')->where('setting', 'TicketAllowedFileTypes')->delete();
    ok(MonlamStudioWhmcs\BillingDue\Tickets::limits(8388608)['max_total_bytes'] < 6300000, 'a small post_max_size shrinks the limit');
});
t('when WHMCS refuses the files the ticket opens without them', function () use ($ticketBody, $key, $reset) {
    $reset();
    MonlamStudioWhmcs\Core\Features::reset();
    $body = $ticketBody('example.org', $key(1), ['email' => 'w@example.com', 'files' => [['name' => 'a.pdf', 'data' => base64_encode('%PDF-1.4')]]]);
    $r = MonlamStudioWhmcs\BillingDue\Tickets::respond('POST', $body, time(), function ($v) {
        return isset($v['attachments']) ? ['result' => 'error', 'message' => 'no'] : ['result' => 'success', 'tid' => 'NOFILE'];
    });
    eq([200, 'NOFILE', ['attached' => 0, 'refused' => [['index' => 0, 'reason' => 'whmcs']]]], [$r[0], $r[1]['ticket'], $r[1]['files']]);
});
t('over HTTP: clean JSON, and a request with a 5 MB file', function () use ($http) {
    $r = $http('/modules/addons/monlam_studio_whmcs/ticket.php', '{}', ['Content-Type: application/json']);
    eq([400, '{"ok":false,"error":"bad_request"}'], [$r[0], $r[1]]);
    $r = $http('/modules/addons/monlam_studio_whmcs/ticket.php', str_repeat('a', 15000000), ['Content-Type: application/json']);
    eq([413, '{"ok":false,"error":"too_large"}'], [$r[0], $r[1]]);
});
finish();
