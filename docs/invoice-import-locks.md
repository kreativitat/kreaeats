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
