<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Only a separate disposable MariaDB named ke-lock-test-db, never an installation.
if (PHP_SAPI !== 'cli' || getenv('KREAEATS_LOCK_TEST_LOCAL') !== '1') {
    echo "SKIP: disposable KreaEats lock fixture required\n";
    exit(0);
}
$host = getenv('KREAEATS_LOCK_TEST_HOST');
$database = 'kreaeats_lock_test';
if ($host !== 'ke-lock-test-db') { throw new RuntimeException('Disposable lock-test database required'); }
define('DOL_DOCUMENT_ROOT', getenv('KREAEATS_DOLIBARR_ROOT') ?: dirname(__DIR__, 3));
define('MAIN_DB_PREFIX', 'ke_lock_'.bin2hex(random_bytes(4)).'_');
function dol_syslog($message, $level = 0, $ident = 0) {}
function getDolGlobalInt($key, $default = 0) { return (int) ($GLOBALS['conf']->global->$key ?? $default); }
$conf = (object) array('currency'=>'EUR', 'entity'=>42, 'global'=>(object) array('KREAEATS_UBER_PROPERTY_ID'=>74, 'ZS_API_STORE'=>2),
    'db'=>(object) array('character_set'=>'utf8mb4', 'dolibarr_main_db_collation'=>'utf8mb4_unicode_ci'));
require DOL_DOCUMENT_ROOT.'/core/db/mysqli.class.php';
require dirname(__DIR__).'/class/kreaeatsservice.class.php';

class LockDiscoveryDatabase extends DoliDBMysqli
{
    public $queries = array();
    public function query($sql, $usesavepoint = 0, $type = 'auto', $result_mode = 0)
    {
        $this->queries[] = $sql;
        return parent::query($sql, $usesavepoint, $type, $result_mode);
    }
}
class LockDiscoveryUser
{
    public $id = 901;
    public $socid = 0;
    public function hasRight(...$parts) { return true; }
}
class LockDiscoveryService extends KreaEatsService
{
    // The synthetic table below contains the configured native extrafield.
    public function usesUberCodes() { return true; }
}

mysqli_report(MYSQLI_REPORT_OFF);
$db = new LockDiscoveryDatabase('mysqli', $host, 'root', '', $database, 3306);
if (!$db->ok) { throw new RuntimeException('Disposable database connection failed'); }
$other = new mysqli($host, 'root', '', $database, 3306);
if ($other->connect_errno) { throw new RuntimeException('Second disposable connection failed'); }
$checks = 0;
$check = static function ($condition, $message) use (&$checks) {
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
};
$sql = static function ($query) use ($db) {
    if (!$db->query($query)) { throw new RuntimeException('Synthetic SQL failed: '.$db->lasterror()); }
};
$invoke = static function ($object, $method, ...$args) {
    $reflection = new ReflectionMethod($object, $method);
    $reflection->setAccessible(true);
    return $reflection->invoke($object, ...$args);
};
$count = static function ($table) use ($other) {
    return (int) $other->query('SELECT COUNT(*) n FROM '.MAIN_DB_PREFIX.$table)->fetch_object()->n;
};
$created = array();
try {
    $sql('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $other->query('SET SESSION innodb_lock_wait_timeout=1');
    $schema = preg_replace('/^--.*$/m', '', file_get_contents(dirname(__DIR__).'/sql/llx_kreaeats.sql'));
    foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement) {
        $statement = str_replace('llx_', MAIN_DB_PREFIX, $statement);
        preg_match('/CREATE TABLE IF NOT EXISTS ([a-z0-9_]+)/', $statement, $match);
        $created[] = $match[1];
        $sql($statement);
    }
    $p = MAIN_DB_PREFIX;
    $created[] = $p.'facture';
    $sql("CREATE TABLE {$p}facture (rowid INT PRIMARY KEY,entity INT,ref VARCHAR(64),ref_client VARCHAR(64),total_ttc DECIMAL(24,8),datef DATE,fk_soc INT,fk_statut INT,type INT,multicurrency_code VARCHAR(3)) ENGINE=InnoDB");
    $created[] = $p.'facture_extrafields';
    $sql("CREATE TABLE {$p}facture_extrafields (fk_object INT PRIMARY KEY,zs_sale_properties TEXT,invoice_date_time DATETIME) ENGINE=InnoDB");
    $sql("INSERT INTO {$p}facture VALUES (11,42,'SALE-1','source-order',10,'2026-09-01',8,1,0,'EUR')");
    $props = $db->escape(json_encode(array('store'=>2, 'properties'=>array('74'=>array('source-order')))));
    $sql("INSERT INTO {$p}facture_extrafields VALUES(11,'$props','2026-09-01 20:00:00')");
    $sql("INSERT INTO {$p}kreaeats_store VALUES (1,42,'11111111-1111-4111-8111-111111111111','Synthetic',7,9,'EUR')");
    $sql("INSERT INTO {$p}kreaeats_batch VALUES (1,42,1,'synthetic','part','".str_repeat('a',64)."','2026-09-01','2026-09-07','{}',0,901,NOW())");
    $evidence = array(array('source_row'=>1, 'order_ref'=>'source-order', 'order_date'=>'2026-09-01', 'gross'=>1000,
        'fees'=>0, 'adjustments'=>0, 'net'=>1000, 'difference'=>0, 'raw'=>array()));
    $sql("INSERT INTO {$p}kreaeats_settlement VALUES(1,42,1,1,'SYNTHETIC',1000,0,0,1000,'".$db->escape(json_encode($evidence))."','')");
    $service = new LockDiscoveryService($db, new LockDiscoveryUser(), 42);
    $timeField = new ReflectionProperty(KreaEatsService::class, 'saleTimeField');
    $timeField->setAccessible(true);
    $timeField->setValue($service, true);
    $store = $service->store(1);

    $db->begin();
    $plan = array_values($service->automaticSalesPlan(1, true));
    $check(count($plan) === 1 && $plan[0]['state'] === 'ready', 'Locked execution planning retains the unique exact source match');
    $service->candidates('sale', $store, '', 0, true, array('start'=>'2026-09-01', 'end'=>'2026-09-07'));
    foreach ($db->queries as $query) {
        if (strpos($query, 'SELECT t.rowid,t.ref,') === 0) {
            $check(strpos($query, 'FOR UPDATE') === false, 'Broad candidate discovery never takes a range lock');
        }
        if (strpos($query, 'SELECT f.rowid,ef.invoice_date_time') === 0) {
            $check(strpos($query, 'FOR UPDATE') === false, 'Planning timestamps do not lock all discovered invoices');
        }
    }
    $check((bool) $other->query("INSERT INTO {$p}facture VALUES(12,42,'NEW-SAME','new',20,'2026-09-02',8,0,0,'EUR')"), 'Same-company invoice INSERT succeeds during discovery');
    $check((bool) $other->query("INSERT INTO {$p}facture VALUES(13,77,'NEW-OTHER','new',20,'2026-09-02',8,0,0,'EUR')"), 'Other-company invoice INSERT succeeds during discovery');
    $check((bool) $other->query("UPDATE {$p}facture SET total_ttc=11 WHERE rowid=11"), 'Discovery leaves unselected native invoices writable');
    $target = $plan[0]['target'];
    unset($target['available'], $target['sale_time']);
    $oldHash = hash('sha256', json_encode($target, JSON_THROW_ON_ERROR));
    try {
        $invoke($service, 'allocateLocked', 1, 'sale', 11, 1000, 'Synthetic reviewed allocation', $oldHash, 1, str_repeat('a',32));
        throw new RuntimeException('Changed target was accepted');
    } catch (RuntimeException $e) {
        $check($e->getMessage() === 'KreaEatsTargetChanged', 'Exact locked recheck rejects a native change after discovery');
    }
    $db->rollback();
    $check($count('kreaeats_link') === 0 && $count('kreaeats_audit') === 0, 'Rejected changed target leaves no allocation or audit');

    $other->query("UPDATE {$p}facture SET total_ttc=10 WHERE rowid=11");
    $db->begin();
    $current = $service->candidates('sale', $store, '', 11);
    $hash = hash('sha256', json_encode($current[0], JSON_THROW_ON_ERROR));
    $invoke($service, 'allocateLocked', 1, 'sale', 11, 1000, 'Synthetic reviewed allocation', $hash, 1, str_repeat('b',32));
    $check((int) $db->query("SELECT COUNT(*) n FROM {$p}kreaeats_link")->fetch_object()->n === 1, 'Verified allocation is written inside its transaction');
    $blocked = $other->query("UPDATE {$p}facture SET total_ttc=11 WHERE rowid=11");
    $check($blocked === false && $other->errno === 1205, 'Selected invoice remains locked against concurrent financial change');
    $invoke($service, 'saleTimes', array(11), true);
    $blocked = $other->query("UPDATE {$p}facture_extrafields SET invoice_date_time='2026-09-01 21:00:00' WHERE fk_object=11");
    $check($blocked === false && $other->errno === 1205, 'Exact selected POS timestamp remains protected during allocation');
    $check((bool) $other->query("INSERT INTO {$p}facture VALUES(14,42,'DURING-ALLOCATION','new',20,'2026-09-02',8,0,0,'EUR')"), 'Exact target locking still permits unrelated invoice INSERTs');
    $db->rollback();
    $check($count('kreaeats_link') === 0 && $count('kreaeats_audit') === 0, 'Rollback removes allocation and audit together');
    $check((bool) $other->query("UPDATE {$p}facture SET total_ttc=11 WHERE rowid=11"), 'Rollback releases the selected invoice lock');
    $check((int) $db->transaction_opened === 0, 'Native transaction depth returns to zero');
    echo $checks." candidate discovery and two-connection locking checks passed\n";
} finally {
    while ((int) $db->transaction_opened > 0) { $db->rollback(); }
    foreach (array_reverse($created) as $table) { $db->query('DROP TABLE IF EXISTS '.$table); }
    $other->close();
    $db->close();
}
