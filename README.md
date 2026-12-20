# KreaEats

A current-company Uber Eats reconciliation workspace under **Billing → KreaEats**, in the **Kreativität Works** module family (ID 156570). Version **1.21.0**, PHP 8.1+, Dolibarr 23+; tested with Dolibarr 24.

## Daily use

1. Open **Uber data**, choose a period (preferably a complete Monday–Sunday week), and select **Update Uber data**. The connector requests the export from Uber. If it is still being prepared, **Check availability** collects and imports it when ready.
2. Open **Reconciliation**. The overview shows reported sales after discounts, Uber charges, expected payouts and linked bank receipts. Period filters include complete payout groups whose report dates overlap the selection.
3. Open a payout. Match the existing sales invoices, Uber supplier invoices and bank receipts using the three cards. Candidate searches have date/reference filters, pagination, prefilled remaining amounts and exact-amount ordering. Same amounts require identity confirmation; nothing is automatically associated.
4. Use **Orders and adjustments** for individual-order matching. A configured DoliZSynch property improves identification; it is optional. Review notes record explanations. Original source entries and history remain available in disclosures.

Associations record reconciliation evidence. They never create payments, mark invoices paid, alter native bank reconciliation flags or post accounting entries. A grouped sales allocation is not proof that every order was matched individually.

Optional KreaBank 1.21.0 integration connects a reviewed payout to the receiving
bank leg of a native clearing-account transfer. `KreaEatsBankIntegration` supplies
exact immutable payout snapshots and delegates association to the existing
service within KreaBank's outer transaction. KreaBank owns transfer execution and
bank reconciliation; KreaEats continues to own evidence associations. See
[the bank integration contract](docs/BANK_INTEGRATION.md).

## Payment interpretation

The versioned EUR profile recognizes the verified Uber payment-detail headers automatically. It combines the marketplace commission, promotion redemption fee and its VAT into charges; marketing contributions and other payments remain separate adjustments. All arithmetic uses integer cents. Unknown schemas, currencies, store ownership or invalid numeric fields fail closed. Residual differences remain visible; they are never used as balancing adjustments. Nonstandard other payments require a review note for a fully matched payout.

The optional `Financing Payments` column requires an explicit zero on every row. Blank, malformed or nonzero amounts block the entire import. Original strings remain in evidence and zero formatting cannot distinguish duplicate orders.

Empty completed exports are persisted as verified empty periods. Missing payout references mean awaiting settlement, not overdue. Signed refunds remain visible and flagged for investigation; matching negative credit-note/refund documents is not implemented.

## Report revisions and integrity

Import replay is idempotent. A newer complete export may replace unreviewed exports whose periods it fully covers. Previous batches and source entries are retained; `kreaeats_batch.superseded_by` identifies their replacement. Existing active associations, review notes or dispute records block replacement. Partial overlaps and the same payout split across disjoint reports are rejected with a review message. Prefer full weekly exports and refresh the same period, rather than importing partial days separately.

User-requested refreshes reuse a deterministic request key within the same day. Uncertain requests are not blindly replayed. The optional Compose worker provides unattended collection; the web interface does not install a schedule. Reports are limited to 30 days, one verified payment section and 10,000 rows.

## Setup and optional ZoneSoft references

Configure each current-company restaurant, receiving bank account and Uber supplier in native module settings. The workspace exposes only that company's restaurants; it has no redundant selector when there is one.

DoliZSynch 1.37.0+ preserves generic sale-property evidence in `facture_extrafields.zs_sale_properties`. Select the appropriate property from its active dictionary in KreaEats settings. No property ID or name is hardcoded. Inactive DoliZSynch, an unselected property or missing historical values disable code matching; grouped review remains available. Existing POS imports are not automatically backfilled.

Set the PHP environment variable or entity-scoped constant `KREAEATS_CONFIG_FILE` to a mode-0600 JSON file outside the web root. Each entity has its own HTTPS connector URL and reporting token. An optional `loopback_port` supports an existing private SSH tunnel without disabling TLS certificate/hostname verification. Secrets are never exposed in settings, source or logs. The connector owns OAuth, report requests, callbacks and downloads; the module never reads the connector database directly.

Historical payment exports retain provider row positions, raw strings and hashes. Legacy anonymous adjustments may omit currency only when the same store-owned export explicitly contains EUR rows; missing currency on an order is rejected. The optional blank marketing value observed on refunds is accepted only when the other explicit components balance a negative refund. Other unexplained residuals remain visible for investigation. Identical anonymous fee lines are retained individually; identical orders are rejected.

An export period describes financial activity and can include an earlier original order date. Disjoint exports can contain distinct movements for the same payout. These remain separate source batches, preserving existing sale links. Repeated order events, reviewed payouts and payouts with bank/fee associations block continuation. Automatic bank and supplier-invoice matching requires one complete payout source and therefore rejects split payouts.

## KreaMCP

The [company-scoped REST contract](docs/KREAMCP.md) exposes sales, refund and adjustment evidence, linked invoices and confirmed local dispute history. Apply the additive dispute table before enabling the companion tools. Disputes are submitted separately in Uber Eats Manager.

## Installation and upgrade

Back up runtime files and all existing module tables. Native activation loads `sql/llx_kreaeats.sql` and runs the idempotent `KreaEatsUpgrade::run()` migration. Version 1.4.0 adds only `kreaeats_batch.superseded_by` (default zero). MariaDB DDL is not transactional; the migration can be safely rerun. Existing evidence remains active. Native customer/supplier invoices and bank records are unchanged.

All six module tables are entity-scoped. Bank entries inherit ownership through the configured bank account; invoice properties inherit the invoice entity. Shared suppliers use the native Multicompany rules, while invoices remain current-company. External users are denied. Module read/import/reconcile rights and native invoice/bank read permissions are enforced. POST actions require native CSRF tokens. Allocation transactions retain target locks, immutable snapshots, source-row limits, capacity checks and idempotency keys.

## Validation

Run `tests/run.php` with `KREAEATS_TEST_LOCAL=1` inside the local Dolibarr container for isolated database integration tests. Run `tests/payment.php`, `tests/connector.php`, `tests/sync.php` and `tests/ui.php` for payment, transport, synchronization and rendered-controller checks. Never run the disposable database tests against production. The UI test can render synthetic acceptance views to a private local artifact using the actual workspace renderer. Fixtures and maintainer artifacts are never deployed.

## License

GPL-3.0-or-later. Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>. Required third-party notices are retained.

## Unattended processing

Version 1.16.0 provides `scripts/automation.php`, a CLI-only entry point for `run <entity>` through a forced-command SSH key. A Docker Compose worker calls each configured company every five minutes after the previous cycle finishes. Uber API requests and signed report-ready callbacks remain in the connector; the worker collects completed exports and imports them through the same transactional services as the UI.

Keep `automation.json` in the sibling private `kreaeats` directory, mode 0600. It contains `start_date` and an `entities` map whose values each contain the company-specific non-admin `user_id`. Service users need KreaEats read/import/reconcile and native customer/supplier invoice, bank and all-customer read permissions. They need no native financial write permissions. Company identity and permissions are rechecked on every invocation.

Matching reuses only compact immutable source facts within a service invocation, after checking active current-company payout identities and source hashes. Imports and replacements invalidate that projection. Candidate ownership, availability and operator associations are read afresh; strict duplicate-order competition spans the entire company. Approximate clock comparisons retain adjacent dates for midnight matches.

New requests cover missing history up to the most recent complete Sunday after a three-day grace period. Existing report requests are collected first. Reviewed coverage, changed source hashes, ambiguous matches and unsupported refunds remain protected. Late native invoices and receipts are rechecked across retained evidence on every cycle. Status files expose pending work, preserved split-payout `reviews` and operational `errors` separately. A review keeps the company in `attention`; `operational_ok` and worker health describe execution rather than reconciliation completeness. Reconciliation associates existing documents and never creates payments or marks invoices paid.
