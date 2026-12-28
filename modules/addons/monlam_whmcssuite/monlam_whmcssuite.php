<?php
/**
 * Former folder of Monlam Studio WHMCS (monlam_whmcssuite, up to 0.4.0). MDBS_RETIRED.
 * Only here so WHMCS can deactivate the old entry; the addon itself is in modules/addons/monlam_studio_whmcs.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function monlam_whmcssuite_config()
{
    return array(
        'name' => 'Monlam Studio WHMCS (old folder - deactivate this one)',
        'description' => 'The addon moved to the entry "Monlam Studio WHMCS". Activate that one first, then deactivate this one. Keep the folder: it forwards payment links that were already sent.',
        'version' => '0.5.0-moved',
        'author' => 'Yak Brains',
        'language' => 'english',
        'fields' => array(),
    );
}

function monlam_whmcssuite_activate()
{
    return array('status' => 'error', 'description' => 'This is the old folder. Activate "Monlam Studio WHMCS" instead; it uses the same data.');
}

function monlam_whmcssuite_deactivate()
{
    return array('status' => 'success', 'description' => 'Old entry deactivated. All data is kept and used by Monlam Studio WHMCS.');
}

function monlam_whmcssuite_output($vars)
{
    echo '<div class="alert alert-warning">This addon moved. Use <a href="addonmodules.php?module=monlam_studio_whmcs">Monlam Studio WHMCS</a> and deactivate this old entry.</div>';
}
