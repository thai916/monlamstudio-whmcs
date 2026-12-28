<?php
/** STAND-IN for WHMCS's init.php (test only): real MySQL through Illuminate, minimal WHMCS functions. Copied into a throw-away web root by run.php. */
define('WHMCS', true);
date_default_timezone_set('Asia/Kolkata');
require getenv('MDBS_STUB_VENDOR') . '/autoload.php';
class_alias('Illuminate\Database\Capsule\Manager', 'WHMCS\Database\Capsule');
$stub = new Illuminate\Database\Capsule\Manager();
$stub->addConnection(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => getenv('MDBS_STUB_PORT') ?: '3306', 'database' => 'mdbs_stub', 'username' => 'mdbs_stub',
    'password' => 'mdbs_stub', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => false]);
$stub->setAsGlobal();
eval('namespace WHMCS\Config; class Setting { public static function getValue($k) { return (string) \WHMCS\Database\Capsule::table("tblconfiguration")->where("setting", $k)->value("value"); } }');
eval('namespace WHMCS\User; class Admin { public static function find($id) { return new self(); } public function hasPermission($p) { return getenv("MDBS_STUB_DENY") !== $p && empty($_COOKIE["deny"]); } }');
function encrypt($v) { return base64_encode(strrev($v)); }
function decrypt($v) { return strrev(base64_decode($v)); }
function logActivity($m) { WHMCS\Database\Capsule::table('tblactivitylog')->insert(['date' => date('Y-m-d H:i:s'), 'description' => $m]); }
function generate_token($t = 'form') { return 'stub-token'; }
function check_token($n = '') { if (($_POST['token'] ?? '') !== 'stub-token') { throw new RuntimeException('bad token'); } return true; }
$GLOBALS['stub_hooks'] = [];
function add_hook($name, $priority, $fn) { $GLOBALS['stub_hooks'][$name][] = $fn; }
function getGatewayVariables($m) { return ['keyId' => 'rzp_' . 'live_' . 'stub', 'keySecret' => 'stub']; }
function localAPI($command, $values) {
    $i = $command === 'GetInvoice' ? WHMCS\Database\Capsule::table('tblinvoices')->where('id', $values['invoiceid'])->first() : null;
    return $i ? ['result' => 'success', 'userid' => $i->userid, 'status' => $i->status, 'balance' => $i->status === 'Paid' ? '0.00' : '1180.00', 'paymentmethod' => $i->paymentmethod, 'duedate' => $i->duedate] : ['result' => 'error'];
}
echo "noise printed while booting\n";
