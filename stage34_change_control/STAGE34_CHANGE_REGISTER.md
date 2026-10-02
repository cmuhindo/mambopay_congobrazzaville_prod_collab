# MamboPay Stage 34 — Web Customer Authentication

## Purpose

Stage 34 introduces an isolated Web Customer Authentication layer for
MamboPay Web.

The implementation is additive and must not replace, rewrite, or alter
the existing production-critical customer identity, legacy passcode,
Android/iOS, USSD, SMS, eVoucher, Mobile Money, or administration
authentication architecture.

---

## Source-Control Boundary

### Integration branch

`staging-mambopay-web-integration`

### Production/main branch

`main`

Stage 34 implementation work belongs exclusively to the integration branch.

No direct development work is permitted on `main`.

No blind merge into `main` is permitted.

---

## Stage 34 Baseline

Baseline commit:

`7239c09a16c707502f8d2be725615ec04f28df32`

At the beginning of Stage 34:

- staging integration branch existed
- remote integration branch existed
- local and remote integration branches pointed to the same commit
- `main` pointed to the same baseline commit
- working tree was clean

Therefore all subsequent changes can be reviewed against this baseline.

---

## Protected Production-Critical Components

The following components are protected unless a future stage explicitly
documents and approves a required change:

- `App\Models\Customer`
- `customers` table
- `customers.passcode`
- `app/Http/Controllers/Api/V1/CustomerVoucherController.php`
- legacy customer login
- legacy OTP/verification flow
- `SmsService`
- USSD routes and dispatcher
- Android/iOS authentication flow
- `customer_vouchers`
- MTN MoMo collection/settlement
- voucher issuance
- voucher redemption
- voucher cancellation/refund
- existing `User` authentication
- existing `auth:sanctum` authentication group
- existing admin authentication
- production configuration/secrets

---

## Approved Web Authentication Architecture

The Web authentication layer is additive.

The existing `customers` record remains the authoritative customer identity.

The existing legacy `customers.passcode` remains unchanged.

The Web customer credential is a separate credential.

The planned Web credential model is:

`App\Models\WebCustomerCredential`

The planned Web credential table is:

`web_customer_credentials`

The Web credential references the existing customer identity.

Web enrollment must not create a second customer identity.

Web enrollment must not modify the authoritative customer MSISDN.

Web enrollment must not copy, rename, hash, replace, delete, or otherwise
repurpose the legacy `customers.passcode`.

---

## Planned Components

### New

- `web_customer_credentials`
- `App\Models\WebCustomerCredential`
- dedicated Web authentication services
- dedicated Web enrollment mechanism
- dedicated Web OTP challenge mechanism
- dedicated Web authentication middleware/guard path
- Web customer authentication routes
- Web customer authentication tests

### Existing Components That Must Remain Independent

- legacy customer login
- legacy passcode
- legacy OTP/verification
- Android/iOS authentication
- USSD customer operations
- SMS infrastructure
- existing User authentication
- existing Sanctum staff/admin authentication
- eVoucher lifecycle
- Mobile Money lifecycle

---

## Stage 34 Implementation Sequence

1. Web credential database/model foundation
2. Web OTP challenge foundation
3. Web enrollment flow
4. Web login
5. Web customer `/me`
6. Web logout/token revocation
7. Web PIN lockout
8. Web PIN recovery/reset
9. authentication middleware/guard integration
10. automated authentication tests
11. Staging HTTP verification
12. regression verification of protected legacy flows
13. final Stage 34 change manifest
14. merge review

No later step may be skipped merely to accelerate integration.

---

## Change Classification

Every Stage 34 change must be classified as one of:

### NEW

A new Web authentication file, migration, model, service, route,
middleware, test, or documentation artifact.

### MODIFIED

An existing file deliberately changed.

Any MODIFIED classification requires a documented reason and explicit
review because existing production-critical files are protected.

### PROTECTED

An existing production-critical file/component confirmed unchanged.

### REMOVED

A file/component deliberately removed.

REMOVED changes require explicit approval and rollback documentation.

---

## Required Change Record

Every implementation prompt must record:

- Stage
- Prompt
- Date/time
- branch
- baseline/current commit
- objective
- files added
- files modified
- database changes
- routes added
- middleware/auth changes
- tests executed
- test results
- protected components verified
- rollback procedure
- merge readiness

---

## Database Safety

Existing customer and voucher tables must not be modified merely to
introduce Web authentication.

The Web credential must have independent storage.

The existing legacy customer credential remains authoritative for the
legacy mobile/USSD application.

No Web-only credential operation may change the legacy passcode.

---

## Authentication Safety

Existing User/Sanctum authentication must remain operational.

The Web authentication plane must not require rewriting the existing
staff/admin authentication architecture.

Web authentication must be isolated from the legacy customer authentication
plane.

Web PIN security must be independent from the legacy customer passcode.

---

## Testing Requirements

Before Stage 34 can be considered merge-ready, testing must demonstrate:

1. Existing customer records remain unchanged.
2. Existing `customers.passcode` remains unchanged.
3. Existing legacy customer login remains operational.
4. Existing USSD operations remain operational.
5. Existing Android/iOS authentication remains unaffected.
6. Existing SMS infrastructure remains unaffected.
7. Existing User/admin authentication remains operational.
8. Existing Sanctum User tokens remain operational.
9. Web credentials are isolated from legacy credentials.
10. Web authentication can be rolled back independently.

---

## Rollback Principle

Stage 34 must be independently removable.

Rollback must remove only the newly introduced Web authentication
components.

Rollback must not require restoration or modification of:

- customers
- customers.passcode
- customer_vouchers
- USSD
- Android/iOS authentication
- SMS
- Mobile Money
- voucher lifecycle
- User/admin authentication

---

## Merge Policy

Stage 34 must not be merged into `main` until:

- implementation is complete
- automated tests pass
- Staging HTTP tests pass
- protected components are verified unchanged
- database changes are reviewed
- authentication routes/middleware are reviewed
- rollback is documented
- final diff is reviewed
- production-impact assessment is completed

The eventual merge must be based on the reviewed Stage 34 diff and
change register, not on an assumption that all branch changes are safe.

---

## Current Status

Stage 34 Prompt 1:
COMPLETE

Stage 34 Prompt 1A:
COMPLETE

Stage 34 Prompt 1B:
COMPLETE

Stage 34 Prompt 1C:
COMPLETE — Git protection prevented verification

Stage 34 Prompt 1D:
COMPLETE — final Git baseline verified

Stage 34 implementation:
NOT STARTED

Web credential migration:
NOT CREATED

Web credential model:
NOT CREATED

Web OTP:
NOT CREATED

Web login:
NOT CREATED

Web enrollment:
NOT CREATED

Flutter authentication integration:
NOT STARTED

Production merge:
NOT PERMITTED

---

## Baseline Protection

All Stage 34 implementation changes must be made from the clean baseline
commit:

`7239c09a16c707502f8d2be725615ec04f28df32`

Before each implementation boundary, verify that the current branch is:

`staging-mambopay-web-integration`

and that the implementation is not occurring on `main`.


---

## Prompt 6 — Web Credential Migration Created

**Status:** CREATED — NOT EXECUTED

### New file

`database/migrations/2026_10_02_215429_create_web_customer_credentials_table.php`

### Database object planned

`web_customer_credentials`

### Planned columns

- `id`
- `customer_id`
- `web_identifier`
- `web_pin_hash`
- `status`
- `failed_login_attempts`
- `locked_until`
- `enrolled_at`
- `last_login_at`
- `created_at`
- `updated_at`

### Safety properties

- Existing `customers` table is not modified.
- Existing `customers.passcode` is not modified.
- No foreign-key constraint is added to the new `customer_id` column.
- Existing customer deletion behavior is therefore not changed by this migration.
- `web_identifier` is independent from `customers.msisdn`.
- `web_pin_hash` is the Web-only credential storage field.
- Web login failure/lock state is independent from `customers.status`.
- No customer records are created.
- No existing credentials are copied.
- No Sanctum tokens are created.
- No routes or middleware are changed.

### Execution status

The migration has **NOT** been executed.

The Staging database must remain unchanged until the migration is separately
reviewed and approved for execution.

### Rollback

The migration's `down()` method drops only:

`web_customer_credentials`

It does not modify the existing `customers` table or any existing
customer/eVoucher/MoMo tables.

## Stage 34 — Prompt 14 Correction / Implementation Boundary

### Database correction

The migration:

`database/migrations/2026_10_02_215429_create_web_customer_credentials_table.php`

was executed successfully on the staging/Testbed database using:

`sudo -u www-data php artisan migrate --path=database/migrations/2026_10_02_215429_create_web_customer_credentials_table.php --force`

Migration status:

`[60] Ran`

The resulting `web_customer_credentials` table was verified to contain zero rows.

No existing `customers` rows were modified.

### Identity decision

The authoritative customer identity remains:

`customers.id`

The authoritative existing App/USSD credential remains:

`customers.passcode`

The Web authentication credential is additive and isolated.

The Web implementation must NOT:

- rename customers.passcode
- hash customers.passcode in place
- delete customers.passcode
- replace customers.passcode
- copy customers.passcode into web_pin_hash
- modify Customer model authentication behavior
- modify legacy App/USSD login
- modify legacy OTP implementation
- modify CustomerVoucherController
- modify SMS service
- modify MoMo/payment/voucher lifecycle

### Cross-channel identity

Web enrollment attaches to an existing `customers.id`.

Web enrollment must never create a second customer record for an existing MSISDN.

The Web layer authenticates the same underlying customer identity but maintains its own Web credential representation.

### Stage 34 implementation boundary

All new Web authentication components are ADDITIVE.

Protected production-critical components remain unchanged.

Any future modification of the legacy App/USSD credential itself requires a separate forensic audit and explicit change-control decision.


## Stage 34 Recovery Checkpoint — 2026-10-03

The interrupted Web authentication implementation was removed after review. Protected files remain unchanged. The migrations `2026_10_02_215429_create_web_customer_credentials_table` and `2026_10_03_000001_create_web_customer_otp_challenges_table` are already applied and both tables contain zero rows. Correct Web authentication implementation has not yet been installed.
