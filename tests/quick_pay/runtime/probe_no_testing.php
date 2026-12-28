<?php
/** Proves the test seam is closed in a normal (production-like) process: MDBS_TESTING is NOT defined here. */
chdir(getenv('MDQP_WHMCS_ROOT') ?: 'D:/Laragon/www/whmcs8');
require_once 'init.php';
require_once 'modules/addons/monlam_studio_whmcs/core/bootstrap.php';
MonlamStudioWhmcs\Core\Features::load('quick_pay');
try {
    MonlamStudioWhmcs\QuickPay\Services::override('transport', new class implements MonlamStudioWhmcs\QuickPay\Transport {
        public function send(string $m, string $u, ?array $j, MonlamStudioWhmcs\QuickPay\Credentials $c): MonlamStudioWhmcs\QuickPay\TransportResult { return new MonlamStudioWhmcs\QuickPay\TransportResult(200, []); }
    });
    echo "OVERRIDE ACCEPTED\n";
} catch (\LogicException $e) {
    echo "BLOCKED\n";
}
echo 'gateway class: ', get_class(MonlamStudioWhmcs\QuickPay\Services::gatewayConfig()), "\n";
echo 'transport class: ', get_class(MonlamStudioWhmcs\QuickPay\Services::transport()), "\n";
