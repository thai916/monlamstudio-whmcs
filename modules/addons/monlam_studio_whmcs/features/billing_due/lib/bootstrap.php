<?php
/**
 * Monlam Studio WHMCS (Billing due date for websites) - loads the feature's classes
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

foreach (['Contract', 'Store', 'Endpoint', 'Pairing', 'Tickets', 'AdminUi', 'HookHandlers'] as $mdbsBillingDueFile) {
    require_once __DIR__ . '/' . $mdbsBillingDueFile . '.php';
}
unset($mdbsBillingDueFile);
