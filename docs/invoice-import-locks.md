# Invoice import concurrency

Automatic matching discovers candidates without locking invoice ranges or their
POS timestamp rows. Allocation still locks and revalidates the exact selected
invoice, source timestamp, payout, store, source row, request key and capacity.
A changed candidate fails the existing snapshot comparison before association.
No matching thresholds, ownership, permissions or financial lifecycle change.
This also protects bank/fee candidate discovery through the shared query guard.

`tests/lock_discovery.php` uses a dedicated disposable MariaDB database and two
connections with Dolibarr's native driver. It proves that same-company and
other-company invoices can be inserted during planning, exact target changes are
rejected or blocked during allocation, and rollback removes links/audit and
releases locks. It cannot run against the installed database.

Run it with `KREAEATS_LOCK_TEST_LOCAL=1`,
`KREAEATS_LOCK_TEST_HOST=ke-lock-test-db`, and
`KREAEATS_DOLIBARR_ROOT` pointing to read-only Dolibarr sources. The fixture server
must be named `ke-lock-test-db`, contain only `kreaeats_lock_test`, and use an
internal Docker network and disposable tmpfs storage. It needs PHP mysqli and the
native Dolibarr database driver. Local validation passed 16 checks on PHP 8.2.35
and MariaDB 11.4; existing pure PHP regression suites also passed.

Back up production runtime and source evidence before applying the patch. A
running PHP worker retains its loaded class after replacement. Stop only the
existing KreaEats automation worker, identify and stop orphaned invocations of
its exact CLI entry point, and verify that invoice locks are released. Current
uncommitted associations roll back; committed source, associations and native
financial records remain intact. Restart the existing worker after source
readback and invoice recovery verification. No scheduler or schema migration is
required, and native financial writes remain outside KreaEats.

Production acceptance on 19 November 2026: commit `75f3bb2` was selectively
applied to erp.example.com, preserving independent runtime changes. The resulting
service SHA-256 is
`009b0596ff09f0e4058cf0c88678e163c44a8e880546e695742379aba98bffec`;
production PHP 8.1.34 parsing passed. Two verified orphaned automation PHP
processes were stopped after the original Docker worker was paused. Invoice
inserts then succeeded, and the final KreaFlow recent-invoice audit passed.
Runtime and financial evidence are retained privately under the shared
`invoice-sync-recovery-20261119` backup directory on the finance host.

The same `kreaeats-automation` container/image was restarted after the 18 native
invoice jobs were restored. Automation acceptance remains incomplete: its
finance-host SSH transport times out and the worker reports
`transport_or_invalid_response`. No access controls or transport configuration
were changed. Verify a complete healthy worker cycle when that connection is
restored; do not infer success from the container's running state.
