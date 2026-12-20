## [1.21.1] - 2026-12-20

### Fixed
- Keep the existing invoice-only production access to sales and refunds reproducible on a fresh install. Enforce bank access for receipt actions, links, history and account setup. Skip bank matching for imports without bank rights. Keep prior evidence and stale-target protection intact.

## [1.21.0] - 2026-12-20

### Added
- Expose current-company sales, refunds, independent adjustments and scoped invoice lines through the protected KreaEats API. Track reviewed dispute revisions locally and preserve their source reports. Load the new dispute table before resuming imports. See [the KreaMCP contract](docs/KREAMCP.md).

### Fixed
- Accept the optional Uber `Financing Payments` column only when every amount is explicitly zero. Preserve raw evidence, payout totals and duplicate detection.
- Keep automatic candidate discovery nonlocking so reconciliation cannot block new invoice imports; retain exact selected-record locks and changed-target checks.

## [1.20.0] - 2026-11-18

### Added
- Keep reviewed snapshots compact by hashing original source and historical payloads while retaining exact change detection.
- Expose reviewed bank integration snapshots for complete company-owned payouts, preserving source hashes, supplier ownership, review notes and every retained association.
- Delegate exact bank association to the existing service inside the caller's native transaction. Reject changed, fragmented, superseded or previously bank-associated payouts; preserve invoice/payment and worker behavior.

## [1.19.8] - 2026-11-07

### Fixed
- Stream one payout at a time when constructing the movement-period index, preserving company ownership, date ordering and bank totals without buffering the complete historical CSV evidence in PHP memory.
- Retain only computed period/economic facts in the reusable index and cover large-history pagination and memory bounds.
- Mark sales plans for review when their ready total exceeds the remaining payout gross after refunds, rather than offering a bulk action that must roll back. Preserve all allocation caps and original amounts.

## [1.19.7] - 2026-11-07

### Fixed
- Reuse compact immutable report evidence while rechecking active company source identities before every matching plan; invalidate after imports/replacements and reject a source change during collection.
- Restrict approximate-match competition to dates reachable by the existing 90-minute rule, retaining adjacent-day midnight competition and company-wide strict order-code duplicate checks.
- Keep candidate permissions, fresh association/availability checks, matching decisions, memory bounds and worker deadlines unchanged.

## [1.19.6] - 2026-11-07

### Fixed
- Import historical adjustment rows with blank currency only within a verified store export containing explicit EUR evidence; keep unexplained source differences visible.
- Accept the observed empty optional marketing field only on balanced negative refunds, retaining the original value, and preserve repeated anonymous fee movements without deduplicating sales.
- Preserve earlier original order dates on late payment/refund activity instead of rejecting the whole export.
- Import distinct movements when a payout spans disjoint exports, retaining source batches and sale associations. Reject repeated order events, reviewed payouts and existing bank/fee associations; whole-payout matching remains blocked for fragments.
- Distinguish the row limit from invalid structure and unsupported movement dates in English and European Portuguese errors.

## [1.19.5] - 2026-11-05

### Fixed
- Keep historical unknown provider outcomes in an explicit operator-review state with report/period context, without resending the uncertain request or reporting a successful import.

## [1.19.4] - 2026-11-05

### Fixed
- Preserve visible split-payout review outcomes separately from operational failures during unattended collection, without changing source coverage or weakening import protection.

## [1.19.3] - 2026-11-05

### Fixed
- Accept Uber's observed “Offers on items (excl. tax)” CSV header as an explicit alias while preserving the original source and unchanged VAT-inclusive monetary calculations. Unknown and duplicate financial fields remain rejected.

## Unreleased

### Changed
- Track the deployed CLI automation coordinator and its regression coverage for unattended report updates.
- Resolve the isolated integration test dependency from the canonical KreaFlow directory.

## [1.19.2] - 2026-10-08

### Fixed

- Resolve synchronization dependencies from custom/kreaflow so the retired custom/dolizsynch folder can be removed.

## [1.19.1] - 2026-10-07

### Fixed
- Allow invoice-authorized KreaEats users to open dashboards without bank-read permission.
- Hide bank controls and enforce native bank permissions for matching, allocation and unlink operations.

## [1.19.0] - 2026-10-03

### Fixed
- Group the weekly dashboard by Monday–Sunday movement dates across all active report fragments, instead of treating each payout or import range as a week.
- Resolve legacy single-day dashboard links to the complete calendar week and navigate in seven-day steps; label the current week with its data-through date.

### Changed
- Retain source reports and allocations separately with explicit reconciliation drilldowns; show each source contribution to the selected week without double-counting.
- Share native calendar-week calculations with KreaFlow and saved AI analysis.

## [1.18.2] - 2026-10-03

### Fixed
- Prevent weekly dashboards from exhausting PHP memory while building automatic sales suggestions over long imported histories.
- Read active source payouts one at a time and retain only matching identity, date, amount, residual and acceptance-time fields, preserving duplicate and cross-payout ambiguity checks.

## [1.18.1] - 2026-10-03

### Fixed
- Make UberEats the Billing parent menu with leftmenu=kreaeats and the latest weekly dashboard as its destination.
- Nest General period below UberEats using the native parent-menu relationship; retain the parent context on dashboard links and filters.

## [1.18.0] - 2026-10-03

### Added
- Split Billing navigation into a primary UberEats weekly entry and a separate general-period dashboard.
- Open the latest current-company imported period and provide previous/next arrows, date ranges and a latest-period shortcut.

### Changed
- Keep weekly and general navigation distinct across tabs and links; show an explicit empty state when no periods exist.

## [1.17.0] - 2026-10-03

### Added
- Show the saved weather-aware weekly AI analysis in the overview and payout dashboards, with a week picker and explicit company/week scope.
- Reuse KreaFlow reference calculations and persisted analyses, without requiring mobile permissions or duplicating LLM calls for unchanged permitted evidence.

### Security
- Gate the interface and POST route on active KreaEats, KreaFlow, AI and KreaProducts modules, configured LLM, native financial permissions, active entity and CSRF.

## [1.16.0] - 2026-10-03

### Added
- Run unattended Uber report collection, imports and repeated sales, bank and supplier-invoice evidence matching through a restricted CLI worker.
- Match supplier invoices only by unique full payout reference and exact fee total, preserving removed associations and native financial records.

### Security
- Enforce entity-specific non-administrator service accounts, native permissions, private configuration and per-company execution locks.

## [1.15.0] - 2026-10-03

### Added
- Select up to six calendar months, with a last-six-months shortcut and sequential browser requests showing per-period progress.

### Fixed
- Reuse imported coverage and request only missing dates in provider-sized blocks; preserve confirmed matches when refreshing overlapping periods.
- Keep report requests idempotent, revalidate each period against current entity-scoped coverage and retain transactional import safeguards.
- Prefer submitted dates and restaurant on POST so query-string filters cannot override a range update.

## [1.14.1] - 2026-10-03

### Changed
- Use UberEats for navigation, dashboard headers and operational help while preserving the KreaEats module identity.

## [1.14.0] - 2026-10-03

### Changed
- Apply the user-defined profit measure consistently: Uber payout minus recorded billed-product costs, without another commission or VAT deduction.
- Display a numerical estimate when costs or sales associations are incomplete, with a visible incomplete-cost label and product review details.
- Deduct billed menu costs once; exclude zero-value POS component rows from the product-cost sum. Preserve native cost priority, entity isolation and cost permissions.

## [1.13.0] - 2026-10-03

### Added
- Add a prominent sales-profit panel with margin when calculable and permission-safe links to products whose costs require review.
- Show translated weekdays on daily sales-chart labels, tooltips and accessible values; scroll longer date ranges without overlapping labels.

### Changed
- Replace the floating waterfall with aligned signed arithmetic rows and zero-based bars for sales, Uber charges, adjustments and expected payout.
- Keep incomplete costs and unmatched sales from producing a fabricated profit; expose the reasons directly on the dashboard.

## [1.12.0] - 2026-10-03

### Added
- Add general and period business dashboards with accessible sales-to-payout and native sales-trend charts, top-ten product rankings by sales value or units, and quick date/history filters.
- Derive product rankings from current-entity Uber invoices, counted once across payment/evidence links, with native product-sharing and salesperson permissions.

### Changed
- Put business results before reconciliation work, collapse automation explanations, add section navigation and place explicit document search before the ledger.
- Distinguish Uber report totals from Dolibarr invoice-date analytics; exclude zero-price menu components and credit notes from product rankings and explain data coverage.

## [1.11.0] - 2026-10-03

### Added
- Show unassociated Dolibarr Uber sales in the unified reconciliation ledger, using an entity-specific native payment-method setting and excluding invoices already linked to active payouts.
- Show commission percentages in each payout and estimate sales contribution from recorded invoice/product costs, with per-sale missing-cost details and native cost permissions.

### Changed
- Show total pages and total filtered items in payout, movement and candidate pagination, including empty results and out-of-range page handling.
- Keep unknown costs, unmatched/refunded sales and stale evidence from producing a complete profitability figure; distinguish current product estimates from historical costs.

## [1.10.0] - 2026-10-03

### Added
- Show effective marketplace commission, total fee and retained-sales percentages with the amount remaining after Uber charges on the dashboard.
- Explain the VAT-inclusive sales basis and provide a signed advertising/credit/adjustment breakdown without double-counting deductions.
- Explicitly leave business profit uncalculated when product, operating costs and VAT settlement are not verified; never treat missing costs as zero.

### Security
- Reuse the active entity and filtered payout periods, suppress rates for nonpositive sales and expose unbalanced report totals without changing financial records.

## [1.9.0] - 2026-10-03

### Changed
- Combine Uber movements and associated documents in one reconciliation table, with explicit payout-level rows for supplier invoices, bank receipts and grouped sales.
- Prioritize refunds, changed evidence and unresolved matches; support reversible column sorting before pagination on movements, payouts and document candidates.
- Open document matching only on request and replace empty result tables with responsive filters, remaining-amount context and actionable bank-search guidance.

### Security
- Preserve native permissions, entity-scoped queries, snapshot validation and protected unlink actions. Whitelist SQL sort expressions and expose per-link validity without changing financial records.

## [1.8.0] - 2026-10-03

### Added
- Show Uber's recorded refund status, signed order-error adjustment and supplied description beside affected movements, including partial chargebacks.
- Explain when the payment report has no specific refund reason and link to Uber Eats Manager with order/report lookup instructions in Portuguese and English.

## [1.7.0] - 2026-10-02

### Added
- Rank missing-code sales by amount, date and original POS time against Uber order acceptance time, with visible alternatives, scores and differences.
- Automatically associate exact totals within 15 minutes only when the order and invoice are mutual best matches with at least a ten-point lead; ambiguous, date-only and different-amount matches require confirmation.

### Security
- Preserve code precedence, permissions, company isolation, removal history and transactional allocation limits. Capture approximate-match timestamps in evidence snapshots and detect subsequent changes without invalidating legacy links.

## [1.6.0] - 2026-10-02

### Added
- Automatically associate Uber payouts with existing bank receipts after report import, with period and payout recheck actions and Portuguese/English explanations.
- Require a unique full payout reference, exact positive amount, unused receipt and bank date within seven days after payout in the entity's configured account.

### Security
- Preserve permissions, entity isolation, transaction rollback, snapshots, audit history and removed associations. Never create payments or modify native bank reconciliation marks.

## [1.5.0] - 2026-10-02

### Added
- Automatically associate eligible sales after report import using a unique configured Uber code, matching sale date and exact invoice total.
- Add a current-period or payout rerun action and per-order explanations for missing, ambiguous, different or previously reviewed evidence.

### Security
- Reuse entity-scoped, permission-checked, locked and audited allocations in one transaction per payout; retries and removed associations cannot create duplicate links. No native financial records are posted or changed.

## [1.4.3] - 2026-10-02

### Fixed
- Display the module utensils icon beside KreaEats in the Billing left menu.

## [1.4.2] - 2026-10-02

### Changed
- Explain all reconciliation states and progress indicators in collapsible Portuguese and English help on the payout overview and detail pages.

## [1.4.1] - 2026-10-02

### Fixed
- Use each payout's movement dates for its displayed period, date filtering, dashboard totals and reconciliation search defaults; preserve the original export period in provenance.
- Label incomplete movement dates with a conservative report-period fallback and apply date filtering before pagination.

## [1.4.0] - 2026-10-02

### Added
- Added automatic Uber EUR payment interpretation, report requests and collection, verified empty periods and preserved unreviewed report revisions.
- Added a payout dashboard, financial breakdown, order review and guided matching of sales, Uber invoices and bank receipts.

### Changed
- Replaced technical column mapping with a Portuguese business workflow, date filters, paginated candidates and prefilled association amounts.

### Removed
- Removed the obsolete static demo and its separate preview generator.

### Security
- Preserved entity isolation, native permissions, CSRF checks, immutable evidence and transactional allocation safeguards; reviewed periods cannot be replaced automatically.

# CHANGELOG MODULE KREAEATS FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## [1.3.3] - 2026-10-02

### Fixed

- Removed redundant restaurant selectors from the current-company workspace and automatically loaded reports for its sole restaurant.
- Simplified navigation, permission-aware import actions and responsive empty states while preserving entity-scoped access.

## [1.3.2] - 2026-09-23

### Fixed

- Explained missing restaurant mappings, disabled Uber report collection and empty payment-report lists instead of silently showing an empty import table.
- Clarified that loading reports lists previously collected exports and does not request new exports from Uber.

## [1.3.1] - 2026-09-23

### Fixed

- Validated receiving-account ownership directly against the entity-scoped bank-account table because Dolibarr 24 Account::fetch() does not populate entity; valid restaurant mappings no longer fail incorrectly.

## [1.3.0] - 2026-09-23

### Added

- Added a complete Portuguese (Portugal) translation.

### Changed

- Named the Billing left menu KreaEats.
- Moved the module to the Kreativität Works family, retaining ID 156570 within the registered 156550-156599 range.
- Removed the configuration button from tool navigation; administration remains available through native module settings.

## [1.2.1] - 2026-09-23

### Fixed

- Used Dolibarr universal-search filters in native bank and supplier selectors, fixing production setup errors on Dolibarr 24.
- Rendered translated labels without double-escaping HTML entities.

## [1.2.0] - 2026-09-23

### Added

- Added optional loopback transport for a private reporting tunnel while retaining HTTPS certificate and hostname verification.
- Configured separate reporting credentials for Entity 1, Entity 2, Entity 3 and Entity 4 outside the production web root.

## [1.1.1] - 2026-09-23

### Fixed

- Respected native third-party sharing when selecting an existing Uber supplier, while retaining current-entity invoice and bank isolation.
- Allowed the private reporting configuration path to be supplied through an entity-scoped Dolibarr constant when the PHP host cannot set an environment variable.

## [1.1.0] - 2026-09-23

### Added

- Added visual, entity-scoped reconciliation of connector reports with existing sales, Uber supplier invoices and bank receipts, with audited allocations and optional order matching.
- Added configurable Uber property selection from active DoliZSynch; code matching is disabled when DoliZSynch is inactive or no property is selected.

### Changed

- Replaced the standalone KreaEats menu with a Billing tool using mainmenu=billing&leftmenu=, including native cleanup of previous module menus during activation.

## 1.0

Initial version
