<?php
/**
 * Monlam Studio WHMCS (Billing due date for websites) - WHMCS hook handlers
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\BillingDue;

use MonlamStudioWhmcs\Core\Access;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class HookHandlers
{
    /** Extra rows on the admin service page (AdminClientServicesTabFields). */
    public static function serviceFields(array $vars): array
    {
        $serviceId = isset($vars['id']) ? (int) $vars['id'] : 0;
        return $serviceId > 0 && Access::addonAccess() ? AdminUi::serviceFields($serviceId) : [];
    }

    /** Runs when the service page is saved (AdminClientServicesTabFieldsSave); WHMCS has checked the token by then. */
    public static function serviceSave(array $vars): void
    {
        $serviceId = isset($vars['monlam_billing_service']) ? (int) $vars['monlam_billing_service'] : 0;
        $mode = $vars['monlam_billing_mode'] ?? null;
        if ($serviceId <= 0 || !is_string($mode) || !Access::addonAccess() || !Access::can(AdminUi::PERMISSION)) {
            return;
        }
        AdminUi::changeMode($serviceId, $mode);
    }

    public static function dailyCron(): void
    {
        RateLimiter::purge();
        Attempts::purge();
        TicketLog::purge();
    }
}
