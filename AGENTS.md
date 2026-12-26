# KreaEats maintainer instructions

**GitHub privacy** — Never publish private or sensitive information in public GitHub repositories, issues, pull requests or releases. Verify the destination and visibility. Review every outgoing commit, including metadata and files deleted later, plus logs, screenshots and artifacts. Keep secrets out of Git. Use synthetic or sanitized examples. If in doubt, stop publication and report privately without quoting the data. Privacy takes priority over synchronization.

- `KreaEatsBankIntegration` exposes owned, exact payout snapshots to reviewed
  KreaBank settlements. Bank association delegates to the existing service only
  inside a caller-owned native transaction; any error must abort that outer
  transaction. Preserve all historical associations and keep native financial
  execution in KreaBank. See `docs/BANK_INTEGRATION.md`; the pure contract suite is
  `php tests/bankintegration.php`.

- Dolibarr reconciliation module, PHP 8.1+, Dolibarr 23+; preserve native permissions, Multicompany ownership, current-company scope and integer-cent arithmetic. Current source roots are `class/`, `lib/`, page controllers and `scripts/`.
- The connector repository `kreativitat/ubereats-connector` owns OAuth, signed provider callbacks, raw reports and the separate Compose worker. This module owns immutable imported evidence and audited associations. KreaFlow owns POS property extraction under `custom/kreaflow`; technical `dolizsynch` identifiers remain compatible.
- `scripts/automation.php` is CLI-only and accepts only configured entities through a dedicated forced-command SSH key. Recheck company-specific non-admin service users and native read/evidence permissions on each invocation. Never create native payments or mark invoices paid during report recovery.
- Private `connector.json` and `automation.json` live outside the web root with mode 0600. Keep credentials, source CSVs, deployment backups and runtime status outside Git. Preserve source hashes and reviewed, removed, overlapping or ambiguous evidence.
- Validation: `php tests/automation.php`, `php tests/connector.php`, `php tests/payment.php`, `php tests/sync.php`, `php tests/ui.php`, `php tests/matchsources.php`, `php tests/periods.php`; lint changed PHP. `KREAEATS_TEST_LOCAL=1 php tests/run.php` requires a disposable MariaDB installation reachable as `database`, native Dolibarr extrafields metadata and KreaFlow source. It creates random test-table prefixes; never run against production or alter its database guard.
- The local test-mac checkout is test-only. Do not enable automatic collection or native jobs there. Production activation runs the worker on the established production Mac mini and uses the existing private tunnel.
- Historical imports retain original order dates and anonymous adjustment row multiplicity. Allow payout continuation only across disjoint exports with distinct events and no reviewed or bank/fee-associated source; never merge or overwrite retained evidence. Bank/fee automation must reject fragmented payouts.
- Before runtime changes, back up affected files and evidence, verify deployed hashes, preserve service permissions, then verify four-company cycle results, report coverage and duplicate-free readback. Source push is separate from deployment; rollback stops only this worker and restores the affected runtime files without deleting evidence.
- Work on verified GitHub `main`; stage only task-related changes. Track sanitized maintainer instructions, changelog and reproducibility documentation. Preserve existing GPL-3.0-or-later licensing and upstream notices.

- Candidate discovery must never lock invoice ranges. Lock only exact selected targets and POS timestamps during allocation, preserving snapshot/capacity checks. See docs/invoice-import-locks.md and the two-connection lock regression.

- [KreaMCP API](docs/KREAMCP.md) uses exact active settlement/source identities. Load the dispute table before imports. Preserve its append-only history and report protection. No provider submission, raw reports or signed URLs. The guarded database suite includes `tests/orders.php`.
