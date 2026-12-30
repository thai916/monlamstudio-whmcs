# Billing due date for websites

The Monlam Studio website plugins, **Monlam Studio WP** (WordPress) and **Monlam Studio Presta** (PrestaShop 8 and 9), ask WHMCS for the next due date of the hosting service they run on, and show it in the site's admin area. Both platforms use the same **contract v1**, pairing v1, keys and settings, described here. Change it on both sides or not at all.

Both requests (`billing.php` and `pair.php`) may carry an optional `"platform": "wordpress"` or `"platform": "prestashop"`. A missing value means "not stated" (existing WordPress plugins send none), and any other value is ignored. It is not signed, so it is only a label in the list of paired domains: it never decides the service, key, date or access. It is saved with the pairing attempt, not from `billing.php`, and a failed attempt does not relabel a connected domain.

## Set up
1. *Addons ▸ Monlam Studio WHMCS ▸ Settings*: set **Billing due date for websites** to `enabled`.
2. Open the **Website Due Dates** tab. Copy the endpoint URL and the site key of the service into the website plugin (WordPress or PrestaShop).
3. Choose when the date is shown: set the global default, or a value for one service. Everything is **Off** to begin with. The same setting and key are on the service's own page in WHMCS admin.

**Regenerate** replaces a key at once; the site stops getting an answer until the new key is entered there. Changes need the role permission *Configure Addon Modules*. Keys are encrypted in the database and never appear in the client area.

## Automatic pairing (pairing v1)
Switch it on under **Website Due Dates ▸ Automatic pairing** (it is off by default, and the feature itself must be `enabled`). The plugin then fetches its own key; nothing is copied. The same tab lists each domain that asked, whether it connected, and why not. Where pairing fails, paste the key by hand as above.

1. The plugin makes a random nonce (64 hex characters) and sends `POST …/modules/addons/monlam_studio_whmcs/pair.php` with `{"v":1,"domain":"example.org","ts":1767000000,"challenge":"<sha256 hex of the nonce text>"}`.
2. While that request waits, WHMCS sends `{"v":1,"challenge":"…"}` to `https://<domain>/?rest_route=/monlam-studio/v1/pair-confirm`, and if that fails to `https://www.<domain>/` the same way. The site answers `{"ok":true,"nonce":"…"}`, or HTTP 404 with `{"ok":false}`. The `?rest_route=/monlam-studio/v1/pair-confirm` address is a fixed part of the contract for **every** platform, not only WordPress.
3. WHMCS replies `{"ok":true,"domain":"…","endpoint":"…/billing.php","site_key":"…"}`. A service that has a key keeps it.

| Error | HTTP | When |
|---|---|---|
| `bad_request` | 400 | not POST, or a field missing or malformed |
| `stale_request` | 401 | `ts` is more than 300 seconds off |
| `disabled` | 403 | automatic pairing or the feature is switched off (503 if WHMCS itself fails) |
| `not_found` | 404 | no Active or Suspended service has this domain |
| `ambiguous` | 409 | more than one such service has it and "Products that count" does not settle it |
| `confirm_failed` | 424 | the site did not prove it sent the request |
| `rate_limited` | 429 | in a clock hour, more than 6 attempts for one domain from one address, 20 for one domain, or 200 from one address |

WHMCS calls only public IP addresses, over HTTPS with certificate verification, to the address it checked, follows no redirect and reads at most 4 KB (5 s to connect, 12 s in total per name). A site that resolves to a private address, for example one on the WHMCS server's own internal network, cannot pair and needs its key pasted. A site installed in a subdirectory cannot pair either, because only the domain is sent.

## Domains with several services
Under **Products that count**, tick the hosting and AMC products. Then, for a domain:

* Only Active or Suspended services of ticked products are considered, of the client whose key signed the request. Services set to Off are left out.
* One answer is given: a service that currently shows a message first, then one with an unpaid invoice (earliest invoice first), then the nearest due date.
* The site key only identifies the client and domain. The site keeps its key while the answering service changes, also after the service the key came from has ended, as long as the client still has an Active or Suspended service on the domain.
* If none of the client's services on the domain is of a ticked product, the key's own service answers as before.
* Automatic pairing works for such a domain, unless its ticked services belong to different clients.

With nothing ticked, the key alone decides which service answers. Product addons are not counted: an AMC sold as an addon needs no tick, but its own date and invoices are not shown. A service is found only if its Domain field holds the site's domain.

## Request
`POST https://<whmcs>/modules/addons/monlam_studio_whmcs/billing.php` with a JSON body:

```json
{"v":1,"domain":"example.org","ts":1767000000,"sig":"<hex>"}
```

* `domain`: lowercase host without scheme, port, path or leading `www.`; anything else is `bad_request`.
* `ts`: Unix time as a JSON number, at most 300 seconds away from the WHMCS server's clock.
* `sig`: lowercase hex HMAC-SHA256 of `<domain>\n<ts>` (one line feed), keyed with the 64-character site key **as text** (do not decode the hex).

## Success (HTTP 200)
```json
{"ok":true,"show":true,"mode":"1_month","next_due_date":"2027-01-15","days_until_due":18,"billing_cycle":"Annually","unpaid_invoice":true,"pay_url":"https://…"}
```

* `show`: always true for `always`; for `1_month` when `days_until_due` ≤ 31; for `2_months` when ≤ 62; otherwise false. **Monthly** services are the exception in these two modes: the next date is inside the window again as soon as one is paid, so `show` is true only while the service also has an unpaid invoice. It therefore appears once WHMCS has generated the invoice.
* `days_until_due` is negative when the date has passed. It counts calendar days in the WHMCS time zone.
* `next_due_date` and `days_until_due` are null for free and one-time services. With `always`, `show` is still true then.
* `unpaid_invoice`: true when at least one unpaid invoice bills this service: a line linked to the service, or (same client only) a hand-typed line or billable item that names its domain. Paid, cancelled and refunded invoices never count. It affects `show` only for monthly services, as above.
* `pay_url`: where to pay the oldest of those invoices. This is its Quick Pay guest link, the same one as `{$md_payment_url}` in emails, which opens **without logging in**. When Quick Pay is off or has no link for that invoice (for example another payment method or currency, or a revoked link), it is the normal invoice page in the client area, where the client logs in. Null when `unpaid_invoice` is false, or if the WHMCS System URL is not HTTPS.
* With mode `off`, `show` and `unpaid_invoice` are false and the remaining values are null.

## Errors
`{"ok":false,"error":"…"}`

| Error | HTTP | When |
|---|---|---|
| `bad_request` | 400 | not POST, bad JSON, `v` is not 1, a field missing or malformed |
| `stale_request` | 401 | `ts` is more than 300 seconds off |
| `disabled` | 403 | the feature is switched off in WHMCS as a whole (a service set to Off answers 200 instead) |
| `not_found` | 404 | no Active or Suspended service has this domain |
| `bad_signature` | 401 | the signature does not match the service's key |
| `rate_limited` | 429 | more than 30 signed requests in a clock hour from one IP address for one service |

If WHMCS itself fails, the answer is HTTP 503 with `disabled`.

The limit is counted per IP address and service together, because many client sites can share one hosting server's address. The endpoint answers directly and never redirects, as long as the copied URL is the final one: the WHMCS System URL must be the address WHMCS really uses (`https`, with or without `www`). If two services have the same domain, the key decides which one answers. Refusals are written to the WHMCS Activity Log without the key or signature, at most 30 per address and hour.

## Test with curl
In a shell with `openssl`:

```sh
read -rs KEY            # paste the site key, press Enter
URL='https://<whmcs>/modules/addons/monlam_studio_whmcs/billing.php'
DOMAIN='example.org'
TS=$(date +%s)
SIG=$(printf '%s\n%s' "$DOMAIN" "$TS" | openssl dgst -sha256 -hmac "$KEY" | sed 's/^.* //')
curl -sS -i "$URL" -H 'Content-Type: application/json' -d "{\"v\":1,\"domain\":\"$DOMAIN\",\"ts\":$TS,\"sig\":\"$SIG\"}"
```

Or use `tools/sign-billing-request.php` from the source repository, which prints the curl command or sends the request.

**Invoices made by hand:** put the website's domain in a line's description (for example `Hosting renewal example.org`), or the site gets no Pay Now link. Paying such an invoice does not move the service's Next Due Date in WHMCS; change that yourself.
