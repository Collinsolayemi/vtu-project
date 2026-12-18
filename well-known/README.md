# Adildata local API testing

Open **http://127.0.0.1:8000**. This folder contains a custom PHP API, so the page provides server status and Postman downloads rather than a customer website.

The exported `adilahlx_superior.sql` has been imported into an isolated MySQL instance at **127.0.0.1:3307**. Its 45 tables contain the cPanel snapshot. A separate local test account has been added with a 10,000 test wallet balance; its credentials are included in the local Postman environment. The original SQL export is unchanged.

Import both files into Postman:

- `postman/Adildata.postman_collection.json`
- `postman/Adildata.local.postman_environment.json`

Select **Adildata — local database copy**, then send **API health**, **Login**, and **Wallet balance**. Login automatically saves the bearer token. Start with the authentication, wallet, notification and referral read requests. The collection has 175 requests covering all 116 `api.php` action names and the original standalone endpoints.

Electricity purchases save their debit and receipt atomically before calling VTpass. Send a unique `request_id` or `Idempotency-Key` and reuse it for retries. Confirmed failures refund once without overwriting concurrent wallet changes. Code `000` with a pending nested status stays pending; timeouts and unknown responses also remain pending until the original reference is resolved. POST `{"action":"status","request_id":"RETURNED_PROVIDER_REFERENCE"}` with authentication to `purchaseElectricity.php` to retrieve or resolve a purchase. History endpoints identify pending electricity separately from refunded transactions. Set up the CLI-only `scripts/reconcile-electricity.php` as a cPanel cron every minute for automatic settlement/refunds; see `INSTALL-ELECTRICITY.txt`. Storage is created automatically, and the database account needs CREATE/ALTER permission for the upgrade.

The exam checkout in `buyEducationPin.php` and the website reads the VTpass catalog and charges the confirmed NGN quote. Provider-confirmed failures refund the original debit once. Purchases awaiting confirmation can be checked by reference, and delivered PINs and serials appear in **My exam tokens**. See `INSTALL-EXAM-TOKENS.txt` for the API actions, reconciliation and current provider availability.

Referral commissions apply only to successful data purchases (Bardetech, SME, CG and Coupon), verification services, NIN slips and BVN slips. Airtime, bills, funding, transfers and other services do not earn commissions. Purchases receive a server-controlled service category; legacy records use conservative product matching. Pending or failed transactions are excluded, and recorded commissions are unique by purchase and buyer/payment reference. Retries recheck success and eligibility while retaining the recorded rate. Existing paid history remains intact. Referral responses include `commission_services`; no new API actions are required. The nullable `transactions_tbl.referral_service` column is added automatically; the database user needs ALTER permission for the upgrade.

The collection automatically captures notification IDs, plan-type IDs, plan IDs, and provider variation codes when those endpoints return them. Supply the requested phone, meter, smartcard, or plan variables before testing the corresponding requests. For registration, use a new local test email; the included account already exists.

`enable_account_changes` defaults to `false`; change it to `true` when deliberately testing PIN/password changes, registration, device tokens, or notifications. `enable_financial_tests` also defaults to `false`. Financial requests are skipped until you enable it. The imported provider configuration still points to real providers, so a local wallet alone does not make airtime/data/bill purchases into sandbox transactions.

Known original backend limitations remain visible in the collection. Several older endpoints expect bcrypt tokens and reject the raw tokens returned by login. Native Firebase push and CAC uploads depend on cPanel files outside this backup. CAC business submission also does not persist the application. Password recovery now uses the bundled mailer and the API's own reset page.

Expo and native Firebase device registrations use the existing `saveDeviceToken.php` endpoint. Administrator push sends can target one user, a selected group or a platform-filtered broadcast. The status response reports provider receipts and device acknowledgements separately. The Admin Panel's **App banners** page manages the public `app_banners` feed for the mobile home screen. See `INSTALL-MOBILE-APP.txt` for setup and the mobile API fields.

**Store and parcel dispatch** in the Admin Panel manages the single-vendor catalog, inventory, checkout fees, promo codes, store orders and manually dispatched parcels. The API supports wallet checkout and Flutterwave NGN bank transfers with beneficiary confirmation. See `INSTALL-ADDITIONAL-SERVICES.txt` for setup and endpoint details.

The storefront release adds discovery, menus, ratings, saved carts and addresses, gift details, road-based fees and ETA, loyalty and spins, and Flutterwave collections for store orders. The Admin Panel manages ADILDATA-operated storefronts. See `INSTALL-STORE-SCREENS.txt` for provider settings, payment settlement, and the client API flow.

The hosted environment, `postman/Adildata.cPanel.postman_environment.json`, points to `https://api.adildata.com.ng`. Fill in a hosted test account before using it. On cPanel, the PHP API connects to MySQL using `DB_CPANEL_HOST=localhost` and your assigned database user in `config/.env`. The local application uses the exported database copy.

To restart the local services from this folder:

```powershell
node scripts/database.mjs start-local
node scripts/start.mjs local 8000
```

For a foreground PHP server you can stop with Ctrl+C, use `scripts/start-local.cmd` after stopping the existing background server. To stop only the background PHP server started by this setup:

```powershell
$apiProcess = Get-Content -LiteralPath '.local/php-local-8000.json' -Raw | ConvertFrom-Json
Stop-Process -Id $apiProcess.pid
```

Other setup commands:

```powershell
node scripts/database.mjs check local
node scripts/database.mjs export-local
node scripts/build-postman.mjs
node scripts/smoke.mjs
```

Connection profiles and credentials live in `.env`; the example file contains no secrets. `DB_PROFILE=local` selects the snapshot. If direct cPanel MySQL access becomes available later, `node scripts/start.mjs cpanel 8001` starts a separate local API connected through the cPanel profile. `node scripts/database.mjs export-cpanel` creates a fresh read-only dump in `backups/`. Database imports are restricted to the local profile and will not overwrite an existing local database.

The development router serves only public API endpoints and the Postman downloads. It blocks credentials, SQL exports, archives, private uploads, logs and database/debug helper scripts. Local database files, credentials, customer files and backups are excluded from Git.

## Data purchase checks

Both the standalone data endpoints and the `api.php` actions use `config/data-purchase.php`. VTpass requests use the required Lagos date/time prefix, select a current provider variation, and validate its price before reserving wallet funds. Provider rejections return their message and code. The wallet debit and initial transaction record are committed together, and refunds add back only the failed purchase amount. Legacy tokens remain valid while selecting plans and making the purchase.

Run `node scripts/check-data-purchases.mjs` to verify the purchase flow. It clones table structures into a temporary local database, uses synthetic accounts and a provider on loopback, and removes its own marked test database afterward. It covers both VTpass and Bardetech routes, price validation, provider failures, refunds during concurrent wallet credits, transaction storage, token compatibility, and browser preflight.

## Monnify funding

Virtual account creation, account retrieval, KYC account setup, and incoming deposit handling use Monnify. Both `generate_account` and `generate_monnify` create or reuse a Monnify reserved account. The existing response field names remain available. The backend also reads the companion website's saved `Bank - Number - Name` account format.

The settings come from `edutech_settings`: `MONNIFY_BASE_URL`, `MONNIFY_API_KEY`, `MONNIFY_API_SECRET`, and `MONNIFY_API_CONTRACT`. Optional environment overrides are shown in `.env.example`; `MONNIFY_CONTRACT_CODE` overrides the stored contract code. Live funding uses `https://api.monnify.com`. Configure the Monnify transaction webhook as `https://api.adildata.com.ng/webhook.php`. The callback checks `monnify-signature` against HMAC SHA-512 of the original request body with the Monnify API secret, then credits only paid reserved-account transactions belonging to a saved account.

The backend prepares `monnify_webhook_events` and expands wallet and funding-history amounts to `DECIMAL(14,2)` when Monnify storage is first needed. The equivalent migration is in `config/monnify-schema.sql`. Credits use `amountPaid`, preserving the prior policy of crediting the amount sent before provider settlement fees. The payment event, wallet balance, payment history, wallet history, and in-app notification are committed together. Unique transaction and payment references prevent duplicate credits; push delivery happens after acknowledgment.

Run `node scripts/check-monnify.mjs` to check account creation and signed deposits with synthetic users, a loopback provider, and an owned temporary database. It exercises two server processes for concurrent webhook delivery, failed ledger writes and retries, legacy account retrieval, kobo balances, and subsequent data purchases. The credentials in the local database snapshot returned HTTP 401 from the live Monnify API on 2026-11-18; use current live credentials and their matching contract before creating hosted accounts.

## NIN and BVN verification and lookup

The API uses the companion website's Dojah settings in `edutech_settings`: `DOJA_BASE_URL`, `DOJA_API_KEY`, and `DOJA_APP_ID`. Optional `DOJAH_*` overrides are shown in `.env.example`. The provider address defaults to `https://api.dojah.io/api`; hosted requests require HTTPS to `api.dojah.io`. NIN slips use `/v1/kyc/nin/nin_slip`, which returns the original PDF as base64 in `entity.nin_id`. Configure a secret key, matching App ID and access to this endpoint through Dojah. No live identity lookup was performed during development.

| API action | Method | Input | Price setting | Current price |
| --- | --- | --- | --- | --- |
| `identity_services` | GET | Bearer token | — | Lists configured services |
| `verify_nin` | POST | `nin`, `pin`, `request_id`, `slip_type: regular` | `nin_search_regular_price` | ₦170 |
| `verify_nin` | POST | `nin`, `pin`, `request_id`, `slip_type: improved` | `nin_search_improve_price` | ₦200 |
| `verify_nin` | POST | `nin`, `pin`, `request_id`, `slip_type: premium` | `nin_search_premium_price` | ₦320 |
| `verify_bvn` | POST | `bvn`, `pin`, `request_id`, `variant: basic` | `bvn_verification_price` | ₦100 |
| `verify_bvn` | POST | `bvn`, `pin`, `request_id`, `variant: advanced` | `bvn_advance_verification_price` | ₦150 |
| `verification_history` | GET | Optional `limit` (1–100) | — | No charge |
| `verification_result` | GET | `id` from the lookup response | — | No charge |

All five actions require an active user's bearer token. Paid lookups require that user's four-digit transaction PIN and sufficient wallet balance. Send NIN/BVN as strings with 11 digits to preserve leading zeroes. Spaces and hyphens are normalized. NIN `slip_type` accepts `regular`, `improved` and `premium` and defaults to `regular` when omitted; BVN continues to use `variant`. The server reads and locks the latest saved price inside the debit transaction and ignores any client-supplied amount or price. These lookups save their own results separately from Monnify account KYC.

The first service-list or lookup request sets the three NIN prices to ₦170, ₦200 and ₦320 and saves `nin_slip_pricing_version=1` in `edutech_settings`. This one-time upgrade changes the old premium price of ₦350. Keep the marker: later administrator edits to the three price keys survive requests and server restarts. Manage prices through the existing backend settings interface or phpMyAdmin. Missing, zero or invalid saved prices disable the affected service without billing. `identity_services` returns `currency: NGN`, the three NIN services with `slip_type` and `price_setting`, plus the two BVN services. It reads settings on every request and sends `Cache-Control: no-store`. Mobile clients should refresh this endpoint when opening or resuming the NIN screen and display its prices. This update changes only the backend.

For example, send `POST /api.php?action=verify_nin` with `Authorization: Bearer <token>` and this JSON, replacing the example values with your test inputs:

```json
{
  "nin": "01234567890",
  "slip_type": "premium",
  "pin": "2468",
  "request_id": "your-unique-lookup-reference"
}
```

Reuse the same `request_id` or `Idempotency-Key` header when retrying the same lookup. Duplicate requests return the existing result or pending state and make no additional provider call or charge. A reused reference with another identifier, slip type or BVN variant returns HTTP 409. Requests without a reference receive a generated one; clients should supply their own reference so a network retry can be matched even when no response arrived. A new reference represents a new paid lookup. Historical results, in-flight reservations and their refunds keep the original transaction price after settings change. Old `nin_basic` requests that omit `slip_type` can replay their original result without billing again.

Successful responses contain `data.success=true`, `verification_id`, a transaction reference, normalized `identity` fields, the price and wallet balance. Basic BVN results contain names, date of birth, gender, phone and photo; advanced BVN also includes available address, email, NIN and enrollment details. A completed provider failure has `data.success=false`, `status=failed`, and `amount_charged=0`; the wallet is refunded atomically. A pending response reports `amount_reserved`. Check `verification_result` before retrying; unresolved pending lookups become eligible for one refund after five minutes when their result or original request is checked. Storage failures return HTTP 503 and leave the journal pending for recovery.

NIN responses also include `data.slip_type`. The encrypted `identity` contains NIN, first/middle/last/full names, photo, date of birth, gender, phone, email, address, `residence_adressline` (the existing slip field alias), residence LGA/state, provider `tracking_id`, signature and available nationality/origin/birth/marital-status fields. `type`, `slip_type` and `issued_at` identify the slip and when the backend generated it. `qrcode` is a PNG data URI and `qr_data` is its decoded identity object; the backend generates the image locally and never sends identity data to a QR service. `qr_source: backend` distinguishes this image from an official NIMC verification signature or URL.

All new slips require NIN, first/last names, a valid photo, DOB and the original Dojah PDF. Regular also requires gender and residence address/LGA/state; Premium also requires gender. Provider tracking ID is optional because the documented slip response can omit it. Missing/invalid required data fails and refunds the wallet; identity/tracking values are never invented. NIN responses include the validated `nin_id`, document source, MIME type and checksum. `downloadNinSlip.php` serves the result owner's PDF with GET/POST authentication, and `original=1` returns the saved Dojah file unchanged. Regular uses that original when available; Improved/Premium render the supplied reference designs. Older saved records retain reference-layout downloads. PDF downloads do not call Dojah again or debit the wallet. Locally rendered card QR codes contain NIN/names/DOB/gender and are not NIMC signatures; the provider original preserves its own QR/signature content. See `INSTALL-NIN-DESIGNS.txt` for upload and migration details.

Results are encrypted with AES-256-GCM and authenticated against their owner, journal ID and transaction reference. History exposes only the last four identifier digits, and result access is restricted to the owner. Responses disable caching. OpenSSL and cURL must be enabled in PHP. The backend generates `config/identity-storage-key.php` once; PHP needs write access to that file's directory on the first lookup. Alternatively, configure a stable 64-character hexadecimal `IDENTITY_ENCRYPTION_KEY` in your protected environment, or set `IDENTITY_KEY_FILE` to a private writable location. **Back up the storage key with the database and preserve it across updates.** Replacing the key prevents old results from being decrypted. Deployment archives exclude credentials and generated storage keys. The included `config/.htaccess` blocks direct HTTP access to configuration files on Apache.

The `identity_verifications` journal is created automatically on first use. Before a paid lookup, the backend prepares shared wallet/funding storage and upgrades transaction amounts to `DECIMAL(14,2)`. Manual setup is available through `config/monnify-schema.sql` and then `config/identity-schema.sql` if your database user cannot create or alter tables automatically. BVN prices are preserved; NIN prices receive the one-time upgrade above. The bundled QR encoder requires PHP 8.1+, iconv and zlib, with no Composer, GD or Imagick installation.

In Postman, open **13 — NIN and BVN lookups** after Login. Send **Identity services and prices**, fill `nin` or `bvn` plus `pin`, and set `enable_financial_tests=true` before sending a lookup. The default `{{$guid}}` creates a new request reference on each send; replace it with the captured `{{verification_request_id}}` to retry a completed lookup. The collection captures `verification_id` for **Verification result**. **Verification history** needs only the bearer token. Local financial requests still reach the configured provider unless you run the dedicated mock checks.

Install the test-only QR decoder with `npm.cmd install --prefix .local/nin-qa --no-save --ignore-scripts --package-lock=false jsqr@1.4.0`, then run `node scripts/check-identity.mjs` for isolated regression checks. It clones table structures into an owned temporary local database, seeds synthetic accounts and identifiers, overrides both Dojah credential aliases, uses a loopback provider, and removes its temporary database/key afterward. Set `IDENTITY_TEST_PORT` only when the backend's local database runs on a different port. Checks cover all three NIN slip types, actual QR scanning, required field omissions and refunds, one-time pricing initialization, live settings changes, stale/client prices, original-price refunds/replays, BVN services, PIN validation, encrypted storage, access controls, concurrency, idempotency, ledger rollback and stale pending recovery. No live identity records are queried. The cPanel upload ZIP contains only the modified identity helper, new QR helper, bundled encoder files and new installation notes; test tools and Postman files are separate.

## Leaderboard

The leaderboard defaults to **successful purchase spending for the current calendar month**. It ranks active users from `transactions_tbl` where `status=1`, `is_bill=1` and `amount>0`. Failed/pending purchases, funding records and zero/negative amounts do not contribute. All recorded paid services that meet those conditions count, including successful identity lookups. The API reads existing activity; it does not call a provider or change a wallet.

| Action | Method | Response |
| --- | --- | --- |
| `leaderboard` | GET | Ranked users, top-three podium, your rank, period summary and pagination |
| `get_leaderboard` | GET | Alias for `leaderboard` |
| `my_leaderboard_rank` | GET | Your rank and period summary |

All three actions require `Authorization: Bearer <token>`. They are available in **14 — Leaderboard** in Postman and need no financial-test flag.

```http
GET /api.php?action=leaderboard&metric=spending&period=monthly&limit=50&page=1
Authorization: Bearer <token>
```

Supported query parameters:

| Parameter | Values | Default |
| --- | --- | --- |
| `metric` | `spending`, `purchases`, `referrals` | `spending` |
| `period` | `daily`, `weekly`, `monthly`, `yearly`, `all_time` | `monthly` |
| `date` | A valid `YYYY-MM-DD` inside the period to view; omit for the current period | Today in Lagos |
| `limit` | 1–100 | 50 |
| `page` | 1–10000 | 1 |

Calendar periods use **Africa/Lagos**. Weeks start on Monday. `starts_at` is inclusive and `ends_at` is exclusive. Future-dated activity is excluded. `all_time` includes qualifying history up to now and does not accept a nonempty `date` filter. The backend converts boundaries to UTC before comparing MySQL timestamps, reads each response from a consistent database snapshot, then restores the connection's timezone. The older local snapshot may have an empty current-month leaderboard; use the **All-time leaderboard** Postman request to inspect its historical activity.

`data.leaderboard` is an array of entries with `user_id`, `display_name`, `initials`, `rank`, `position`, `score`, `score_formatted`, `total_spent`, `purchase_count`, `referral_count`, `is_me` and `qualified`. Spending scores use NGN; the other scores are counts. Public names are abbreviated, such as `Alpha C.`. Email addresses, phone numbers, credentials, funding accounts and identity identifiers are excluded. Responses use `Cache-Control: no-store`.

Equal scores share a competition rank: **1, 1, 3**. `position` remains unique, ordered by score descending and then user ID ascending, so pages remain deterministic when scores tie. `data.podium` contains the top three positions regardless of the requested page. `data.my_rank` always belongs to the authenticated user, including when they are outside the page. Users with no qualifying activity receive `rank=null`, `position=null`, `score=0` and `qualified=false`. `pagination` contains `page`, `limit`, `total_pages` and `has_next`; a page beyond the results returns an empty array.

The `purchases` metric counts the same qualifying purchase rows. The `referrals` metric counts distinct active referred users by their first valid referral date. Self-referrals, duplicates, inactive accounts and future referrals are excluded. Repeating an older referral record in a later month does not count that user again for the later period. Referral status is honored where the existing table has that column. Purchase fields are zero on referral entries because that ranking uses referral activity.

Leaderboard prize tables are created automatically. Open **Leaderboard prizes** in the website Admin Panel to manage cash or item rewards by position. The API adds `prizes`, `prize_revision` and `winners`; entries include `prize`, `prize_text` and `is_prize_winner`. Ties keep their competition rank, while prize assignment uses the unique position order. The app must render these returned fields for backend prize edits to appear without a later release. Optional performance indexes in `config/leaderboard-indexes.sql` remain manual.

Run `php -d extension=mysqli scripts/check-leaderboard.php` to verify the calculation against synthetic users and an owned temporary local database. It covers eligibility, kobo totals, competition ranks across pages, podium and own-rank access, referral duplicates, Lagos calendar/UTC boundaries, historical and leap-day periods, future exclusion, input validation, schema compatibility and storage failure recovery. It removes only its marked test database. `node scripts/smoke.mjs` also verifies authenticated leaderboard routes, GET-only behavior, invalid requests and private-file blocking.

## Forgot password and password recovery

The legacy `resetPassword.php` now uses the backend's bundled PHPMailer library and configurable mail settings. Its reset link points to the API's `reset-password.php`, where a user can choose a new password. The hardcoded mailer path and reset link to another site have been removed. Requesting a reset preserves the current password and login sessions; a successful reset changes the password and revokes old API and legacy remembered-login tokens.

| Action / endpoint | Method | Input |
| --- | --- | --- |
| `api.php?action=forgot_password` | POST | `email` |
| `api.php?action=request_password_reset` | POST | Alias for `forgot_password` |
| `api.php?action=validate_reset_token` | POST | `reset_token` from the emailed link |
| `api.php?action=reset_password` | POST | `reset_token`, `new_password`, optional `password_confirmation` |
| `resetPassword.php` | POST | Legacy reset request; JSON or form `email` |
| `completePasswordReset.php` | POST | Standalone completion with the same reset fields |
| `reset-password.php?token=...` | GET | Browser reset form from the emailed link |

These recovery endpoints do not require a bearer token. Reset tokens contain 32 random bytes, are delivered only by email, expire after 30 minutes and are stored only as SHA-256 hashes. Successful request responses use the same message for known, unknown and inactive accounts. A resend within 60 seconds keeps the pending link and sends no additional email; a later resend creates a new token and invalidates the previous link. Request limits allow five attempts per email and twenty per IP in each 15-minute window. Exceeding the email limit returns the generic accepted response; the IP limit returns HTTP 429 with `Retry-After`.

Mail setup on cPanel:

1. Open **Email Accounts**, select the mailbox you want to use, then open **Connect Devices** to get its SMTP hostname, port and authentication details.
2. Add or update the following entries in the API's protected `config/.env`, using that mailbox's actual values:

```env
MAIL_TRANSPORT="smtp"
SMTP_HOST="smtp_hostname_from_cpanel"
SMTP_PORT="465"
SMTP_ENCRYPTION="ssl"
SMTP_USERNAME="your_full_mailbox_address"
SMTP_PASSWORD="your_mailbox_password"
MAIL_FROM_ADDRESS="your_full_mailbox_address"
MAIL_FROM_NAME="Adildata"
PASSWORD_RESET_URL="https://api.adildata.com.ng/reset-password.php"
```

Port 465 uses `ssl`; port 587 uses `tls`. Use the hostname provided by cPanel so certificate verification matches the server. Environment settings override the same `SMTP_*`, `MAIL_*` and `PASSWORD_RESET_URL` entries in `edutech_settings`; `SMTP_USER`/`SMTP_PASS` are accepted aliases. Explicit `MAIL_TRANSPORT=mail` can use cPanel's PHP `mail()` transport with a configured `MAIL_FROM_ADDRESS`. SMTP is the default and requires credentials. TLS verification remains enabled; `SMTP_CA_FILE` can point to a trusted CA bundle when needed. Plain SMTP is accepted only for loopback checks under the local database profile.

`PASSWORD_RESET_URL` defaults to `APP_URL` plus `/reset-password.php`, or to the hosted API URL when no app URL is configured. It uses server settings rather than an incoming Host header. A custom HTTPS reset page can be configured if it submits the emailed token to the completion API. The bundled page supports mobile screens, validates both passwords, disables caching, sends no referrer and loads no external assets.

Example request:

```http
POST /api.php?action=forgot_password
Content-Type: application/json

{"email":"your_registered_email"}
```

Then open the emailed link, or copy its `token` query value into this completion request:

```http
POST /api.php?action=reset_password
Content-Type: application/json

{"reset_token":"token_from_email","new_password":"your_new_password","password_confirmation":"your_new_password"}
```

New passwords require at least eight characters and at most 72 UTF-8 bytes to prevent bcrypt truncation. They are hashed with PHP's password API and retain their exact characters, including surrounding spaces. API login continues to accept older passwords that registration previously trimmed. Invalid/expired/used tokens, malformed input and mismatched passwords return HTTP 400. Mail configuration, delivery or storage failures return HTTP 503 with a concise message and no provider diagnostics. Completion atomically updates the password, consumes the reset token, clears old reset fields and revokes login tokens; a failed storage update rolls back all those changes. Wallet balances and transaction PINs are unaffected.

The backend creates `password_reset_requests` and `password_reset_request_limits` automatically. `config/password-reset-schema.sql` is available for manual setup when the database user cannot create tables. The older unrelated `password_resets` table is retained.

In Postman, open **15 — Password recovery**, set `email` and `enable_account_changes=true`, then send **Forgot password**. Copy the token from the email into the secret `reset_token` variable, set `new_password`, optionally send **Validate reset token**, and then send **Reset password**. Update the environment's `password` to the new value before sending **Login** again. SMTP credentials belong in the backend's protected settings and are not included in the Postman bundle.

Run `node scripts/check-password-reset.mjs` to verify the full flow with synthetic recipients, a loopback SMTP server, two PHP server processes and an owned temporary database. It checks email authentication/content, token hashing/expiry/replay, generic replies, replacement links, password validation, session revocation, browser form submission, mail failures, atomic storage rollback/retry, concurrent requests/completion and rate limits. It sends no live emails and removes its marked test database. PHPMailer v7.2.0 is pinned under `lib/phpmailer` with its LGPL license; no Composer install or external frontend mailer is needed on cPanel.

## SMTP and email verification

SMTP is shared by password reset and six-digit email verification OTPs. Use the cPanel mailbox's SSL settings: `adildata.com.ng:465`, `SMTP_ENCRYPTION=ssl`, and `admin@adildata.com.ng`. Keep the real password in the protected server environment file. `request_email_verification`/`request_otp` returns a challenge ID; `verify_email`/`verify_otp` consumes the emailed code once. Codes expire in 10 minutes and lock after five incorrect attempts. New API registrations can send the code automatically; Login/Profile expose `email_verified`. Upload and API details are in [INSTALL-LEADERBOARD-EMAIL.txt](INSTALL-LEADERBOARD-EMAIL.txt).
