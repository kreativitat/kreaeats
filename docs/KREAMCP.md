# KreaEats sales and refund evidence

The protected Dolibarr REST class is `KreaEatsApi` in
[`class/api_kreaeats.class.php`](../class/api_kreaeats.class.php).
Use the authenticated company's `DOLAPIENTITY` context. Every route requires
an active internal user, an enabled KreaEats module, EUR, `kreaeats.read` and
the existing `KreaEatsService` native read checks (customer and supplier
invoices and, where required by the installed service, bank access). Both
dispute preview and confirmation also require `kreaeats.reconcile`.
No connector credential or signed report link belongs in a request or result.

## Reads

| Route under `/api/index.php/kreaeatsapi/` | Contract |
| --- | --- |
| `GET sales` | Orders by inclusive `order_date`. Undated orders use report overlap. Optional `has_refund=1` or `0` includes or excludes orders with refund evidence, including later reports. |
| `GET refunds` | Refund and adjustment movements by inclusive **report period overlap**. The report can contain an older order. Repeated anonymous fees keep distinct IDs. |
| `GET sale` | Supply one `id` or `external_order_id`. Exact Uber order codes and workflow IDs are accepted. Ambiguous references return 409. An exact movement ID also works for standalone refunds and adjustments. |
| `GET dispute` | Supply `refund_id` for current state and revision. |

Both lists accept optional `date_from` and `date_to` in YYYY-MM-DD,
`platform=uber_eats`, `dispute_status`, zero-based `page`, and `limit`
from 1 to 100 (default 50). Results include `entity_id`, `items`, `total`,
`page`, `limit` and `has_more`. Active settlements sort by descending
internal ID, then original provider row order. Collect all pages before changing
filtered statuses. Recheck IDs if new reports arrive during a scan.

- `id` and `order_id` use the existing `settlement:source_row` identity.
  `external_order_id` and `workflow_id` are separate Uber identifiers.
  A unique sale can inherit a later movement in the same store by exact
  workflow, unless the two reported order codes conflict. Without a workflow
  on either event, require the same nonempty code and original order date.
  Unresolved refunds stay visible on the refunds route.
- All amounts are signed two-decimal EUR strings. Gross and net retain the
  original order values. Refund amounts use the chargeback component when
  nonzero, otherwise negative gross, counted once per movement. A Refund
  status can also flag a zero amount. `adjustment_amount` covers marketing and
  other payments. `price_adjustment_amount` is separate. Only `has_refund=true`
  identifies refund evidence. Adjustments alone cannot receive a dispute.
- For multiple refunds the order shows the first applicable status in the
  priority order `none`, `pending`, `contested`, `lost`, `won`. Always check the
  exact refund ID and history before acting. An order-level status can hide
  another movement's outcome.
- Detail includes signed components, related refunds and adjustments, and
  append-only dispute history. The verified payment profile does not supply
  refund reasons, refunded products or dispute deadlines. These fields are
  null. Other-payment text cannot establish a reason. Check Uber Eats Manager.
- Only visible, current, unchanged invoice associations for that source row
  are eligible. `product_lines` comes from a single exact full invoice with
  `produit.lire`, respecting native product sharing. Unavailable lines are
  null. Grouped payout links cannot prove an order match. Invoice lines do
  not identify refunded items.

## Recording a dispute

`POST dispute` takes a flat JSON object. Start with a synthetic preview such as

```json
{
  "entity_id": 42,
  "refund_id": "51:7",
  "preview": true,
  "dispute_status": "contested",
  "contested_at": "2026-07-12T10:23:00+01:00",
  "external_dispute_id": "EXAMPLE-903",
  "note": "Recorded in Uber Eats Manager"
}
```

Check `before` and `after`. To confirm, repeat the reviewed data with
`preview=false`, `confirm=true` and the returned `expected_hash`. The hash
binds actor, company, exact evidence, revision and proposed state. The write
locks the store first, rechecks active evidence, then verifies the inserted
revision before commit. No-op changes append nothing. A stale plan returns
409. Inspect current state after any uncertain result.

`pending` records work awaiting resolution, `contested` records an external
submission, and `won` or `lost` records its outcome. Omitted metadata is
preserved. Times use whole seconds with an explicit UTC offset and are
returned in UTC. Submitted disputes cannot return to pending. Final outcomes
allow metadata corrections only. The API never submits to Uber or changes
accounting records. A local marker cannot guarantee exactly-once execution
in a separate website.

## Installation and rollback

1. Stop the relevant importer for the upgrade. Back up the module files and
   all existing KreaEats tables. Preserve connector settings and imported reports.
2. Install matching PHP and SQL together. Native activation loads
   `sql/llx_kreaeats.sql` before `KreaEatsUpgrade::run()`. The additive sixth
   table `kreaeats_dispute` has a company/settlement foreign key and unique
   source revisions. Repeat the activation after any DDL error and verify the
   table before allowing imports. Each dispute protects the report from
   supersession and the payout from subsequent fragmentation.
3. Refresh the native API route cache if enabled. Verify scoped read, denial
   and preview before updating KreaMCP. Enable the HTTP write only with
   separate authorization. Check worker coverage and duplicate-free imports
   for each configured company before resuming unattended operation.
4. To roll back, first disable the MCP write and restore the previous bridge
   and module files. Preserve all dispute rows. Keep report replacement paused
   for affected periods while older code cannot recognize dispute protection.

The guarded `KREAEATS_TEST_LOCAL=1 php tests/run.php` suite loads
`tests/orders.php` in the same disposable database and uses the installed
Dolibarr and Restler classes. Never run this suite with business data.
