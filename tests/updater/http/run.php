<?php
/**
 * The Updates tab over real HTTP and MySQL: token, check, a complete update with a package built from this tree, upgrade, old addresses.
 * WHMCS and GitHub are stand-ins. NOT a WHMCS runtime test. Setup as for tests/billing_due/http/run.php (use one of them at a time: same database).
 *   MDBS_STUB_VENDOR=/tmp/stub/vendor php tests/updater/http/run.php        (--keep: stop before the update and leave the site running for 10 minutes)
 */
require dirname(__DIR__, 2) . '/quick_pay/unit/harness.php';
$root = dirname(__DIR__, 3);
$stub = $root . '/tests/billing_due/http';
$web = sys_get_temp_dir() . '/monlam_updater_web';
$hub = sys_get_temp_dir() . '/monlam_updater_github';
$addons = "$web/modules/addons";
exec('rm -rf ' . escapeshellarg($web) . ' ' . escapeshellarg($hub) . ' && mkdir -p ' . escapeshellarg("$web/admin") . ' ' . escapeshellarg($addons) . ' ' . escapeshellarg($hub)
    . ' && cp -r ' . escapeshellarg("$root/modules/addons/monlam_studio_whmcs") . ' ' . escapeshellarg("$root/modules/addons/monlam_whmcssuite") . ' ' . escapeshellarg($addons));
exec('find ' . escapeshellarg($addons) . ' -type f -exec touch -d yesterday {} +'); // PHP's code cache compares file times in whole seconds
file_put_contents("$web/init.php", file_get_contents("$stub/init.php") . "require " . var_export(__DIR__ . '/github.php', true) . ";\n");
copy("$stub/admin.php", "$web/admin/addonmodules.php");

ob_start();
require "$web/init.php";
ob_end_clean();
use WHMCS\Database\Capsule as DB;

DB::schema()->dropAllTables();
$pdo = DB::connection()->getPdo();
foreach (['tblconfiguration (setting varchar(64), value text)', 'tbladdonmodules (id int auto_increment primary key, module varchar(64), setting varchar(64), value text)',
    'tblactivitylog (id int auto_increment primary key, date datetime, description text)', 'tbladmins (id int, roleid int)', 'tblinvoices (id int primary key, userid int, status varchar(20), duedate date)'] as $ddl) {
    $pdo->exec("CREATE TABLE $ddl ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
DB::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://billing.example.net/']);
DB::table('tbladdonmodules')->insert(['module' => 'monlam_studio_whmcs', 'setting' => 'access', 'value' => '1,2']);
DB::table('tbladmins')->insert([['id' => 1, 'roleid' => 1], ['id' => 2, 'roleid' => 2]]);
require "$addons/monlam_studio_whmcs/monlam_studio_whmcs.php";
monlam_studio_whmcs_upgrade(['version' => '0.5.0']);
$now = MONLAM_STUDIO_VERSION;
$next = preg_replace_callback('/\d+$/', function ($m) { return $m[0] + 1; }, $now);

// the "next release": this tree with a higher version number, laid out like tools/build.php does
$zip = new ZipArchive();
$zip->open("$hub/package.zip", ZipArchive::CREATE);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/modules/addons", FilesystemIterator::SKIP_DOTS)) as $f) {
    $zip->addFromString('modules/addons/' . substr($f->getPathname(), strlen("$root/modules/addons/")), str_replace("'MONLAM_STUDIO_VERSION', '$now'", "'MONLAM_STUDIO_VERSION', '$next'", file_get_contents($f->getPathname())));
}
$zip->close();
$asset = ['id' => 7, 'name' => "monlam_studio_whmcs$next.zip", 'size' => filesize("$hub/package.zip"), 'digest' => 'sha256:' . hash_file('sha256', "$hub/package.zip")];
file_put_contents("$hub/release.json", json_encode(['tag_name' => "v$next", 'published_at' => '2027-01-05T09:00:00Z', 'assets' => [$asset],
    'body' => "### Fixed\n- An example note <script>alert(1)</script>\n- Another change"]));

$port = 8793;
$hubPort = 8794;
$servers = [];
foreach ([[$port, $web, []], [$hubPort, $hub, [__DIR__ . '/github_server.php']]] as [$p, $dir, $args]) {
    $servers[] = proc_open(array_merge([PHP_BINARY, '-S', "127.0.0.1:$p", '-t', $dir], $args), [['file', '/dev/null', 'r'], ['file', "$dir.log", 'w'], ['file', "$dir.log", 'a']], $pipes, $dir,
        array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2', 'MDBS_GITHUB_PORT' => (string) $hubPort]));
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $p); $i++) {
        usleep(100000);
    }
}
register_shutdown_function(function () use ($servers) { array_map('proc_terminate', $servers); });
$page = function (array $post = [], string $cookie = 'admin=1', string $feature = 'updates') use ($port): string {
    $c = curl_init("http://127.0.0.1:$port/admin/addonmodules.php?module=monlam_studio_whmcs&feature=$feature");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ["Cookie: $cookie"]] + ($post ? [CURLOPT_POSTFIELDS => http_build_query($post + ['token' => 'stub-token'])] : []));
    return (string) curl_exec($c);
};
$has = function (string $needle, string $html) { ok(strpos($html, $needle) !== false, "missing: $needle in " . trim(preg_replace('/\s+/', ' ', strip_tags($html)))); };
$kv = function (string $k) { return DB::table('mod_md_bsuite_kv')->where('k', $k)->value('v'); };
$secret = 'github_pat_goodgoodgoodgood';

group('Token and check');
t('a private repository without a token is explained', function () use ($page, $has) {
    $has('If it is private, save an access token', $page(['monlam_update_action' => 'check']));
});
t('only a full administrator with a valid form token can act', function () use ($page, $has, $kv, $secret) {
    $save = ['monlam_update_action' => 'save_token', 'github_token' => $secret];
    $has('Security token invalid', $page(['token' => 'x'] + $save));
    foreach (['admin=2', 'admin=1; deny=1'] as $cookie) {
        $html = $page($save, $cookie);
        $has('Only administrators with the Full Administrator role can do this', $html);
        ok(strpos($html, 'github_token') === false && strpos($html, 'Check now') === false, 'controls hidden');
    }
    $has('does not have access', $page($save, 'admin=3'));
    eq(null, $kv('update:token'));
});
t('a bad token is reported; a good one is stored encrypted and never shown or logged', function () use ($page, $has, $kv, $secret, $next) {
    $has('does not look like a GitHub token', $page(['monlam_update_action' => 'save_token', 'github_token' => 'abc']));
    $has('may have expired', $page(['monlam_update_action' => 'save_token', 'github_token' => 'github_pat_badbadbadbadbad']));
    $html = $page(['monlam_update_action' => 'save_token', 'github_token' => $secret]);
    $has('Token saved.', $html);
    $has("Version $next is available", $html);
    $has('saved, encrypted', $html);
    ok(strpos($html, $secret) === false && strpos((string) $kv('update:token'), $secret) === false, 'token exposed');
    ok(strpos(implode(DB::table('tblactivitylog')->pluck('description')->all()), $secret) === false, 'token in log');
});
t('release notes are escaped; the badge shows on other tabs; the daily cron checks too', function () use ($page, $has, $next, $kv) {
    $html = $page();
    ok(strpos($html, '<script>alert(1)') === false);
    $has('&lt;script&gt;alert(1)', $html);
    $has("Updates <span class=\"label label-warning\">$next</span>", $page([], 'admin=1', 'overview'));
    DB::table('mod_md_bsuite_kv')->where('k', 'update:check')->delete();
    putenv('MDBS_GITHUB_PORT=8794');
    MonlamStudioWhmcs\Core\Features::reset();
    MonlamStudioWhmcs\Core\Hooks::dailyCron();
    $has("\"version\":\"$next\"", (string) $kv('update:check'));
});
if (in_array('--keep', $argv, true)) {
    echo "http://127.0.0.1:$port/admin/addonmodules.php?module=monlam_studio_whmcs&feature=updates  (cookie admin=1)\n";
    sleep(600);
    exit;
}

group('Update');
$states = DB::table('mod_md_bsuite_kv')->where('k', 'like', 'state:%')->pluck('v', 'k')->all();
$secrets = DB::table('mod_md_quickpay_kv')->pluck('v', 'k')->all();
t('others cannot start it and a wrong version is refused', function () use ($page, $has, $addons, $now, $next) {
    $has('Full Administrator', $page(['monlam_update_action' => 'install', 'version' => $next], 'admin=2'));
    $has('confirm again', $page(['monlam_update_action' => 'install', 'version' => '9.9.9']));
    $has("'$now'", file_get_contents("$addons/monlam_studio_whmcs/core/bootstrap.php"));
});
t('one click installs it; the next page runs the new version; data is kept and it is logged', function () use ($page, $has, $next, $now, $kv, $states, $secrets) {
    $html = $page(['monlam_update_action' => 'install', 'version' => $next]);
    $has("Version $next is installed", $html);
    $has('location.replace(', $html);
    sleep(3); // as long as the page itself waits
    $html = $page();
    $has("Monlam Studio WHMCS v$next", $html);
    $has('up to date', $html);
    $has("$now to $next", $html);
    $has('saved, encrypted', $html);
    eq($states, DB::table('mod_md_bsuite_kv')->where('k', 'like', 'state:%')->pluck('v', 'k')->all());
    eq($secrets, DB::table('mod_md_quickpay_kv')->pluck('v', 'k')->all());
    ok(DB::table('tblactivitylog')->where('description', 'like', "%updated from $now to $next by admin #1; backup %")->exists());
});
t('every other tab still opens and the addresses in the old folder still answer', function () use ($page, $has, $port, $next) {
    foreach (['overview', 'settings', 'logs', 'pause_reminders', 'quick_pay'] as $feature) {
        $html = $page([], 'admin=1', $feature);
        ok(strpos($html, 'unexpected error') === false && strpos($html, "v$next") !== false, $feature);
    }
    foreach (['monlam_whmcssuite', 'monlam_studio_whmcs'] as $folder) {
        $c = curl_init("http://127.0.0.1:$port/modules/addons/$folder/billing.php");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_POSTFIELDS => '{}']);
        $has('"ok":false', (string) curl_exec($c));
    }
});
t('extracting the backup brings the previous version back', function () use ($page, $has, $addons, $web, $now) {
    $z = new ZipArchive();
    $z->open(glob("$addons/monlam_studio_whmcs_backups/*.zip")[0]);
    $z->extractTo($web);
    sleep(3);
    $has("Monlam Studio WHMCS v$now", $page());
});
t('no PHP warnings on the server', function () use ($web) {
    $log = (string) file_get_contents("$web.log");
    ok(!preg_match('/PHP (Warning|Notice|Fatal|Deprecated).*/', $log, $m), $m[0] ?? '');
});
finish();
