<?php
/**
 * MD Billing Suite (pre-release id md_billing_suite) - RETIRED (MDBS_RETIRED). Replaced by Monlam Studio WHMCS, which owns this feature's data.
 * This stub exists so a leftover or re-uploaded copy of the standalone addon cannot process
 * payments, reminders or hosting protection a second time. See Monlam Studio WHMCS docs/MIGRATION.md.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
// MDBS_RETIRED
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function md_billing_suite_config()
{
    return array(
        'name' => 'MD Billing Suite (pre-release identifier - retired; use Monlam Studio WHMCS)',
        'description' => 'Retired. Its data and features are now managed by Monlam Studio WHMCS. This entry only exists so it can be deactivated.',
        'version' => '0.1-retired',
        'author' => 'Yak Brains',
        'language' => 'english',
        'fields' => array(),
    );
}

function md_billing_suite_activate()
{
    return array('status' => 'error', 'description' => 'MD Billing Suite (pre-release id md_billing_suite) has been retired and cannot be activated again. Use Monlam Studio WHMCS (it owns the same data).');
}

function md_billing_suite_deactivate()
{
    return array('status' => 'success', 'description' => 'Retired addon deactivated. Data is preserved and managed by Monlam Studio WHMCS.');
}

function md_billing_suite_output($vars)
{
    echo '<div class="alert alert-warning">MD Billing Suite (pre-release id md_billing_suite) has been retired. Use <a href="addonmodules.php?module=monlam_studio_whmcs">Monlam Studio WHMCS</a>.</div>';
}