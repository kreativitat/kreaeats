# KreaEats

Native Dolibarr settlement reconciliation under **Billing**, using `mainmenu=billing&leftmenu=`. Version 1.3.2 requires PHP 8.1+, Dolibarr 23+, customer invoices, supplier invoices and banking. Module ID 156570 is within the registered Kreativität Works range 156550-156599; check installation-specific collisions before deployment. The native module family is Kreativität Works. English and Portuguese (Portugal) translations are provided. Configuration is available through the native module settings, separately from the reconciliation navigation.

## Workflow

1. Configure verified Uber restaurant UUIDs, current-company receiving bank accounts and existing Uber suppliers permitted by native third-party sharing. Brand names are not legal ownership evidence.
2. Read completed PAYMENT_DETAILS_REPORT sections from the existing Uber connector. Explicitly map order ID, payout reference, gross sales including tax, fees including tax, adjustments and net payout columns; confirm the source preview.
3. Review the visual sales → supplier invoices → bank receipt chain. Allocate existing records, optionally per order, with a reason. Missing payout references remain awaiting settlement. Differences remain visible; a written explanation cannot replace missing evidence.
4. Changed linked documents become stale. Unlink and review them again. Allocations do not create payments, pay supplier invoices, change bank reconciliation flags or post accounting entries.

## Optional ZoneSoft reference

Upgrade DoliZSynch to 1.37.0 and run its native activation migration. New invoice imports preserve generic `movimentospropriedades` evidence in `facture_extrafields.zs_sale_properties`, without replacing `ref_client`. In KreaEats settings, choose the Uber property from the active DoliZSynch dictionary for the current `ZS_API_STORE`. No property ID or description is hardcoded. Code matching requires active DoliZSynch, an explicit selection and matching source-store evidence. Otherwise use reviewed grouped allocations. Existing invoices are not automatically backfilled; no historical reimport is performed.

## Connector configuration

Set the PHP environment variable or entity-scoped Dolibarr constant `KREAEATS_CONFIG_FILE` to a mode-0600 JSON file outside the Dolibarr document root, readable by the PHP service. Its keys are explicit Dolibarr entity IDs; each value contains `url` (HTTPS connector base URL, without `/api/v1`) and `token` (the existing reporting bearer credential). Never put secrets in source, public settings or logs. TLS verification is mandatory. An optional integer `loopback_port` between 1024 and 65535 connects through an SSH tunnel on 127.0.0.1 while retaining the configured HTTPS hostname and its certificate verification. The connector owns OAuth and report collection; Dolibarr never accesses the NAS database directly or depends on OpenClaw for reconciliation.

## Installation and migration

Back up files/database and validate on staging first. Activate KreaEats through native module setup to load `sql/llx_kreaeats.sql`: five entity-scoped InnoDB tables, integer cents, immutable imports, links and audit history. Activation replaces this module's prior menu entries inside the native activation transaction. Grant the three module rights explicitly; native invoice, supplier-invoice and bank read rights are also required. External users are denied. Disabling the module preserves evidence tables.

DoliZSynch activation creates the shared optional extrafield definition with the native ExtraFields API; values inherit each invoice's entity. Repeated migration is safe. An existing incompatible field definition fails activation. MariaDB DDL is not transactional: back up before activation and retry the idempotent migration after addressing any failure.

## Current limits and acceptance

Local acceptance: PHP 8.1 / MariaDB 10.6 isolated tables; 63 checks cover money, entity/permission restrictions, migration replay, source-property selection, import replay, overlaps, stale documents, allocation limits and native-record preservation. Thirteen connector contract checks cover store ownership, paginated strings and changing report evidence without network calls. DoliZSynch has 16 generic-property checks, 115 precision assertions, datetime and pagination regressions. The interactive `docs/preview.html` uses fictional data and the actual financial-card renderer.

Production setup on erp.example.com: native activation and schema migration completed for Entity 1 (1), Entity 2 (2), Entity 3 (5) and Entity 4 (11), with Dolibarr 24.0.1 / PHP 8.1.34. Separate reporting credentials and authenticated HTTPS transport were verified for each entity. The production setup page was checked in an authenticated browser. Entity 1/Entity 2/Entity 3 use the verified CODIGO UBER property selected from their dictionaries; Entity 4 has no eligible Uber property and code matching remains disabled.

The import page distinguishes missing restaurant mappings, disabled report collection and an empty payment-report list. Load reports lists previously collected reports; it does not request a new Uber export. Existing completed reports remain importable even if new report collection is disabled.

**NOT READY FOR LIVE IMPORTS:** the connector has no approved Uber scopes and reporting remains disabled. Entity 2 and Entity 3 have user-verified restaurant mappings with their own live CO_Sant receiving accounts. Entity 1/Entity 4 remain unmapped pending clarification because the user supplied the same UUID for both. No settlement reports have been imported. A real Portuguese Uber payment report, its column meanings and a populated real ZoneSoft Uber-property payload still require verification. Existing invoices are not backfilled.

The first release accepts EUR and reviewed allocations to positive normal validated invoices and incoming bank records. Refund rows remain visible but credit-note/refund allocation is not implemented. Imports reject overlapping restaurant date ranges and payouts already imported in another report; split/revised reports require a future correction workflow. One source column is mapped per financial total, decimal separator is explicit, thousands separators are rejected, and sections are limited to 10,000 rows. Never label a settlement-level match as proof every individual order matched.

## License

GPL-3.0-or-later. Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>. Third-party notices are retained.
