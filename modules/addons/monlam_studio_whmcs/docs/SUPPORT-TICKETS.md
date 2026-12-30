# Website support forms to WHMCS tickets (ticket contract v1)

The support/contact form of the **Monlam Studio WP** and **Monlam Studio Presta** plugins sends the message to WHMCS, which opens a support ticket in the department chosen in the addon. The plugins never email a support address, so changing the department's address in WHMCS changes nothing on the websites.

## Request
`POST https://<whmcs>/modules/addons/monlam_studio_whmcs/ticket.php`, `Content-Type: application/json`, sent by the website's **server** (never by the visitor's browser: the site key must not reach it).

The URL is the stored billing endpoint with `billing.php` replaced by `ticket.php`, and the key is the site key the plugin already has. Nothing has to be paired again.

| Field | Type | Rule |
|---|---|---|
| `v` | number | `1` |
| `domain` | string | as in billing: lowercase host, no scheme, port, path or leading `www.` |
| `ts` | number | Unix time, at most 300 s from the WHMCS clock |
| `request_id` | string | 32 lowercase hex, random, **one per form submission**, reused on every retry of it |
| `name` | string | required, 1 to 100 characters |
| `email` | string | required, a valid address, at most 254 characters |
| `website` | string | optional (`""` or omitted), at most 200 characters |
| `message` | string | required, the "issue" text, 1 to 5000 characters, plain text |
| `platform` | string | optional, `wordpress` or `prestashop`, a label only, not signed |
| `files` | array | optional, see **Attachments** (addon 0.12.0 or later) |
| `sig` | string | lowercase hex, see below |

Without files the whole body is at most 40,960 bytes. Text is UTF-8.

## Signature
HMAC-SHA256, keyed with the 64-character site key **as text**, of these eight lines joined with one line feed (no trailing one):

```
ticket-v1
<domain>
<ts>
<request_id>
<sha256 hex of name>
<sha256 hex of email>
<sha256 hex of website>
<sha256 hex of message>
```

Each hash is of the exact UTF-8 text put in the JSON field (do not trim or change it after hashing). A missing `website` hashes as the empty string.

```php
$sig = hash_hmac('sha256', implode("\n", ['ticket-v1', $domain, $ts, $requestId,
    hash('sha256', $name), hash('sha256', $email), hash('sha256', $website), hash('sha256', $message)]), $siteKey);
```

**Test vector.** key `0123456789abcdef` repeated 4 times, domain `example.org`, ts `1767000000`, request_id `00112233445566778899aabbccddeeff`, name `Jane Doe`, email `jane@example.com`, website `https://example.org/shop`, message `The checkout page is blank.` + line feed + `Second line.` gives
`64769387595a28ea8d10e24fb7ec9f33` followed by `7e19b2abc0aef15cab1a48467f310c22` (one string of 64 characters).

## Attachments
Optional. A request without `files` (or with `[]`) is signed and answered exactly as above, so current modules keep working.

**First ask what WHMCS accepts:** `GET …/ticket.php` (no body, no signature) answers
```json
{"ok":true,"files":{"max_count":3,"max_bytes":5242880,"max_total_bytes":10485760,"types":["jpg","jpeg","png","gif","webp","pdf"]}}
```
Cache it for up to an hour. Show the attachment field only when this answers 200 with `max_count` above 0. An older addon answers `bad_request` and takes no files; so do not send `files` to it. `types` is the safe list above reduced to what WHMCS itself allows (*Allowed File Attachment Types*), and the sizes shrink if the server's PHP cannot take that much, so use the values returned. `disabled` (403) means tickets are off.

**Send** `"files":[{"name":"screenshot.png","data":"<standard base64 of the file>"}]`, sizes counted in decoded bytes.

**Sign** by adding, after the message hash, one line per file in array order: `<sha256 hex of name> <sha256 hex of the file's bytes>` (one space). No files, no extra lines.

Test vector: the request above plus one file named `screenshot.png` whose base64 is `iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==` gives `c49ef9a122b94e80808d6a828247359a` followed by `477dbf0623e103f51d1af613b1873237`.

**A refused file does not stop the ticket.** The ticket is opened with the accepted files and the message, and the answer says which were left out:
```json
{"ok":true,"ticket":"ABC-123456","duplicate":false,"files":{"attached":1,"refused":[{"index":1,"reason":"type"}]}}
```
`index` is the position in your array, from 0. `files` is present only when files were sent. Tell the visitor the message was sent and which file was not.

| `reason` | Meaning |
|---|---|
| `type` | the extension is not in `types` |
| `content` | the bytes are not really that kind of file, or it is empty |
| `too_large` | over `max_bytes` |
| `total_too_large` | would take the accepted files over `max_total_bytes` |
| `too_many` | more than `max_count` |
| `disabled` | attachments are switched off |
| `whmcs` | WHMCS refused the files; the ticket was opened without them |

Two more errors: `invalid_field` with `"field":"files"` when `files` is not a list of at most 10 `{name, data}` objects (name up to 255 characters, data valid base64), and `too_large` (HTTP 413) when the whole request is bigger than WHMCS can take: send again without files, same `request_id`. Allow at least 60 s for a request with files. Visitor file names are reduced to safe characters in the ticket.

## Answers
Success, HTTP 200: `{"ok":true,"ticket":"ABC-123456","duplicate":false}`. `ticket` is the number the visitor sees. A retry of a request_id that already made a ticket answers the same number with `duplicate: true` and creates nothing.

Errors: `{"ok":false,"error":"…"}`

| Error | HTTP | When | What the site should do |
|---|---|---|---|
| `bad_request` | 400 | not POST, bad JSON, `v`, `domain`, `ts`, `request_id` or `sig` missing or malformed, body too large | log it; a bug |
| `invalid_field` | 422 | also has `"field": "name"`, `"email"`, `"website"` or `"message"` | ask the visitor to correct that field |
| `stale_request` | 401 | the site's clock is off | log it |
| `bad_signature` | 401 | the signature does not match the site key | log it; pair again |
| `disabled` | 403 (503 if WHMCS itself fails) | support tickets are switched off in WHMCS | show the failure message |
| `not_found` | 404 | no Active or Suspended service has this domain | show the failure message |
| `in_progress` | 409 | the same request_id is still being processed | retry the same request_id after a few seconds |
| `rate_limited` | 429 | see limits (`Retry-After` header) | show "try again later" |
| `ticket_failed` | 503 | WHMCS could not open the ticket | retry the same request_id |

On any failure, including a timeout, keep what the visitor typed and never claim it was sent. Allow at least 30 s for the answer. A retry has the same `request_id` and fields with a new `ts` and `sig`.

## Limits
Per clock hour: 10 new tickets for one website's hosting service (30 per day), 3 for one visitor email address per service, 100 from one server IP address. Retries of an existing ticket do not count towards the first three. Sites keep their own honeypot, minimum time and hourly limits.

## In WHMCS
Switch on under **Website Due Dates ▸ Support tickets from websites** (off by default, with attachments on; *Billing due date for websites* must be `enabled`) and choose the department (default: the one named Support). The ticket is opened for the visitor's name and email, **not** for the client's account: the address is unverified. It says which website it came from. WHMCS sends its usual "ticket opened" email to that address unless the option is unticked.
