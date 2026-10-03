# Stage 34 — Web Customer Authentication Implementation Report

| Field | Value |
|---|---|
| Date/time | 2026-10-03 02:56 +03:00 |
| Repository | `D:\Projects\mambopay_backend` (local Development clone; no remote accessed) |
| Branch | `mambopay-evoucher-momo` |
| Starting commit | `8efb2ea374a312f85a666ef7d2b48d436edbd7cc` |
| Ending commit | None — changes are uncommitted, as instructed |
| Laravel / Sanctum / PHPUnit | 10.16.1 / 3.2.5 / 10.2.6 (PHP 8.5.9) |
| Production deployment status | **Not deployed.** Nothing pushed, merged or sent to any remote server |
| Merge readiness | **Ready for manual promotion review**, subject to the Staging reconciliation items below |

## 0. Staging schema reconciliation (2026-10-03)

The implementation now uses only the actual Staging columns:

| Table | Columns used |
|---|---|
| `web_customer_credentials` | `customer_id`, `web_identifier` (canonical E.164 MSISDN), `web_pin_hash`, `status`, `failed_login_attempts`, `locked_until`, `enrolled_at`, `last_login_at`, timestamps |
| `web_customer_otp_challenges` | `customer_id`, `msisdn`, `otp_hash`, `purpose`, `expires_at`, `consumed_at`, `attempts`, `max_attempts`, `last_sent_at`, timestamps |
| `customers` (new rows) | `msisdn`, `passcode`, `first_name`, `last_name`, optional `gender`/`date_of_birth`, `registration_date` (today), `user_type`, `status` |

**OTP verification without `verified_at` / `verification_token_hash`:**

- **Enrollment:** a correct code is exchanged, in the same transaction, for a random 64-character verification token. `otp_hash` is overwritten with `verified:` + SHA-256(token), so the code can no longer be checked. `expires_at` moves to the token expiry (15 minutes). Completion looks the token up by that hash with the same `msisdn` and `purpose = enroll`, `consumed_at` null and `expires_at` in the future, then sets `consumed_at`, which makes the token single use.
- **PIN reset:** the code is checked, the PIN written and the challenge consumed in one transaction, so no intermediate verified state exists.
- **Cooldown:** a cache cooldown applies equally to registered and unregistered numbers, and `last_sent_at` provides a durable backstop.

Sections 7, 8 and 12 below describe the original design; where they mention `verified_at`, `verification_token_hash`, `request_ip`, `code_hash`, `failed_attempts`, `pin_changed_at` or a credential `msisdn`, this section supersedes them. Section 12 item 1 is resolved. Results after reconciliation: Stage 34 file 38 tests / 301 assertions; full suite in section 9.

## 0a. Approved additive migration (2026-10-03)

Staging defines `web_customer_otp_challenges.customer_id` as `BIGINT UNSIGNED NOT NULL`, but an enrollment challenge is created (`WebCustomerOtpService::issue()`, called from `requestEnrollment()` with `null`) before the customer exists. The customer id is assigned only in `completeEnrollment()`, inside the creation transaction.

| Item | Value |
|---|---|
| File | `database/migrations/2026_10_03_000002_make_web_customer_otp_challenges_customer_id_nullable.php` |
| `up()` | `ALTER TABLE web_customer_otp_challenges MODIFY customer_id BIGINT UNSIGNED NULL` |
| `down()` | `ALTER TABLE web_customer_otp_challenges MODIFY customer_id BIGINT UNSIGNED NOT NULL` — fails while any row has a NULL `customer_id`; remove those rows first |
| Scope | Nullability only. Type, the `customer_id` index, the `msisdn + purpose` and `expires_at + consumed_at` indexes and all other columns are unchanged. No foreign key exists |
| Guard | Runs only on MySQL/MariaDB when the table exists, so it is a no-op on the local Development database (which lacks the table) and on SQLite |
| Dependencies | None; raw SQL avoids doctrine/dbal |
| Approved migrations | `2026_10_02_215429_…` and `2026_10_03_000001_…` are unmodified |
| Execution | **Not run** against any database |
| Application code | Unchanged by this fix; it already writes NULL for enrollment and the real id at completion and for PIN reset |

## 1. Objective

Let one canonical `customers` identity sign in to MamboPay Web with the same PIN used on App/USSD, without changing the App/USSD credential (`customers.passcode`), without a second customer record, and without touching protected files.

## 2. Pre-implementation findings (local repository)

| Finding | Consequence |
|---|---|
| `routes/api.php` (protected) already defines `POST login`, `GET me`, `POST logout`, `POST pin/change`, `POST pin/reset` under `/api/v1/customer/auth` for the Development `CustomerAuthController` | Stage 34 routes cannot be added without overriding these. Registration is therefore feature-flagged and refuses to override unless explicitly allowed |
| Local `customers` has no `passcode` column; Development stores a hashed `customers.pin` | Stage 34 targets the Staging schema. Tests use an isolated SQLite schema with `customers.passcode` |
| `web_customer_credentials` / `web_customer_otp_challenges` migrations are not in this repository | Not recreated. Column names used by the models are listed in section 10 for verification against Staging |
| Existing tests run on in-memory SQLite per test | Stage 34 tests follow the same pattern; no real database is touched |
| Sanctum `customer` guard checks the provider model | Tokens owned by `WebCustomerCredential` cannot satisfy the Development `customer` guard |

## 3. Files

**NEW**

- `config/web_customer_auth.php`
- `app/Providers/WebCustomerAuthServiceProvider.php`
- `routes/web_customer_auth.php`
- `app/Http/Controllers/Api/WebCustomer/WebCustomerAuthController.php`
- `app/Http/Middleware/AuthenticateWebCustomerToken.php`
- `app/Http/Responses/WebCustomerAuthResponse.php`
- `app/Models/WebCustomerCredential.php`
- `app/Models/WebCustomerOtpChallenge.php`
- `app/Services/WebCustomerAuth/WebCustomerAuthService.php`
- `app/Services/WebCustomerAuth/WebCustomerOtpService.php`
- `app/Services/WebCustomerAuth/WebCustomerMsisdn.php`
- `app/Services/WebCustomerAuth/WebCustomerAuthException.php`
- `app/Services/WebCustomerAuth/Delivery/WebOtpDelivery.php`
- `app/Services/WebCustomerAuth/Delivery/UnavailableWebOtpDelivery.php`
- `app/Services/WebCustomerAuth/Delivery/WebOtpDeliveryUnavailable.php`
- `tests/Feature/WebCustomerAuthTest.php`
- `tests/Concerns/UsesWebCustomerAuthSqlite.php`
- `tests/Support/FakeWebOtpDelivery.php`
- `stage34_change_control/STAGE34_CHANGE_REGISTER.md`
- `stage34_change_control/STAGE34_WEB_AUTH_IMPLEMENTATION_REPORT.md`

**MODIFIED**

- `config/app.php` — one line registering `App\Providers\WebCustomerAuthServiceProvider::class` immediately after `RouteServiceProvider`.

**REMOVED** — none.

## 4. Database migrations

Added (not run): `2026_10_03_000002_make_web_customer_otp_challenges_customer_id_nullable.php` — see section 0a. Already present on Staging (per instruction, not recreated):

- `2026_10_02_215429_create_web_customer_credentials_table.php`
- `2026_10_03_000001_create_web_customer_otp_challenges_table.php`

## 5. Routes added

All under the `api` middleware group and `/api` prefix, loaded from `routes/web_customer_auth.php`:

| Method | Path | Auth | Throttle |
|---|---|---|---|
| POST | `/api/v1/customer/auth/login` | none | `web-customer-login` (10/min per MSISDN, 20/min per IP) |
| GET | `/api/v1/customer/auth/me` | Web token | `api` |
| POST | `/api/v1/customer/auth/logout` | Web token | `api` |
| POST | `/api/v1/customer/auth/enroll/request` | none | `web-customer-otp` (3/min per MSISDN, 10/min per IP) |
| POST | `/api/v1/customer/auth/enroll/verify` | none | `web-customer-otp-verify` (10/min per MSISDN, 30/min per IP) |
| POST | `/api/v1/customer/auth/enroll/complete` | verification token | `web-customer-otp-verify` |
| POST | `/api/v1/customer/auth/pin/change` | Web token | `web-customer-pin-change` (10/min) |
| POST | `/api/v1/customer/auth/pin/forgot/request` | none | `web-customer-otp` |
| POST | `/api/v1/customer/auth/pin/reset` | OTP | `web-customer-otp-verify` |

**Registration rules**

| `WEB_CUSTOMER_AUTH_ENABLED` | `WEB_CUSTOMER_AUTH_ALLOW_ROUTE_OVERRIDE` | Result |
|---|---|---|
| false (default) | any | No Stage 34 routes registered |
| true | false (default) | Registered only if none of the nine paths already exist; otherwise nothing is registered and a warning (paths only) is logged |
| true | true | Registered; replaces any existing route at the same method and path |

Verified locally with `artisan route:list` in all three modes. In this Development repository the paths collide, so the default and enabled-without-override modes keep `CustomerAuthController` in place.

## 6. Middleware added

`App\Http\Middleware\AuthenticateWebCustomerToken`, referenced by class name (no Kernel alias, no `config/auth.php` guard). It:

1. Requires a bearer token and resolves it with Sanctum's `PersonalAccessToken::findToken`.
2. Rejects (401) unless `tokenable_type` is `WebCustomerCredential`, the token has the `customer` ability, and it is not expired (`expires_at`, plus `sanctum.expiration` if set).
3. Rejects (403 `ACCOUNT_INACTIVE`) if the credential is not `active`, or the linked customer is not `status = active` with `user_type = customer`.
4. Sets `$request->user()` to the credential for that request only.

Staff `User` tokens, Development `Customer` tokens and any other tokenable are rejected. Conversely, Web tokens cannot pass `auth:sanctum` + `sanctum.active` (non-User identities are rejected) or `auth:customer` (provider model mismatch).

## 7. Authentication design

- **Credential of record:** `customers.passcode`, compared with `hash_equals` against the submitted PIN exactly as stored. It is never hashed, and ordinary login never writes it.
- **Web copy:** `web_customer_credentials.web_pin_hash = Hash::make(pin)`, refreshed on every successful login if missing, stale or needing a rehash. It is never used on its own to authenticate.
- **Login order:** resolve exactly one customer by MSISDN variants → reject if the credential is locked (423) → compare passcode (generic 401 on failure, counting failures on an existing credential) → check `user_type`/`status` (403) → provision or refresh the credential, reset failures, issue a token.
- **Lockout:** 5 consecutive failures set `locked_until` = now + 15 min (423 with `Retry-After`).
- **Tokens:** `WebCustomerCredential::createToken('web-customer', ['customer'], now()+TTL)`, default TTL 7 days.
- **Enrollment:** OTP verified → single-use 64-character verification token (stored as SHA-256) → in one DB transaction under a per-MSISDN cache lock: re-check MSISDN uniqueness (409), create one `customers` row (`user_type=customer`, `status=active`, `passcode=pin`, names, optional gender and date of birth), create the credential, consume the challenge.
- **PIN change:** current PIN checked against `customers.passcode` (wrong PIN gives 422 and counts toward lockout) → one transaction updates `customers.passcode` and `web_pin_hash`, clears lockout and deletes every token of that credential.
- **PIN reset:** OTP verified → one transaction updates both representations, clears lockout, deletes the credential's tokens and consumes the challenge. A credential is created only after successful OTP verification.
- **PIN format:** login accepts 4–8 digits. New PINs accept 4–5 digits (configurable) so they remain usable by App/USSD.
- **Responses:** `{success, data, message, meta}`; errors add `code` (and `errors` for 422). Passcodes, hashes, OTPs and token hashes are never returned. The plain token is returned once, at login or enrollment.

## 8. OTP design

- Stored in `web_customer_otp_challenges` with `code_hash = Hash::make(code)`, a 10-minute expiry, `max_attempts = 5`, `verified_at`, `consumed_at`, `verification_token_hash`, `request_ip`.
- Purposes `enroll` and `pin_reset` never share a challenge.
- Issuing a new code supersedes open codes for the same number and purpose.
- Wrong attempts are committed before the error is returned, so a rollback cannot bypass the limit. Once exhausted, the challenge returns 429 even for the correct code.
- 60-second per-number cooldown applied whether or not the number is registered. Requests for registered (enroll) or unknown (reset) numbers return the same generic 200 and send nothing.
- Delivery goes through `WebOtpDelivery`. The only built-in adapter, `UnavailableWebOtpDelivery`, fails closed with **503 `OTP_DELIVERY_UNAVAILABLE`**, checked before any lookup so the 503 reveals nothing about the number. `SmsService` and the legacy OTP tables are not used. Delivery errors log only the purpose and exception class.

## 9. Test results

| Run | Result |
|---|---|
| `phpunit tests/Feature/WebCustomerAuthTest.php` | **32 tests, 246 assertions, all passed** |
| Full suite `phpunit` | **1828 tests, 11536 assertions, all passed** (2 min 15 s) |
| After Staging schema reconciliation: Stage 34 file | **38 tests, 301 assertions, all passed** |
| After Staging schema reconciliation: full suite | **1834 tests, 11591 assertions, all passed** (3 min 30 s) |
| `php -l` on all new/modified PHP files | No syntax errors |
| `pint --test` on new files | One remaining flag, `nullable_type_declaration_for_default_null_value` on `?array $x = null`. The existing `app/Http/Responses/RestApi.php` has the same flag, and removing `?` relies on implicit nullable types, which PHP 8.4+ deprecates. Kept as-is |

Tests use in-memory SQLite, a fake in-process OTP channel, and `Http::fake()` with `Http::assertNothingSent()` after every test. No real database, SMS or MoMo was used.

Coverage map:

| Requirement | Test(s) |
|---|---|
| Existing customer Web login | `test_existing_customer_signs_in_with_the_current_legacy_passcode`, `test_five_digit_legacy_passcode_and_stored_msisdn_variants_are_supported` |
| Automatic credential provisioning | `test_first_web_login_provisions_the_credential_without_a_second_customer` |
| Current passcode validation / hash refresh | `test_stale_web_hash_is_refreshed_from_the_current_passcode` |
| Stale Web hash rejection | `test_old_web_hash_cannot_authenticate_after_passcode_changes_elsewhere` |
| Generic failures / validation | `test_wrong_pin_and_unknown_number_return_the_same_generic_failure`, `test_malformed_login_is_rejected_with_validation_errors` |
| Web customer creation (one row, legacy compatible) | `test_enrollment_creates_exactly_one_customer_and_a_legacy_compatible_credential` |
| Duplicate MSISDN | `test_duplicate_msisdn_is_rejected_at_completion`, `test_enrollment_request_for_a_registered_number_is_generic_and_sends_nothing` |
| OTP verification required | `test_enrollment_cannot_complete_without_a_verified_otp`, `test_otp_is_stored_hashed_and_never_returned` |
| OTP expiry | `test_expired_otp_is_rejected` |
| OTP attempt limit | `test_otp_attempt_limit_is_enforced` |
| OTP reuse prevention | `test_otp_and_verification_token_cannot_be_reused` |
| OTP purpose separation | `test_otp_purposes_are_separated` |
| Fail closed without provider | `test_otp_requests_fail_closed_when_no_provider_is_configured` |
| PIN change | `test_pin_change_requires_the_current_passcode`, `test_pin_change_updates_both_representations_and_revokes_web_tokens` |
| PIN reset | `test_pin_reset_requires_a_valid_otp`, `test_pin_reset_updates_both_representations_unlocks_and_revokes_web_tokens`, `test_pin_reset_request_for_an_unknown_number_is_generic_and_sends_nothing` |
| Token revocation / logout | PIN change and reset tests, `test_me_and_logout_use_the_web_token` |
| Inactive customers | `test_inactive_customer_cannot_sign_in`, `test_middleware_rejects_tokens_once_the_customer_or_credential_is_inactive` |
| Non-customer user type | `test_non_customer_user_type_cannot_sign_in` |
| Locked credentials | `test_locked_credential_cannot_sign_in_even_with_the_correct_pin`, `test_repeated_wrong_pins_lock_the_credential` |
| Invalid Web tokens | `test_middleware_rejects_missing_invalid_and_expired_tokens` |
| Non-Web tokenables rejected | `test_middleware_rejects_non_web_customer_tokenables` |
| Staff Sanctum isolation | `test_staff_sanctum_tokens_are_unaffected_and_web_tokens_cannot_reach_staff_routes` |
| Protected routes not overridden by default | `test_route_registration_refuses_to_override_existing_routes_by_default` |

## 10. Protected-file hash verification

The eight tracked protected files show no changes in `git status` against `8efb2ea`. `.env` is untracked and was never opened for writing. SHA-256 after implementation:

| File | SHA-256 |
|---|---|
| `app/Models/Customer.php` | `a58ec8237ad398330bd9c4c4f7881838775222f473dd558a9cf7bea294ec0699` |
| `app/Models/User.php` | `e1cdd9c8ec1adf2f7c557f13ba817aa97aa99b2462fbceb5d3614ad2207499ef` |
| `app/Http/Controllers/Api/V1/CustomerVoucherController.php` | `e813a4fcc02592f25108731d05f73e96551c13566e0b71a209041b1e3ff0a775` |
| `app/Http/Middleware/OptionalAuth.php` | `94071b71dd49f5cefa5c63e81e45403238ef05b6e418580b10adf934faa244bb` |
| `app/Services/SmsService.php` | `27faabfeb61707ec4fe9af2eccef453e5a39e9629dd731dc07b44c1ee5543880` |
| `routes/api.php` | `054d89ca11aabcfd11444c481dda6ade059bffd0e3fbfab7598e360bcab7d9f7` |
| `config/auth.php` | `6d11bef8b5807fc488830b438b74e20d8eab3537b6fa3c3b9855229c0df91a8a` |
| `config/sanctum.php` | `e5a19eff28c63b34b2744b1a7847bb6cc13310dbeb12609713c7cbd1b27341e6` |
| `.env` | `be63e8b41e5a0e8cdd39a8c5549979c403833d934c22440b7ebe88c01acaecad` |

Pre-implementation hashes were not captured separately; for tracked files, the unchanged git status against the base commit is the equivalent proof.

## 11. Database integrity verification

- No migration was created or run. No command wrote to the local MySQL database. The only database access outside tests was a read-only `Schema::hasColumn` / `hasTable` check.
- All tests ran against in-memory SQLite created and discarded per test.
- Staging was not accessed, so Staging customer counts, duplicate-MSISDN counts and `personal_access_tokens` state are unaffected by this work. They must be captured during the Staging promotion.

## 12. Items to reconcile against Staging before promotion

1. **Table columns.** The models assume:
   - `web_customer_credentials`: `customer_id` (unique), `msisdn`, `web_pin_hash`, `status`, `failed_attempts`, `locked_until`, `last_login_at`, `pin_changed_at`, timestamps.
   - `web_customer_otp_challenges`: `customer_id`, `msisdn`, `purpose`, `code_hash`, `attempts`, `max_attempts`, `expires_at`, `verified_at`, `verification_token_hash`, `consumed_at`, `request_ip`, timestamps.

   Any difference in the Staging migrations must be adjusted in the two models and the two services before promotion.
2. **`customers.passcode` type.** If it is an integer column, a PIN with a leading zero (for example `0123`) would not round-trip.
3. **Stored MSISDN format.** Lookups match `+2420…`, `2420…` and `0…`. New customers are stored as E.164 unless `WEB_CUSTOMER_MSISDN_STORAGE` is set to `digits` or `national` to match legacy rows.
4. **Route collisions on Staging.** Check that no existing Staging route owns the nine paths. If one does, the provider refuses to register; it must not be forced with the override flag without review.
5. **Required customer columns.** Only `msisdn`, `passcode`, `first_name`, `last_name`, `status`, `user_type` and optional `gender`/`date_of_birth` are written. Confirm Staging has no other NOT NULL columns without defaults (for example `registration_date`).
6. **Web OTP provider.** None is configured, so enrollment and PIN recovery return 503 until an approved adapter is implemented and bound.
7. **Flutter Web contract.** The Web client currently calls Development's `otp/request`, `otp/verify` and `register`. The Stage 34 contract (`enroll/*`, `pin/forgot/request`, `pin/reset` with `otp`) needs a matching client change.

## 13. Rollback procedure

1. Remove the line `App\Providers\WebCustomerAuthServiceProvider::class,` from `config/app.php`. Alternatively, set `WEB_CUSTOMER_AUTH_ENABLED=false`, which is the default.
2. Delete the NEW files listed in section 3.
3. Run `php artisan config:clear` and `php artisan route:clear` (or rebuild the caches).
4. No database rollback is needed: Stage 34 adds no migrations. Issued Web tokens can be removed with `DELETE FROM personal_access_tokens WHERE tokenable_type = 'App\\Models\\WebCustomerCredential'`. Staff and customer tokens are unaffected.

## 14. Status

- Production deployment: **not deployed**.
- Commit: **not committed** (per instruction).
- Merge readiness: code and tests are complete locally. Promotion requires the Staging reconciliation in section 12 and a Web OTP provider decision.
