<?php
/**
 * Monlam Studio WHMCS - loads the shared core (no Composer, no autoloader magic).
 * Feature code is loaded lazily and in isolation by Features::load().
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (!defined('MONLAM_STUDIO_VERSION')) {
    define('MONLAM_STUDIO_VERSION', '0.10.0');
}
if (!defined('MONLAM_STUDIO_DIR')) {
    define('MONLAM_STUDIO_DIR', dirname(__DIR__));
}

foreach (['Kv', 'Legacy', 'Obligations', 'Features', 'Access', 'Lifecycle', 'Hooks', 'AdminRouter'] as $mdbsCoreFile) {
    require_once __DIR__ . '/' . $mdbsCoreFile . '.php';
}
unset($mdbsCoreFile);