<?php
/** STAND-IN admin pages (test only): ?module=... renders the addon page, ?service_page=ID the fields on the service page. */
ob_start();
require __DIR__ . '/../init.php';
ob_end_clean();
$_SESSION['adminid'] = (int) ($_COOKIE['admin'] ?? 0);
$addon = __DIR__ . '/../modules/addons/monlam_studio_whmcs';
require $addon . '/monlam_studio_whmcs.php';
require $addon . '/hooks.php';
$css = is_file(__DIR__ . '/bootstrap.css') ? '<link rel="stylesheet" href="bootstrap.css">' : '';
echo '<!DOCTYPE html><html><head><meta charset="utf-8">' . $css . '</head><body style="padding:20px">';
if (isset($_GET['service_page'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        foreach ($GLOBALS['stub_hooks']['AdminClientServicesTabFieldsSave'] as $fn) {
            $fn($_REQUEST);
        }
    }
    echo '<form method="post"><table class="table">';
    foreach ($GLOBALS['stub_hooks']['AdminClientServicesTabFields'] as $fn) {
        foreach ($fn(['id' => (int) $_GET['service_page']]) as $label => $html) {
            echo '<tr><td style="width:200px">' . $label . '</td><td>' . $html . '</td></tr>';
        }
    }
    echo '</table><button class="btn btn-primary">Save Changes</button></form>';
} else {
    echo '<h1>' . monlam_studio_whmcs_config()['name'] . '</h1>';
    monlam_studio_whmcs_output(['modulelink' => 'addonmodules.php?module=monlam_studio_whmcs']);
}
echo '</body></html>';
