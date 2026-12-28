<?php
/**
 * Monlam Studio WHMCS - detection of the standalone predecessor addons (single-owner guarantee)
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
/**
 * The standalone addons (md_quickpay, pause_reminders) and the former identifiers of this suite (md_billing_suite, mdbillingsuite_whmcs, monlam_whmcssuite)
 * share table names with this suite. Only one
 * code base may process a feature at a time. A legacy addon counts as *active* when WHMCS has
 * settings rows for it AND its files have not been replaced by the retirement stubs (which carry
 * the marker MDBS_RETIRED). While a legacy addon is active the suite refuses to run that feature.
 */
final class Legacy
{
    /** Predecessor addon identifiers per feature (then the suite's own former identifiers: pre-release md_billing_suite and v0.1.0 mdbillingsuite_whmcs, monlam_whmcssuite up to 0.4.0). */
    const MAP = array('quick_pay' => array('md_quickpay', 'md_billing_suite', 'mdbillingsuite_whmcs', 'monlam_whmcssuite'), 'pause_reminders' => array('pause_reminders', 'md_billing_suite', 'mdbillingsuite_whmcs', 'monlam_whmcssuite'), 'billing_due' => array('monlam_whmcssuite'));
    const MARKER = 'MDBS_RETIRED';
    private static $cache = array();

    public static function flush(): void
    {
        self::$cache = array();
    }

    private static function addonsDir(): string
    {
        if (defined('MDBS_TESTING') && defined('MDBS_LEGACY_DIR')) {
            return rtrim((string) constant('MDBS_LEGACY_DIR'), '/\\');
        }
        return dirname(MONLAM_STUDIO_DIR);
    }

    /** @return string[] */
    public static function modules(string $feature): array
    {
        return isset(self::MAP[$feature]) ? self::MAP[$feature] : array();
    }

    public static function module(string $feature): string
    {
        return implode(' / ', self::modules($feature));
    }

    /** @return string|null human readable reason, or null when there is no conflict */
    public static function conflict(string $feature): ?string
    {
        if (array_key_exists($feature, self::$cache)) {
            return self::$cache[$feature];
        }
        $reason = null;
        foreach (self::modules($feature) as $module) {
            try {
                $registered = \WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', $module)->exists();
            } catch (\Throwable $e) {
                $registered = true; // cannot tell: fail closed
            }
            if (!$registered) {
                continue;
            }
            $dir = self::addonsDir() . '/' . $module;
            foreach (array('hooks.php', $module . '.php') as $file) {
                $path = $dir . '/' . $file;
                if (!is_file($path)) {
                    continue;
                }
                $code = (string) @file_get_contents($path);
                if (strpos($code, self::MARKER) === false) {
                    if ($module === 'monlam_whmcssuite') { // former folder of this addon: its settings are copied on activation, so it must not be deactivated first
                        $reason = 'The old folder modules/addons/monlam_whmcssuite still holds its old files. Extract the whole package again, overwriting them, then retry. Do not deactivate the old entry yet: its settings would be lost.';
                        break 2;
                    }
                    $reason = 'The previous addon "' . $module . '" is still active. Deactivate it (Setup > Addon Modules) and retire its files (see docs/MIGRATION.md) before this feature can run.';
                    break 2;
                }
            }
        }        return self::$cache[$feature] = $reason;
    }
}