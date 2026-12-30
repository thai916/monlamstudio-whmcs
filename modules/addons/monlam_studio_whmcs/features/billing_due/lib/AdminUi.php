<?php
/**
 * Monlam Studio WHMCS (Billing due date for websites) - admin page and service-page fields
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MonlamStudioWhmcs\BillingDue;

use MonlamStudioWhmcs\Core\Access;
use MonlamStudioWhmcs\Core\Kv;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class AdminUi
{
    const PERMISSION = 'Configure Addon Modules';
    const PER_PAGE = 50;

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function alert(string $level, string $text): string
    {
        return '<div class="alert alert-' . self::e($level) . '">' . self::e($text) . '</div>';
    }

    private static function hidden(array $fields): string
    {
        $h = '';
        foreach ($fields as $name => $value) {
            $h .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }
        return $h;
    }

    private static function csrf(): string
    {
        return function_exists('generate_token') ? (string) generate_token('plain') : '';
    }

    /** @param string|null $selected null = the "use global default" choice; pass $withDefault to offer it */
    private static function modeSelect(string $name, ?string $selected, bool $withDefault, bool $enabled = true): string
    {
        $options = $withDefault ? ['' => 'Global default (' . Contract::MODES[Modes::globalDefault()] . ')'] : [];
        $h = '<select name="' . self::e($name) . '" class="form-control input-sm select-inline" style="width:auto;display:inline-block"' . ($enabled ? '' : ' disabled') . '>';
        foreach ($options + Contract::MODES as $value => $label) {
            $h .= '<option value="' . self::e($value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . self::e($label) . '</option>';
        }
        return $h . '</select>';
    }

    private static function copyButton(string $value): string
    {
        return '<button type="button" class="btn btn-default btn-sm" data-monlam-copy="' . self::e($value) . '" onclick="monlamCopy(this)">Copy</button>';
    }

    private static function copyScript(): string
    {
        return <<<'JS'
<script>function monlamCopy(b){var v=b.getAttribute("data-monlam-copy"),t=b.textContent;
function done(ok){b.textContent=ok?"Copied":"Copy failed";setTimeout(function(){b.textContent=t;},1500);}
function old(){var a=document.createElement("textarea"),ok=false;a.value=v;a.style.position="fixed";a.style.opacity="0";document.body.appendChild(a);a.select();
try{ok=document.execCommand("copy");}catch(e){}document.body.removeChild(a);done(ok);}
if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(v).then(function(){done(true);},old);}else{old();}}</script>
JS;
    }

    // ---- changes (used by the admin page and the service page) --------------------------------------------------

    /** @param string $mode '' = follow the global default */
    public static function changeMode(int $serviceId, string $mode): bool
    {
        if (($mode !== '' && !Contract::isMode($mode)) || !Capsule::table('tblhosting')->where('id', $serviceId)->exists()) {
            return false;
        }
        $new = $mode === '' ? null : $mode;
        if (SiteKeys::ensure($serviceId)->mode !== $new) {
            SiteKeys::setMode($serviceId, $new);
            Log::activity('display mode of service #' . $serviceId . ' set to ' . ($new === null ? 'global default' : $new) . ' by admin #' . Access::adminId());
        }
        return true;
    }

    /** @return array [level, message] */
    private static function perform(array $in): array
    {
        try {
            $tokenOk = function_exists('check_token') && check_token('WHMCS.admin.default');
        } catch (\Throwable $e) {
            $tokenOk = false;
        }
        if (!$tokenOk) {
            return ['danger', 'Security token invalid or expired. Reload the page and try again.'];
        }
        if (!Access::can(self::PERMISSION)) {
            return ['danger', 'You need the role permission "' . self::PERMISSION . '" to change this.'];
        }
        $mode = is_string($in['mode'] ?? null) ? $in['mode'] : '-';
        $serviceId = (int) ($in['service'] ?? 0);
        switch ((string) $in['monlam_billing_action']) {
            case 'set_tickets':
                $department = (int) ($in['department'] ?? 0);
                if (!Capsule::table('tblticketdepartments')->where('id', $department)->exists()) {
                    return ['danger', 'Choose a support department.'];
                }
                $on = !empty($in['tickets']);
                Kv::set(Tickets::KV, $on ? '1' : '0');
                Kv::set(Tickets::KV_DEPARTMENT, (string) $department);
                Kv::set(Tickets::KV_CONFIRM, !empty($in['confirm']) ? '1' : '0');
                Kv::set(Tickets::KV_FILES, !empty($in['files']) ? '1' : '0');
                Log::activity('support tickets from websites ' . ($on ? 'on' : 'off') . ', department #' . $department . ', by admin #' . Access::adminId());
                return ['success', 'Support ticket settings saved.'];
            case 'set_pairing':
                $on = ($in['pairing'] ?? '') === '1';
                Pairing::setEnabled($on);
                Log::activity('automatic pairing switched ' . ($on ? 'on' : 'off') . ' by admin #' . Access::adminId());
                return ['success', 'Automatic pairing is now ' . ($on ? 'on.' : 'off.')];
            case 'set_products':
                Products::set(is_array($in['products'] ?? null) ? $in['products'] : []);
                Log::activity('products that count set to [' . implode(', ', Products::ticked()) . '] by admin #' . Access::adminId());
                return ['success', 'Products saved.'];
            case 'set_default':
                if (!Contract::isMode($mode)) {
                    return ['danger', 'Unknown display setting.'];
                }
                Modes::setGlobalDefault($mode);
                Log::activity('global default set to ' . $mode . ' by admin #' . Access::adminId());
                return ['success', 'Global default saved.'];
            case 'set_mode':
                return self::changeMode($serviceId, $mode) ? ['success', 'Display setting of service #' . $serviceId . ' saved.'] : ['danger', 'Unknown service or display setting.'];
            case 'regenerate':
                if (!Capsule::table('tblhosting')->where('id', $serviceId)->exists()) {
                    return ['danger', 'Unknown service.'];
                }
                SiteKeys::regenerate($serviceId);
                Log::activity('site key of service #' . $serviceId . ' regenerated by admin #' . Access::adminId());
                return ['success', 'New site key created for service #' . $serviceId . '. The old key no longer works: copy the new one into the website plugin (WordPress or PrestaShop).'];
        }
        return ['danger', 'Unknown action.'];
    }

    // ---- addon page ---------------------------------------------------------------------------------------------

    public static function render(string $base): string
    {
        $out = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['monlam_billing_action'])) {
            list($level, $message) = self::perform($_POST);
            $out .= self::alert($level, $message);
        }
        $endpoint = Urls::endpoint();
        $out .= '<p>Shows a client\'s next billing due date in the admin area of their website, through the Monlam Studio website plugin (WordPress or PrestaShop).</p>'
            . '<table class="table"><tbody><tr><td style="width:220px"><strong>Endpoint URL</strong><br><span class="text-muted small">Copy into the website plugin (WordPress or PrestaShop)</span></td><td><code>'
            . self::e($endpoint) . '</code> ' . self::copyButton($endpoint)
            . (stripos($endpoint, 'https://') === 0 ? '' : ' <span class="label label-warning">The WHMCS System URL is not HTTPS</span>') . '</td></tr>'
            . '<tr><td><strong>Global default</strong><br><span class="text-muted small">Used by services without their own setting</span></td><td><form method="post" class="form-inline">'
            . self::hidden(['token' => self::csrf(), 'monlam_billing_action' => 'set_default']) . self::modeSelect('mode', Modes::globalDefault(), false)
            . ' <button type="submit" class="btn btn-primary btn-sm">Save</button></form></td></tr></tbody></table>';
        return $out . self::pairing() . self::tickets() . self::serviceList($base) . self::products() . self::copyScript();
    }

    private static function products(): string
    {
        $ticked = Products::ticked();
        $used = [];
        foreach (Capsule::table('tblhosting')->whereIn('domainstatus', Services::STATUSES)->get(['packageid']) as $row) {
            $used[(int) $row->packageid] = ($used[(int) $row->packageid] ?? 0) + 1;
        }
        $h = '<details style="margin-top:20px"' . ($ticked === [] ? ' open' : '') . '><summary style="display:list-item;cursor:pointer;font-size:18px;margin-bottom:10px">Products that count (' . count($ticked) . ' ticked)</summary><p>Tick your hosting and AMC products. A domain with several services then gets one message, from the ticked ones: '
            . 'an unpaid invoice first, otherwise the nearest due date. Everything else, such as domain renewals or one-off work, is ignored.'
            . ($ticked === [] ? ' <strong>Nothing is ticked yet</strong>, so a domain with several services cannot pair automatically.' : '') . '</p>'
            . '<form method="post" style="margin-bottom:15px">' . self::hidden(['token' => self::csrf(), 'monlam_billing_action' => 'set_products']);
        $products = [[], []]; // ticked first, each by name
        foreach (Capsule::table('tblproducts')->orderBy('name')->orderBy('id')->get(['id', 'name']) as $product) {
            $products[in_array((int) $product->id, $ticked, true) ? 0 : 1][] = $product;
        }
        foreach (array_merge($products[0], $products[1]) as $product) {
            $id = (int) $product->id;
            $h .= '<label style="display:block;font-weight:normal"><input type="checkbox" name="products[]" value="' . $id . '"' . (in_array($id, $ticked, true) ? ' checked' : '') . '> '
                . self::e($product->name) . ' <span class="text-muted small">(' . (int) ($used[$id] ?? 0) . ' Active or Suspended)</span></label>';
        }
        return $h . '<button type="submit" class="btn btn-primary btn-sm">Save products</button></form></details>';
    }

    private static function pairing(): string
    {
        $on = Pairing::enabled();
        $h = '<h4>Automatic pairing</h4><p>Lets the website plugin (WordPress or PrestaShop) fetch its own site key, so nothing has to be copied. WHMCS calls the domain back first, '
            . 'and only answers for a domain with an Active or Suspended service (several are fine once the products that count are ticked at the bottom of this page, if they belong to one client).</p>'
            . '<form method="post" class="form-inline" style="margin-bottom:10px">' . self::hidden(['token' => self::csrf(), 'monlam_billing_action' => 'set_pairing', 'pairing' => $on ? '0' : '1'])
            . '<span class="label label-' . ($on ? 'success">On' : 'default">Off') . '</span> <button type="submit" class="btn btn-' . ($on ? 'default' : 'primary') . ' btn-sm">'
            . ($on ? 'Switch off' : 'Switch on') . '</button></form>';
        $rows = Attempts::recent(200);
        if ($rows === []) {
            return $h . '<p class="text-muted">No site has asked to pair yet.</p>';
        }
        list($connected, $failed) = Attempts::counts();
        $h .= '<p class="text-muted small">Connected: ' . (int) $connected . '. Not connected: ' . (int) $failed . '.</p>'
            . '<table class="table table-condensed"><thead><tr><th>Domain</th><th>Platform</th><th>Service</th><th>Result</th><th>Site last seen</th></tr></thead><tbody>';
        foreach ($rows as $pair) {
            $id = (int) $pair->serviceid;
            $key = $id > 0 ? SiteKeys::row($id) : null;
            $result = $pair->connected_at ? '<span class="label label-success">Connected</span> ' . self::e($pair->connected_at) : '';
            if ($pair->error !== null) {
                $result .= ($result === '' ? '' : '<br>') . '<span class="label label-danger">' . ($pair->connected_at ? 'Later attempt failed' : 'Failed') . '</span> '
                    . self::e(self::reason((string) $pair->error)) . ' <span class="text-muted small">' . self::e($pair->error_at) . ($pair->detail ? '<br>' . self::e($pair->detail) : '') . '</span>';
            }
            $h .= '<tr><td>' . self::e($pair->domain) . '</td><td>' . self::e(Contract::PLATFORMS[(string) ($pair->platform ?? '')] ?? '') . '</td><td>'
                . ($id > 0 ? '<a href="' . self::e(Access::adminUrl('addonmodules.php?module=' . Access::MODULE . '&feature=billing_due&service=' . $id)) . '">#' . $id . '</a>' : '')
                . '</td><td>' . $result . '</td><td>' . ($key === null ? '' : self::lastSeen($key)) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private static function tickets(): string
    {
        $h = '<h4>Support tickets from websites</h4><p>The support form of the website plugin (WordPress or PrestaShop) opens a ticket here, so the websites never need your support email address. '
            . 'The visitor\'s name and email are not verified, so the ticket is not put on a client account.</p>';
        $departments = Tickets::departments();
        if ($departments === []) {
            return $h . '<p class="text-muted">Create a support department in WHMCS first.</p>';
        }
        $box = function (string $name, bool $checked, string $label) {
            return '<label style="display:block;font-weight:normal"><input type="checkbox" name="' . $name . '" value="1"' . ($checked ? ' checked' : '') . '> ' . self::e($label) . '</label>';
        };
        $h .= '<form method="post" style="margin-bottom:15px">' . self::hidden(['token' => self::csrf(), 'monlam_billing_action' => 'set_tickets'])
            . $box('tickets', Tickets::enabled(), 'Accept support forms from websites')
            . $box('confirm', Tickets::confirmationEmail(), 'Email the sender the usual "ticket opened" message')
            . $box('files', Tickets::filesEnabled(), 'Accept screenshots and PDFs (up to 3, within the types WHMCS allows)')
            . '<p>Department <select name="department" class="form-control input-sm" style="width:auto;display:inline-block">';
        $current = Tickets::department();
        foreach ($departments as $d) {
            $h .= '<option value="' . (int) $d->id . '"' . ((int) $d->id === $current ? ' selected' : '') . '>' . self::e(html_entity_decode((string) $d->name, ENT_QUOTES, 'UTF-8')) . '</option>';
        }
        return $h . '</select> <button type="submit" class="btn btn-primary btn-sm">Save</button></p></form>';
    }

    private static function reason(string $error): string
    {
        $reasons = [
            'not_found' => 'No Active or Suspended service has this domain. Correct the domain on the service, or paste the key by hand.',
            'ambiguous' => 'More than one service has this domain. Tick the products that count (bottom of this page), or paste the key by hand.',
            'confirm_failed' => 'WHMCS could not confirm the site (firewall, security plugin, maintenance mode or an old plugin).',
            'stale_request' => 'The site\'s clock is wrong.',
            'disabled' => 'WHMCS could not hand out the key.',
        ];
        return $reasons[$error] ?? $error;
    }

    private static function serviceList(string $base): string
    {
        $search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        $only = (int) ($_GET['service'] ?? 0);
        $query = Capsule::table('tblhosting')->leftJoin('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid');
        if ($only > 0) {
            $query->where('tblhosting.id', $only);
        } else {
            $query->whereIn('tblhosting.domainstatus', Services::STATUSES)->where('tblhosting.domain', '<>', '');
            if ($search !== '') {
                $query->where('tblhosting.domain', 'like', '%' . addcslashes($search, '%_\\') . '%');
            }
        }
        $total = $query->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
        $rows = $query->orderBy('tblhosting.domain')->orderBy('tblhosting.id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)
            ->get(['tblhosting.id', 'tblhosting.userid', 'tblhosting.domain', 'tblhosting.domainstatus', 'tblproducts.name']);

        $link = $base . '&feature=billing_due';
        $h = '<h4>Hosting services</h4>';
        if ($only > 0) {
            $h .= '<p>Showing one service. <a href="' . self::e($link) . '">Show all</a></p>';
        } else {
            $h .= '<form method="get" class="form-inline" style="margin-bottom:10px">' . self::hidden(['module' => Access::MODULE, 'feature' => 'billing_due'])
                . '<input type="text" name="q" class="form-control input-sm" placeholder="Search domain" value="' . self::e($search) . '"> '
                . '<button type="submit" class="btn btn-default btn-sm">Search</button> <span class="text-muted small">Active and Suspended services that have a domain: ' . (int) $total . '</span></form>';
        }
        $h .= '<table class="table table-striped"><thead><tr><th>Domain</th><th>Show due date</th><th>Site key</th><th>Last seen</th></tr></thead><tbody>';
        foreach ($rows as $service) {
            $id = (int) $service->id;
            $row = SiteKeys::ensure($id);
            $h .= '<tr><td><a href="' . self::e(Access::adminUrl('clientsservices.php?userid=' . (int) $service->userid . '&id=' . $id)) . '">'
                . self::e($service->domain !== '' ? $service->domain : '(no domain)') . '</a><br><span class="text-muted small">#' . $id . ' ' . self::e($service->name) . ', ' . self::e($service->domainstatus) . '</span></td>'
                . '<td><form method="post" class="form-inline">' . self::hidden(['token' => self::csrf(), 'monlam_billing_action' => 'set_mode', 'service' => $id])
                . self::modeSelect('mode', $row->mode, true) . ' <button type="submit" class="btn btn-default btn-sm">Save</button></form></td>'
                . '<td style="white-space:nowrap">' . self::keyCell($row) . ' <form method="post" style="display:inline" onsubmit="return confirm(\'' . self::regenerateWarning() . '\')">'
                . self::hidden(['token' => self::csrf(), 'monlam_billing_action' => 'regenerate', 'service' => $id]) . '<button type="submit" class="btn btn-warning btn-sm">Regenerate</button></form></td>'
                . '<td>' . self::lastSeen($row) . '</td></tr>';
        }
        if ($total === 0) {
            $h .= '<tr><td colspan="4" class="text-muted">No services found.</td></tr>';
        }
        $h .= '</tbody></table>';
        if ($pages > 1) {
            $h .= '<p>';
            foreach (['Previous' => $page - 1, 'Next' => $page + 1] as $label => $target) {
                if ($target >= 1 && $target <= $pages) {
                    $h .= '<a class="btn btn-default btn-sm" href="' . self::e($link . '&q=' . rawurlencode($search) . '&page=' . $target) . '">' . $label . '</a> ';
                }
            }
            $h .= 'Page ' . $page . ' of ' . $pages . '</p>';
        }
        return $h;
    }

    private static function regenerateWarning(): string
    {
        return 'Create a new key? The website stops receiving its due date until the new key is entered there.';
    }

    private static function keyCell(\stdClass $row): string
    {
        $key = SiteKeys::plain($row);
        if ($key === '') {
            return '<span class="label label-danger">unreadable, regenerate it</span>';
        }
        return '<code>' . str_repeat('&bull;', 8) . self::e(substr($key, -4)) . '</code> ' . self::copyButton($key);
    }

    private static function lastSeen(\stdClass $row): string
    {
        return $row->last_seen_at ? self::e($row->last_seen_at) : '<span class="text-muted">never</span>';
    }

    // ---- service page -------------------------------------------------------------------------------------------

    /** @return array label => HTML, placed by WHMCS inside its own service form (so no nested <form> here) */
    public static function serviceFields(int $serviceId): array
    {
        $row = SiteKeys::ensure($serviceId);
        $key = SiteKeys::plain($row);
        $canChange = Access::can(self::PERMISSION);
        $action = Access::adminUrl('addonmodules.php?module=' . Access::MODULE . '&feature=billing_due&service=' . $serviceId);
        $regenerate = '';
        if ($canChange) {
            $regenerate = ' <button type="button" class="btn btn-warning btn-sm" data-action="' . self::e($action) . '" data-token="' . self::e(self::csrf()) . '" data-service="' . $serviceId
                . '" onclick="monlamRegenerate(this)">Regenerate</button>';
        }
        $script = self::copyScript() . '<script>function monlamRegenerate(b){if(!confirm("' . self::regenerateWarning() . '")){return;}'
            . 'var f=document.createElement("form"),d={token:b.getAttribute("data-token"),monlam_billing_action:"regenerate",service:b.getAttribute("data-service")};'
            . 'f.method="post";f.action=b.getAttribute("data-action");for(var k in d){var i=document.createElement("input");i.type="hidden";i.name=k;i.value=d[k];f.appendChild(i);}'
            . 'document.body.appendChild(f);f.submit();}</script>';
        return [
            'Website due date' => ($canChange ? self::hidden(['monlam_billing_service' => $serviceId]) : '') . self::modeSelect('monlam_billing_mode', $row->mode, true, $canChange)
                . ' <span class="text-muted small">Last seen: ' . self::lastSeen($row) . '</span>',
            'Website site key' => ($key === '' ? '<span class="label label-danger">unreadable, regenerate it</span>'
                : '<input type="text" readonly class="form-control input-sm input-inline" style="width:60%;display:inline-block;font-family:monospace" value="' . self::e($key) . '" onclick="this.select()"> ' . self::copyButton($key))
                . $regenerate . $script,
        ];
    }
}
