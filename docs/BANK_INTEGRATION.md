# Reviewed KreaBank integration

KreaEats 1.20.0 provides `KreaEatsBankIntegration` for KreaBank 1.21.0's optional,
reviewed Uber clearing-account settlements. It creates no bank movement or invoice
payment. Native financial execution and bank-statement reconciliation belong to
KreaBank; immutable reports and audited associations remain owned by KreaEats.

## API

Construct with the existing native database connection, current internal user and
current company. Module enablement, active user, native document/bank read rights
and direct ownership are independently rechecked.

- `stores()` lists current-company restaurants.
- `findPayouts(receivingAccountId, netCents, bookingDate)` returns bounded, complete
  active payouts with exact positive net EUR cents and receipt date within the
  existing payout-day-through-seven-day window. Ambiguity remains manual.
- `payout(settlementId, lock=false)` returns settlement, store, supplier, batch,
  source identities, summary, date window, all retained links, eligibility/reason
  and `snapshot_hash`. Large evidence/mapping JSON and historical link text are
  represented by byte-exact digests; raw payloads remain in storage. Source totals and versioned payment-profile provenance must
  remain valid; fragmented/superseded sources and any previous bank association,
  including a removed link, are ineligible.
- `associate(settlementId, nativeBankId, expectedSnapshotHash)` requires a native
  caller-owned transaction and current reconcile permission. It rechecks the locked
  snapshot and exact target ownership, amount, date and remaining capacity, then
  delegates to `KreaEatsService::allocate()` with a deterministic request key.

The caller must authenticate the displayed bank source and complete native
transfer, acquire the agreed financial locks before store/payout locks, and roll
back the entire outer transaction on **any** exception. The wrapper verifies native
transaction nesting; it must never commit the caller's transfer independently.
Generic existing transfer labels may be explicitly reviewed; a label substring
does not authorize unattended association.

The existing unattended worker and automatic bank matcher are unchanged. This API
does not broaden their matching or payment authority. Ordinary bank Undo can retain
a valid KreaEats association while resetting statement reconciliation; the two
statuses must remain separate.

## Validation and deployment

`php tests/bankintegration.php` exercises synthetic source/ownership/permission and
native nested-transaction contracts without a database connection. KreaBank's
guarded `test/test_uber_settlement_database.php` adds actual native transfer,
association and rollback checks only on its disposable port 33317 fixture.

Deploy this class before enabling the compatible KreaBank source. No migration,
worker restart, mapping save, native payment or bank reconciliation is performed
by deployment. KreaBank stores its own explicit per-company clearing mappings.
Back up source before deployment and preserve reports, links, audits and native
financial records during rollback.
