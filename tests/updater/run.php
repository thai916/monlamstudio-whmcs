<?php
/**
 * Updater logic on a real file system with a mocked GitHub: checks, download, verification, backup, swap and undo. Needs no WHMCS and no database.
 *   php tests/updater/run.php
 */
define('WHMCS', true);
require dirname(__DIR__) . '/quick_pay/unit/harness.php';
$repo = dirname(__DIR__, 2);
require $repo . '/modules/addons/monlam_studio_whmcs/core/Updater.php';

use MonlamStudioWhmcs\Core\UpdateError;
use MonlamStudioWhmcs\Core\Updater;

$tmp = sys_get_temp_dir() . '/monlam_updater_' . getmypid();
register_shutdown_function(function () use ($tmp) { exec('chmod -R u+w ' . escapeshellarg($tmp) . ' 2>/dev/null; rm -rf ' . escapeshellarg($tmp)); });
$tree = function (string $version, array $extra = []): array {
    $m = 'modules/addons/monlam_studio_whmcs/';
    $o = 'modules/addons/monlam_whmcssuite/';
    $files = [$m . 'core/bootstrap.php' => "<?php\ndefine('MONLAM_STUDIO_VERSION', '$version');\n", $m . 'core/.htaccess' => 'deny', $o . 'pay.php' => "<?php // forwarder\n", $o . 'index.php' => "<?php\n"];
    foreach (['monlam_studio_whmcs', 'hooks', 'pay', 'webhook', 'billing'] as $f) {
        $files["$m$f.php"] = "<?php // $f $version\n";
    }
    return array_filter(array_merge($files, $extra), 'is_string');
};
$zipOf = function (array $files) use ($tmp): string {
    @mkdir($tmp, 0777, true);
    $z = new ZipArchive();
    $z->open("$tmp/make.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) {
        $z->addFromString($name, $content);
    }
    $z->close();
    return (string) file_get_contents("$tmp/make.zip");
};
/** A fresh WHMCS folder with version 0.6.0 installed; returns the addons folder. */
$site = function () use ($tmp, $tree): string {
    $dir = "$tmp/site" . bin2hex(random_bytes(4));
    foreach ($tree('0.6.0', ['modules/addons/monlam_studio_whmcs/only_in_old.php' => "<?php\n", 'modules/addons/monlam_whmcssuite/mine.txt' => 'keep']) as $name => $content) {
        @mkdir(dirname("$dir/$name"), 0777, true);
        file_put_contents("$dir/$name", $content);
    }
    return "$dir/modules/addons";
};
$snapshot = function (string $addons): array {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($addons, FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($addons) + 1);
        if (strpos($rel, Updater::BACKUPS) !== 0) {
            $out[$rel] = file_get_contents($f->getPathname());
        }
    }
    ksort($out);
    return $out;
};
$requests = [];
/** GitHub double. $o: tag, zip, release (overrides), statuses, download (what is really sent), cdn */
$github = function (array $o) use (&$requests): callable {
    $requests = [];
    return function (string $url, array $headers, ?string $saveTo) use ($o, &$requests): array {
        $requests[] = [$url, (bool) preg_grep('/^Authorization: Bearer tok/', $headers)];
        $path = parse_url($url, PHP_URL_PATH);
        if (isset($o['statuses'][$path])) {
            return [$o['statuses'][$path], '{}', ''];
        }
        if (substr($path, -16) === '/releases/latest') {
            $asset = ['id' => 7, 'name' => 'monlam_studio_whmcs0.6.1.zip', 'size' => strlen($o['zip']), 'digest' => 'sha256:' . hash('sha256', $o['zip'])];
            return [200, json_encode(array_merge(['tag_name' => $o['tag'] ?? 'v0.6.1', 'body' => 'notes', 'published_at' => '2027-01-01T00:00:00Z', 'assets' => [$asset]], $o['release'] ?? [])), ''];
        }
        if (substr($path, -18) === '/releases/assets/7') {
            return [302, '', $o['cdn'] ?? 'https://release-assets.githubusercontent.com/file?sig=1'];
        }
        if (parse_url($url, PHP_URL_HOST) === 'release-assets.githubusercontent.com') {
            file_put_contents($saveTo, $o['download'] ?? $o['zip']);
            return [200, '', ''];
        }
        return [200, '{}', ''];
    };
};
$fails = function (callable $fn, string $needle) {
    try {
        $fn();
    } catch (UpdateError $e) {
        ok(stripos($e->getMessage(), $needle) !== false, "message was: " . $e->getMessage());
        ok(strpos($e->getMessage(), 'tok') === false || strpos($e->getMessage(), 'token') !== false);
        return;
    }
    throw new Exception("expected an error with \"$needle\"");
};
$leftovers = function (string $addons): array { return glob("$addons/" . Updater::BACKUPS . '/.work-*') ?: []; };

group('Versions and GitHub answers');
t('tags', function () {
    $in = ['v0.6.0', '0.6', 'V1.2.3', ' v0.10 ', 'release-1', 'v1', '1.2.3.4', 'v0.6.0-beta', ''];
    eq(['0.6.0', '0.6.0', '1.2.3', '0.10.0', '', '', '', '', ''], array_map([Updater::class, 'normaliseVersion'], $in));
});
t('older and equal releases are not offered, whatever they have attached; 0.10 is newer than 0.9', function () use ($github) {
    foreach (['v0.5.0', 'v0.6'] as $tag) {
        eq(null, (new Updater('/x', '0.6.0', '', $github(['tag' => $tag, 'zip' => 'x', 'release' => ['assets' => []]])))->latest()['asset']);
    }
    ok((new Updater('/x', '0.9.0', '', $github(['tag' => 'v0.10.0', 'zip' => 'x'])))->latest()['asset'] !== null);
});
t('404 is explained: no release yet, private without token, token without access', function () use ($github, $fails) {
    $latest = '/repos/' . Updater::REPO . '/releases/latest';
    $fails(function () use ($github, $latest) { (new Updater('/x', '0.6.0', '', $github(['statuses' => [$latest => 404]])))->latest(); }, 'No release has been published');
    $hidden = ['statuses' => [$latest => 404, '/repos/' . Updater::REPO => 404]];
    $fails(function () use ($github, $hidden) { (new Updater('/x', '0.6.0', '', $github($hidden)))->latest(); }, 'If it is private');
    $fails(function () use ($github, $hidden) { (new Updater('/x', '0.6.0', 'tok', $github($hidden)))->latest(); }, 'must be allowed to read');
    $fails(function () use ($github, $latest) { (new Updater('/x', '0.6.0', 'tok', $github(['statuses' => [$latest => 401]])))->latest(); }, 'expired');
    $fails(function () use ($github, $latest) { (new Updater('/x', '0.6.0', 'tok', $github(['statuses' => [$latest => 403]])))->latest(); }, 'too many requests');
    $fails(function () use ($github, $latest) { (new Updater('/x', '0.6.0', 'tok', $github(['statuses' => [$latest => 500]])))->latest(); }, 'HTTP 500');
});
t('a release needs exactly one package with a checksum and a version tag', function () use ($github, $fails) {
    $asset = ['id' => 7, 'name' => 'monlam_studio_whmcs0.6.1.zip', 'size' => 5, 'digest' => 'sha256:' . str_repeat('a', 64)];
    foreach ([[['assets' => []], 'it has 0'], [['assets' => [$asset, $asset]], 'it has 2'], [['assets' => [['digest' => null] + $asset]], 'no checksum'],
        [['assets' => [['size' => Updater::MAX_DOWNLOAD + 1] + $asset]], 'unexpected size'], [['tag_name' => 'newest'], 'must look like']] as $case) {
        $fails(function () use ($github, $case) { (new Updater('/x', '0.6.0', '', $github(['zip' => 'x', 'release' => $case[0]])))->latest(); }, $case[1]);
    }
});

group('Installing');
t('replaces the addon folder, keeps the old folder and its extra files, writes a restorable backup; the token stays with api.github.com', function () use ($site, $tree, $zipOf, $github, $snapshot, $leftovers, &$requests, $tmp) {
    $addons = $site();
    $before = $snapshot($addons);
    $zip = $zipOf($tree('0.6.1', ['modules/addons/monlam_whmcssuite/pay.php' => "<?php // forwarder 2\n", 'modules/addons/monlam_studio_whmcs/assets/new.js' => 'js']));
    $done = (new Updater($addons, '0.6.0', 'tok', $github(['zip' => $zip])))->install('0.6.1');
    eq('0.6.1', $done['version']);
    $after = $snapshot($addons);
    ok(strpos($after['monlam_studio_whmcs/core/bootstrap.php'], '0.6.1') !== false && isset($after['monlam_studio_whmcs/assets/new.js']) && !isset($after['monlam_studio_whmcs/only_in_old.php']));
    eq(["<?php // forwarder 2\n", 'keep'], [$after['monlam_whmcssuite/pay.php'], $after['monlam_whmcssuite/mine.txt']]);
    eq([], $leftovers($addons));
    eq([true, true, false], array_column($requests, 1), 'token sent');
    $z = new ZipArchive();
    ok($z->open("$addons/" . Updater::BACKUPS . '/' . $done['backup']) === true);
    exec('rm -rf ' . escapeshellarg("$tmp/restore"));
    $z->extractTo("$tmp/restore");
    eq($before, $snapshot("$tmp/restore/modules/addons"));
    ok(is_file("$addons/" . Updater::BACKUPS . '/.htaccess') && is_file("$addons/" . Updater::BACKUPS . '/index.php'));
});
t('an old folder missing from the package stays as it is', function () use ($site, $tree, $zipOf, $github, $snapshot) {
    $addons = $site();
    $files = array_filter($tree('0.6.1'), function ($n) { return strpos($n, 'monlam_whmcssuite/') === false; }, ARRAY_FILTER_USE_KEY);
    (new Updater($addons, '0.6.0', '', $github(['zip' => $zipOf($files)])))->install('0.6.1');
    eq("<?php // forwarder\n", $snapshot($addons)['monlam_whmcssuite/pay.php']);
});
t('only the three newest backups are kept', function () use ($site, $tree, $zipOf, $github) {
    $addons = $site();
    mkdir("$addons/" . Updater::BACKUPS);
    foreach ([1, 2, 3, 4] as $i) {
        touch("$addons/" . Updater::BACKUPS . "/monlam_studio_whmcs0.5.$i-x.zip", time() - 1000 + $i);
    }
    $done = (new Updater($addons, '0.6.0', '', $github(['zip' => $zipOf($tree('0.6.1'))])))->install('0.6.1');
    $left = array_map('basename', glob("$addons/" . Updater::BACKUPS . '/*.zip'));
    sort($left);
    eq(['monlam_studio_whmcs0.5.3-x.zip', 'monlam_studio_whmcs0.5.4-x.zip', $done['backup']], $left);
});

group('Refusals leave every file as it was');
$refuse = function (string $name, array $gh, string $needle, string $expected = '0.6.1', ?callable $prepare = null) use ($site, $github, $snapshot, $fails, $leftovers) {
    t($name, function () use ($gh, $needle, $expected, $prepare, $site, $github, $snapshot, $fails, $leftovers) {
        $addons = $site();
        $undo = $prepare ? $prepare($addons) : null;
        $before = $snapshot($addons);
        $fails(function () use ($addons, $github, $gh, $expected) { (new Updater($addons, '0.6.0', 'tok', $github($gh)))->install($expected); }, $needle);
        if ($undo) {
            $undo();
        }
        eq($before, $snapshot($addons));
        eq([], $leftovers($addons));
    });
};
$good = $zipOf($tree('0.6.1'));
$refuse('changed download', ['zip' => $good, 'download' => strrev($good)], 'does not match the checksum');
$refuse('truncated download', ['zip' => $good, 'download' => substr($good, 0, 50)], 'does not match the checksum');
$refuse('download address outside GitHub', ['zip' => $good, 'cdn' => 'https://githubusercontent.com.example.net/x'], 'unexpected address');
$refuse('plain http download address', ['zip' => $good, 'cdn' => 'http://release-assets.githubusercontent.com/x'], 'unexpected address');
$refuse('not a ZIP', ['zip' => 'hello'], 'not a usable ZIP');
$refuse('path traversal', ['zip' => $zipOf($tree('0.6.1', ['modules/addons/monlam_studio_whmcs/../../../configuration.php' => 'x']))], 'unexpected path');
$refuse('files of another addon', ['zip' => $zipOf($tree('0.6.1', ['modules/addons/other/x.php' => 'x']))], 'unexpected path');
$refuse('tag and package version differ', ['zip' => $zipOf($tree('0.6.2'))], 'contains version 0.6.2');
$refuse('missing webhook.php', ['zip' => $zipOf($tree('0.6.1', ['modules/addons/monlam_studio_whmcs/webhook.php' => null]))], 'has no monlam_studio_whmcs/webhook.php');
$refuse('PHP this server cannot parse', ['zip' => $zipOf($tree('0.6.1', ['modules/addons/monlam_studio_whmcs/core/x.php' => "<?php\nfunction ( {"]))], 'does not run on this server');
$refuse('another version than the one confirmed', ['zip' => $good], 'confirm again', '0.6.5');
$refuse('nothing newer', ['zip' => $good, 'tag' => 'v0.6.0'], 'already the latest', '0.6.0');
$refuse('a second update at the same time', ['zip' => $good], 'Another update is running', '0.6.1', function ($addons) {
    mkdir("$addons/" . Updater::BACKUPS);
    $lock = fopen("$addons/" . Updater::BACKUPS . '/.lock', 'c');
    flock($lock, LOCK_EX);
    return function () use ($lock) { fclose($lock); };
});
$refuse('a Git checkout', ['zip' => $good], 'Update it with Git', '0.6.1', function ($addons) { mkdir("$addons/monlam_studio_whmcs/.git"); });
$refuse('a failure after the swap is undone, including files already changed in the old folder',
    ['zip' => $zipOf($tree('0.6.1', ['modules/addons/monlam_whmcssuite/index.php' => "<?php // new\n", 'modules/addons/monlam_whmcssuite/mine.txt/x.php' => "<?php\n"]))], 'previous version is back in place');
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    echo "  (read-only folder test skipped: root ignores permissions)\n";
} else {
    $refuse('a read-only addons folder', ['zip' => $good], 'may not write', '0.6.1', function ($addons) { chmod($addons, 0555); return function () use ($addons) { chmod($addons, 0755); }; });
}
finish();
