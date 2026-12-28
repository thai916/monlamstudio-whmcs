<?php
/**
 * Monlam Studio WHMCS (Billing due date for WordPress sites) - public JSON endpoint for automatic pairing with the Monlam Studio WordPress plugin.
 * POST only; see docs/WORDPRESS-DUE-DATE.md, "Automatic pairing".
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

// Anything PHP/WHMCS prints while booting must not reach the caller (it would break the JSON).
$mdbsBufferLevel = ob_get_level();
ob_start();
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/core/bootstrap.php';
@ini_set('display_errors', '0');
while (ob_get_level() > $mdbsBufferLevel) {
    ob_end_clean();
}
unset($mdbsBufferLevel);

try {
    if (!MonlamStudioWhmcs\Core\Features::load('billing_due')) {
        throw new RuntimeException('feature could not be loaded');
    }
    MonlamStudioWhmcs\BillingDue\Pairing::handle();
} catch (Throwable $e) {
    if (function_exists('logActivity')) {
        logActivity('Monlam Studio WHMCS: WordPress due date - pairing error: ' . get_class($e));
    }
    http_response_code(503);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo '{"ok":false,"error":"disabled"}';
}
