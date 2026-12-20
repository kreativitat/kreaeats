<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__).'/class/kreaeatsreport.class.php';
$checks = 0;
function check($condition, $message) {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    $checks++;
}
function rejects($call, $key) {
    try { $call(); } catch (RuntimeException $e) { check($e->getMessage() === $key, 'Expected '.$key.', got '.$e->getMessage()); return; }
    throw new RuntimeException('FAIL: Expected '.$key);
}
check(KreaEatsReport::cents('1234,56', ',') === 123456, 'Decimal comma');
check(KreaEatsReport::cents('-0.01') === -1, 'Negative cent');
check(KreaEatsReport::nativeCents('125.50000000') === 12550, 'Native precision');
foreach (array('', '1,234.50', '1.999', 'NaN', '1e3', '0 EUR') as $bad) {
    rejects(fn() => KreaEatsReport::cents($bad), 'KreaEatsInvalidAmount');
}
rejects(fn() => KreaEatsReport::date('2026-02-30'), 'KreaEatsInvalidDate');
$columns = array('order','payout','sales','fees','adjustments','net');
$mapping = array('order'=>'order','payout'=>'payout','gross'=>'sales','fees'=>'fees','adjustments'=>'adjustments','net'=>'net','decimal'=>'.','fee_sign'=>'signed');
$rows = array(
    array_combine($columns, array('order-1','PAY-ONE','100.00','-20.00','0.00','80.00')),
    array_combine($columns, array('order-2','PAY-ONE','50.00','-10.00','0.00','40.00'))
);
$groups = KreaEatsReport::normalize($columns, $rows, $mapping);
check($groups[0]['gross'] === 15000 && $groups[0]['net'] === 12000, 'Exact grouped totals');
rejects(fn() => KreaEatsReport::normalize($columns, array($rows[0],$rows[0]), $mapping), 'KreaEatsDuplicateRow');
$badmap = $mapping; $badmap['gross'] = 'net';
rejects(fn() => KreaEatsReport::normalize($columns, $rows, $badmap), 'KreaEatsInvalidMapping');
$s = $groups[0]; $s['review_note']='';
$full = array('sale'=>15000,'fee'=>3000,'bank'=>12000);
check(KreaEatsReport::status($s, $full) === 'matched', 'Complete settlement evidence');
check(KreaEatsReport::status($s, $full, true) === 'stale', 'Changed source cannot remain matched');
$pending = $s; $pending['payout_ref']='';
check(KreaEatsReport::status($pending, $full) === 'pending', 'No payout reference is pending, not overdue');
$s['adjustments']=100;
check(KreaEatsReport::status($s, $full) === 'investigate', 'Unexplained arithmetic');
$s['review_note']='Verified adjustment document';
check(KreaEatsReport::status($s, $full) === 'explained', 'Explanation preserves difference status');
check(KreaEatsReport::status($s, array('sale'=>0,'fee'=>0,'bank'=>0)) === 'investigate', 'Explanation cannot fill missing evidence');
$refund=$rows[0]; $refund['sales']='-100.00'; $refund['fees']='20.00'; $refund['net']='-80.00';
check(KreaEatsReport::normalize($columns,array($refund),$mapping)[0]['net'] === -8000, 'Refund signs retained');

if (getenv('KREAEATS_TEST_LOCAL') !== '1') { echo "$checks unit checks passed. Database tests not requested.\n"; exit; }
define('DOL_DOCUMENT_ROOT', '/var/www/html');
require DOL_DOCUMENT_ROOT.'/conf/conf.php';
if ($dolibarr_main_db_host !== 'database') { throw new RuntimeException('Local Docker database required'); }
define('MAIN_DB_PREFIX', 'ke_test_'.bin2hex(random_bytes(4)).'_');
function dol_syslog($message, $level=0, $ident=0) {}
function dol_now() { return time(); }
function dol_print_date($time,$format,$gm=false) { return date('Y-m-d H:i:s',$time); }
set_exception_handler(function($e) { fwrite(STDERR, 'Test failure: '.$e->getMessage()."\n"); exit(1); });
function getEntity($element) { return '43,42'; }
function getDolGlobalInt($key) { global $conf; return (int) ($conf->global->$key ?? 0); }
function isModEnabled($key) { global $sourceEnabled; return $sourceEnabled; }
$sourceEnabled = true;
$conf = (object) array('entity'=>42, 'global'=>(object) array('KREAEATS_UBER_PROPERTY_ID'=>74,'ZS_API_STORE'=>2), 'currency'=>'EUR', 'liste_limit'=>50, 'db'=>(object) array('character_set'=>'utf8mb4','dolibarr_main_db_collation'=>'utf8mb4_unicode_ci'));
require DOL_DOCUMENT_ROOT.'/core/db/mysqli.class.php';
$db = new DoliDBMysqli('mysqli',$dolibarr_main_db_host,$dolibarr_main_db_user,$dolibarr_main_db_pass,$dolibarr_main_db_name,3306);
if (!$db->ok) { throw new RuntimeException('Local database connection failed'); }
require_once dirname(__DIR__).'/class/kreaeatsservice.class.php';
class TestUser {
    public $id=901; public $socid=0; public $admin=1; public $denied=array();
    public function hasRight(...$parts) { return !in_array(implode('.', $parts),$this->denied,true); }
}
function sql($query) {
    global $db;
    $query = str_replace(MAIN_DB_PREFIX.'facture VALUES', MAIN_DB_PREFIX.'facture (rowid,entity,ref,ref_client,ref_supplier,total_ttc,datef,fk_soc,fk_statut,type,multicurrency_code) VALUES', $query);
    if (!$db->query($query)) { throw new RuntimeException('Test SQL failed: '.$db->lasterror); }
}
$created=array();
$user=new TestUser();
try {
    $schema=preg_replace('/^--.*$/m','',file_get_contents(dirname(__DIR__).'/sql/llx_kreaeats.sql'));
    foreach (array_filter(array_map('trim',explode(';',$schema))) as $query) {
        $query=str_replace('llx_',MAIN_DB_PREFIX,$query);
        preg_match('/CREATE TABLE IF NOT EXISTS ([a-z0-9_]+)/',$query,$match);
        $created[]=$match[1]; sql($query); sql($query);
    }
    check(count($created)===6,'Migration idempotence');
    foreach (array('facture','facture_fourn') as $table) {
        $name=MAIN_DB_PREFIX.$table; $created[]=$name;
        sql('CREATE TABLE '.$name.' (rowid int PRIMARY KEY,entity int,ref varchar(64),ref_client varchar(64),ref_supplier varchar(64),total_ttc decimal(24,8),datef date,fk_soc int,fk_statut int,type int,multicurrency_code varchar(3)) ENGINE=InnoDB');
    }
    sql('ALTER TABLE '.MAIN_DB_PREFIX.'facture ADD total_ht decimal(24,8) DEFAULT 0, ADD fk_mode_reglement int DEFAULT NULL');
    foreach (array(
        'facturedet'=>'rowid int PRIMARY KEY,fk_facture int,fk_product int,qty decimal(24,8),buy_price_ht decimal(24,8),special_code int DEFAULT 0,fk_parent_line int DEFAULT 0,total_ttc decimal(24,8) DEFAULT 0',
        'product'=>'rowid int PRIMARY KEY,entity int,ref varchar(64),label varchar(128),cost_price decimal(24,8),pmp decimal(24,8)',
        'paiement'=>'rowid int PRIMARY KEY,entity int,fk_paiement int',
        'paiement_facture'=>'fk_facture int,fk_paiement int,amount decimal(24,8)',
        'c_paiement'=>'id int PRIMARY KEY,active int'
    ) as $table=>$fixtureColumns) { $created[]=MAIN_DB_PREFIX.$table; sql('CREATE TABLE '.MAIN_DB_PREFIX.$table.' ('.$fixtureColumns.') ENGINE=InnoDB'); }
    $created[]=MAIN_DB_PREFIX.'bank_account'; sql('CREATE TABLE '.MAIN_DB_PREFIX.'bank_account (rowid int PRIMARY KEY,entity int,currency_code varchar(3)) ENGINE=InnoDB');
    $created[]=MAIN_DB_PREFIX.'bank'; sql('CREATE TABLE '.MAIN_DB_PREFIX.'bank (rowid int PRIMARY KEY,label varchar(64),num_chq varchar(64),amount decimal(24,8),dateo date,fk_account int) ENGINE=InnoDB');
    $created[]=MAIN_DB_PREFIX.'societe_commerciaux'; sql('CREATE TABLE '.MAIN_DB_PREFIX.'societe_commerciaux (fk_soc int,fk_user int) ENGINE=InnoDB');
    // Real native metadata lookup against isolated copies of the table structures.
    $created[]=MAIN_DB_PREFIX.'extrafields';
    sql('CREATE TABLE '.MAIN_DB_PREFIX.'extrafields LIKE '.$dolibarr_main_db_prefix.'extrafields');
    $created[]=MAIN_DB_PREFIX.'facture_extrafields';
    sql('CREATE TABLE '.MAIN_DB_PREFIX.'facture_extrafields (rowid int AUTO_INCREMENT PRIMARY KEY,fk_object int UNIQUE) ENGINE=InnoDB');
    require_once dirname(__DIR__,2).'/kreaflow/class/zsinvoiceproperties.class.php';
    ZSInvoiceProperties::ensureExtraFields($db);
    ZSInvoiceProperties::ensureExtraFields($db);
    $extra = new ExtraFields($db);
    if ($extra->addExtraField('invoice_date_time','POS time','datetime',100,0,'facture') < 0) { throw new RuntimeException('Fixture POS time failed'); }
    check(true,'Native Uber extrafield compatibility and repeat migration');
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture_extrafields (fk_object,zs_sale_properties) VALUES (11,'{\"store\":2,\"properties\":{\"74\":[\"order-1\"],\"88\":[\"other-platform\"]}}')");
    $uuid='11111111-1111-4111-8111-111111111111';
    sql("INSERT INTO ".MAIN_DB_PREFIX."kreaeats_store VALUES (1,42,'$uuid','Fixture restaurant',7,9,'EUR')");
    sql("INSERT INTO ".MAIN_DB_PREFIX."kreaeats_store VALUES (2,77,'22222222-2222-4222-8222-222222222222','Other entity restaurant',8,9,'EUR')");
    sql("INSERT INTO ".MAIN_DB_PREFIX."bank_account VALUES (7,42,'EUR'),(8,77,'EUR'),(9,42,'USD')");
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture VALUES (11,42,'SALE-1','order-1','',150,'2026-09-01',8,1,0,'EUR'),(12,77,'OTHER','','',150,'2026-09-01',8,1,0,'EUR'),(13,42,'DRAFT','','',150,'2026-09-01',8,0,0,'EUR'),(14,42,'FOREIGN','','',150,'2026-09-01',8,1,0,'USD')");
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture_fourn VALUES (21,42,'UBER-1','','FEE-1',30,'2026-09-01',9,1,0,'EUR'),(22,42,'WRONG-SUPPLIER','','FEE-2',30,'2026-09-01',99,1,0,'EUR')");
    sql("INSERT INTO ".MAIN_DB_PREFIX."bank VALUES (31,'Uber transfer','PAY-ONE',120,'2026-09-03',7),(32,'Other company','PAY-ONE',120,'2026-09-03',8)");
    $user=new TestUser(); $service=new KreaEatsService($db,$user,42);
    check($service->supplierEntities() === array(43,42), 'Native shared supplier entities are retained');
    check((int)$service->receivingAccount(7)['entity']===42, 'Receiving account ownership loaded from bank table');
    rejects(fn()=>$service->receivingAccount(8), 'KreaEatsInvalidStore');
    rejects(fn()=>$service->receivingAccount(9), 'KreaEatsInvalidStore');
    rejects(fn()=>$service->receivingAccount(999), 'KreaEatsInvalidStore');
    $source=array('meta'=>array('entity'=>42,'id'=>'report-1','store_id'=>$uuid,'report_type'=>'PAYMENT_DETAILS_REPORT','state'=>'complete','start_date'=>'2026-09-01','end_date'=>'2026-09-07'),'section'=>'part-1','hash'=>str_repeat('a',64),'columns'=>$columns,'rows'=>$rows);
    $batch=$service->import(1,$source,$mapping);
    check($service->import(1,$source,$mapping)===$batch,'Identical import deduplicates');
    check(count($service->settlements())===1,'One settlement');
    $id=(int)$service->settlements()[0]['rowid'];
    $other=new KreaEatsService($db,$user,77);
    check(array_column($service->stores(), 'rowid') == array(1), 'Restaurant list restricted to entity 42');
    check(array_column($other->stores(), 'rowid') == array(2), 'Restaurant list restricted to entity 77');
    rejects(fn()=>$service->store(2), 'KreaEatsNotFound');
    rejects(fn()=>$other->store(1), 'KreaEatsNotFound');
    rejects(fn()=>$other->import(1,$source,$mapping), 'KreaEatsNotFound');
    rejects(fn()=>$service->candidates('sale',$other->store(2)), 'KreaEatsInvalidStore');
    check(count($other->settlements())===0,'Entity isolation list');
    rejects(fn()=>$other->settlement($id),'KreaEatsNotFound');
    $changed=$source; $changed['hash']=str_repeat('b',64);
    rejects(fn()=>$service->import(1,$changed,$mapping),'KreaEatsReportChanged');
    $overlap=$source; $overlap['meta']['id']='report-overlap';
    rejects(fn()=>$service->import(1,$overlap,$mapping),'KreaEatsOverlappingReport');
    $store=$service->store(1);
    check(count($service->candidates('sale',$store))===1,'Only current entity, validated, EUR sales');
    check($service->candidates('sale',$store)[0]['uber_codes']===array('order-1'),'Native extrafield discovery and code lookup');
    $sourceEnabled=false;
    check(!isset($service->candidates('sale',$store)[0]['uber_codes']),'Inactive DoliZSynch disables code matching');
    $sourceEnabled=true; $conf->global->KREAEATS_UBER_PROPERTY_ID=0;
    check(!isset($service->candidates('sale',$store)[0]['uber_codes']),'Unset property disables code matching');
    $conf->global->KREAEATS_UBER_PROPERTY_ID=88;
    check($service->candidates('sale',$store)[0]['uber_codes']===array('other-platform'),'Only selected property is used');
    $conf->global->KREAEATS_UBER_PROPERTY_ID=74;
    check(count($service->candidates('fee',$store))===1,'Configured Uber supplier only');
    check(count($service->candidates('bank',$store))===1,'Bank inherits entity from account');
    check(count($service->candidates('sale',$store,'',0,false,array('sort'=>'amount;DROP TABLE facture','direction'=>'bad')))===1,'Unknown candidate sort cannot enter SQL');

    $nativeBefore=array();
    foreach (array('facture','facture_fourn','bank') as $table) { $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.$table); $nativeBefore[$table]=array(); while($r=$db->fetch_array($q)) {$nativeBefore[$table][]=$r;} }
    $hash=function($kind,$target)use($service,$store){return hash('sha256',json_encode($service->candidates($kind,$store,'',$target)[0],JSON_THROW_ON_ERROR));};
    rejects(fn()=>$service->allocate($id,'sale',11,1,'Reviewed test','old',0,bin2hex(random_bytes(16))),'KreaEatsTargetChanged');
    rejects(fn()=>$service->allocate($id,'sale',11,15001,'Reviewed test',$hash('sale',11),0,bin2hex(random_bytes(16))),'KreaEatsOverAllocated');
    check(count($service->links($id))===0,'Rejected writes rolled back');
    rejects(fn()=>$service->allocate($id,'sale',11,100,'Wrong order reference',$hash('sale',11),2,bin2hex(random_bytes(16))),'KreaEatsOrderMismatch');
    $request=bin2hex(random_bytes(16));
    $service->allocate($id,'sale',11,10000,'Exact order evidence',$hash('sale',11),1,$request);
    $service->allocate($id,'sale',11,10000,'Exact order evidence',$hash('sale',11),1,$request);
    check(count($service->links($id))===1,'Duplicate browser submission is idempotent');
    rejects(fn()=>$service->allocate($id,'sale',11,9999,'Exact order evidence',$hash('sale',11),1,$request),'KreaEatsInvalidAllocation');
    rejects(fn()=>$service->allocate($id,'sale',11,1,'Overallocate source order',$hash('sale',11),1,bin2hex(random_bytes(16))),'KreaEatsOverAllocated');
    $service->allocate($id,'sale',11,5000,'Remaining POS evidence',$hash('sale',11),0,bin2hex(random_bytes(16)));
    rejects(fn()=>$service->allocate($id,'sale',11,1,'Duplicate attempt',$hash('sale',11),0,bin2hex(random_bytes(16))),'KreaEatsOverAllocated');
    $service->allocate($id,'fee',21,3000,'Supplier invoice confirmed',$hash('fee',21),0,bin2hex(random_bytes(16)));
    $service->allocate($id,'bank',31,12000,'Payout reference confirmed',$hash('bank',31),0,bin2hex(random_bytes(16)));
    check($service->summary($service->settlement($id))['state']==='matched','Complete reviewed settlement');
    sql('UPDATE '.MAIN_DB_PREFIX.'facture SET total_ttc=149 WHERE rowid=11');
    check($service->summary($service->settlement($id))['state']==='stale','Native amount change invalidates evidence');
    $linkStatus=$service->summary($service->settlement($id))['link_status'];
    check(count(array_filter($linkStatus,fn($status)=>$status['stale']))>0,'Unified table receives per-document stale evidence');

    sql('UPDATE '.MAIN_DB_PREFIX.'facture SET total_ttc=150 WHERE rowid=11');
    $link=$service->links($id)[0];
    $service->unlink($id,$link['rowid'],'Corrected allocation');
    check($service->summary($service->settlement($id))['state']==='review','Unlink reopens evidence');
    $service->review($id,'Reviewed supporting adjustment document');
    check(count($service->history($id))===6,'Append-only event history');
    $noBank = new TestUser(); $noBank->denied = array('banque.lire');
    $noBankService = new KreaEatsService($db, $noBank, 42);
    check(count($noBankService->settlements()) === 1, 'Invoice user can read Uber evidence without bank permission');
    check($noBankService->dashboard('2026-09-01', '2026-09-07')['gross'] === 15000, 'Dashboard remains available without bank permission');
    rejects(fn()=>$noBankService->receivingAccount(7), 'KreaEatsForbidden');
    check(array_column($noBankService->links($id), 'kind') === array('sale','fee'), 'Only visible invoice links are returned');
    $invoiceHistory = $noBankService->history($id);
    check(count($invoiceHistory) === 5 && !str_contains(json_encode($invoiceHistory), 'Payout reference confirmed'), 'Keep invoice unlink history without receipt details');
    check($noBankService->automaticBankBatch($service->settlement($id)['fk_batch']) === array('matched'=>0,'failed'=>0,'skipped'=>true), 'Skip bank matching after import without bank rights');
    rejects(fn()=>$noBankService->candidates('bank', $store), 'KreaEatsForbidden');
    rejects(fn()=>$noBankService->automaticBankPlan($id), 'KreaEatsForbidden');
    rejects(fn()=>$noBankService->automaticBank($id), 'KreaEatsForbidden');
    rejects(fn()=>$noBankService->automaticBankPeriod('2026-09-01', '2026-09-07'), 'KreaEatsForbidden');
    rejects(fn()=>$noBankService->allocate($id, 'bank', 31, 1, 'Denied bank operation', '', 0, bin2hex(random_bytes(16))), 'KreaEatsForbidden');
    foreach ($service->links($id) as $bankLink) {
        if ($bankLink['kind'] === 'bank') {
            rejects(fn()=>$noBankService->unlink($id, $bankLink['rowid'], 'Denied bank removal'), 'KreaEatsForbidden');
        }
    }
    $noBank->denied[] = 'kreaeats.read';
    rejects(fn()=>new KreaEatsService($db, $noBank, 42), 'KreaEatsForbidden');
    $restricted=new TestUser(); $restricted->denied=array('kreaeats.reconcile');
    $restrictedService=new KreaEatsService($db,$restricted,42);
    rejects(fn()=>$restrictedService->allocate($id,'sale',11,1,'Denied operation',$hash('sale',11),0,bin2hex(random_bytes(16))),'KreaEatsForbidden');
    $restricted->socid=8;
    rejects(fn()=>new KreaEatsService($db,$restricted,42),'KreaEatsForbidden');
    foreach ($nativeBefore as $table=>$expected) { $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.$table); $actual=array(); while($r=$db->fetch_array($q)){$actual[]=$r;} check($actual===$expected,'Native '.$table.' unchanged'); }
    require __DIR__.'/payment-fixture.php';
    require dirname(__DIR__).'/class/kreaeatsupgrade.class.php';
    sql('ALTER TABLE '.MAIN_DB_PREFIX.'kreaeats_batch DROP COLUMN superseded_by');
    check(KreaEatsUpgrade::run($db)===1 && KreaEatsUpgrade::run($db)===1,'Upgrade from old schema is repeatable');
    $new=$source; $new['meta']['id']='business-1'; $new['meta']['start_date']='2026-10-01'; $new['meta']['end_date']='2026-10-07';
    $new['columns']=KreaEatsPayment::COLUMNS; $new['rows']=array(paymentFixture($uuid)); $new['rows'][0]['Order Date']='10/1/26';
    $profile=KreaEatsPayment::mapping($uuid);
    $b1=$service->import(1,$new,$profile);
    $new['meta']['id']='business-2'; $new['hash']=str_repeat('b',64);
    $b2=$service->import(1,$new,$profile);
    check($b1!==$b2 && count($service->settlements())===2,'Revision keeps one active group');
    $batches=$service->batches(1); check((int)$batches[1]['superseded_by']===$b2,'Old evidence points to its replacement');
    $oldId=$db->fetch_object($db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaeats_settlement WHERE fk_batch='.$b1))->rowid;
    rejects(fn()=>$service->allocate($oldId,'sale',11,1,'Archived write',$hash('sale',11),0,bin2hex(random_bytes(16))),'KreaEatsArchivedReport');
    $currentId=$service->settlements()[0]['rowid'];
    $service->review($currentId,'This period has been reviewed');
    $coverage=$service->importCoverage(1);
    $currentCoverage=array_values(array_filter($coverage,static fn($b)=>(int)$b['rowid']===$b2));
    check(count($currentCoverage)===1 && (int)$currentCoverage[0]['protected']===1,'Reviewed coverage is protected and archived batches are excluded');
    check(!in_array($b1,array_map('intval',array_column($coverage,'rowid')),true),'Archived batch is not coverage');
    rejects(fn()=>$other->importCoverage(1),'KreaEatsNotFound');
    $noImport=new TestUser();$noImport->denied=array('kreaeats.import');
    rejects(fn()=>(new KreaEatsService($db,$noImport,42))->importCoverage(1),'KreaEatsForbidden');
    $new['meta']['id']='business-3'; rejects(fn()=>$service->import(1,$new,$profile),'KreaEatsReviewedPeriod');
    $new['meta']['id']='business-empty'; $new['meta']['start_date']='2026-11-01'; $new['meta']['end_date']='2026-11-07'; $new['rows']=array();
    $empty=$service->import(1,$new,$profile); check($service->import(1,$new,$profile)===$empty,'Empty export persists and deduplicates');
    check(count($service->settlements(0,0,'2026-10-01','2026-10-31'))===1,'Period-scoped groups exclude revisions');
    check($service->dashboard('2026-10-01','2026-10-31')['net']===1235,'Dashboard totals exclude archived evidence');
    check(count($service->candidates('sale',$store,'',0,false,array('start'=>'2026-10-01','end'=>'2026-10-31')))===0,'Candidate date filtering');
    check(count($service->candidates('bank',$store,'',0,false,array('exact_amount'=>1)))===0,'Default bank search excludes unrelated amounts');
    check($service->availableAmount('bank',31,'120.00')===0,'Already associated receipt is unavailable');
    check($service->settlements(0,0,'2026-09-07','2026-09-07')[0]['period_source']==='report','Legacy evidence retains a labelled export-period fallback');
    check($service->dashboard('2026-09-01','2026-09-07')['bank']===12000,'Cached totals refresh after allocation writes');
    rejects(fn()=>$service->settlements(0,0,'2026-10-31','2026-10-01'),'KreaEatsInvalidPeriod');
    $monthly=$new; $monthly['meta']['id']='monthly-payouts'; $monthly['meta']['start_date']='2026-12-01'; $monthly['meta']['end_date']='2026-12-30';
    $monthly['rows']=array();
    foreach (array(array(1,6),array(7,13),array(14,20),array(21,27),array(28,30)) as $group=>$days) {
        foreach ($days as $day) {
            $r=paymentFixture($uuid);$r['Order Date']='12/'.$day.'/26';$r['Order ID']='ORDER-'.$day;$r['Workflow ID']='WORKFLOW-'.$day;
            $r['Payout reference ID']=$group===4 ? '' : 'PAYOUT-'.$group;$r['Payout Date']='';$monthly['rows'][]=$r;
        }
    }
    $monthlyBatch=$service->import(1,$monthly,$profile);
    $groups=$service->settlements(0,0,'2026-12-01','2026-12-30');
    check(array_column($groups,'date_start')===array('2026-12-28','2026-12-21','2026-12-14','2026-12-07','2026-12-01'),'Monthly export separates and sorts five movement periods');
    check(array_column($groups,'date_end')===array('2026-12-30','2026-12-27','2026-12-20','2026-12-13','2026-12-06'),'Group end dates include pending payouts');
    $week=$service->settlements(0,0,'2026-12-07','2026-12-13');
    check(count($week)===1 && $week[0]['payout_ref']==='PAYOUT-1','Week filter excludes other groups from the same export');
    check($service->dashboard('2026-12-07','2026-12-13')['net']===2470 && $service->dashboard('2026-12-07','2026-12-13')['payouts']===1,'Filtered KPI totals agree with the group list');
    $economics=$service->dashboard('2026-12-07','2026-12-13')['profitability'];
    check($economics['commission_rate']===1974 && $economics['fee_rate']===2368 && $economics['retained_rate']===8125,'Dashboard economics use filtered active report totals');
    check($economics['net']===2470 && $economics['profit']===null,'Report result is not silently promoted to business profit');
    check(!$other->dashboard('2026-12-07','2026-12-13')['profitability']['has_data'],'Financial ratios cannot leak across entities');

    check(count($service->settlements(0,0,'2026-12-13','2026-12-14'))===2,'Overlap filter is inclusive at both boundaries');
    check($service->provenance($week[0]['rowid'])['date_end']==='2026-12-30','Export provenance is not rewritten');
    check(count($other->settlements(0,0,'2026-12-01','2026-12-30'))===0 && $other->dashboard('2026-12-01','2026-12-30')['net']===0,'Movement periods and totals remain entity scoped');
    check(count($service->settlements(2,0,'2026-12-01','2026-12-30'))===0,'Foreign restaurant filter cannot expose evidence');
    $monthly['meta']['id']='paginated-payouts';$monthly['meta']['start_date']='2027-01-01';$monthly['meta']['end_date']='2027-01-30';$monthly['rows']=array();
    for ($n=0;$n<60;$n++) {
        $r=paymentFixture($uuid);$r['Order Date']=$n<55 ? '1/1/27' : '1/29/27';$r['Payout reference ID']='PAGE-'.$n;$r['Order ID']='ORDER-'.$n;$r['Workflow ID']='WORKFLOW-'.$n;$monthly['rows'][]=$r;
    }
    $service->import(1,$monthly,$profile);
    $first=$service->settlements(0,0,'2027-01-01','2027-01-01');$second=$service->settlements(0,50,'2027-01-01','2027-01-01');
    check(count($first)===51 && count($second)===5 && count(array_unique(array_merge(array_column(array_slice($first,0,50),'rowid'),array_column($second,'rowid'))))===55,'Movement filtering happens before pagination with no missing groups');
    check($service->dashboard('2027-01-01','2027-01-01')['net']===55*1235,'Dashboard totals cover all filtered pages');
    $oldestId=(int) end($second)['rowid'];
    sql('UPDATE '.MAIN_DB_PREFIX.'kreaeats_settlement SET net=net+1 WHERE rowid='.$oldestId.' AND entity=42');
    $sortService=new KreaEatsService($db,$user,42);
    $priority=$sortService->settlements(0,0,'2027-01-01','2027-01-01','priority','asc');
    check((int)$priority[0]['rowid']===$oldestId && $priority[0]['_summary']['state']==='investigate','Problem on a later payout page sorts first across the full period');
    check(count($other->settlements(0,0,'2027-01-01','2027-01-01','priority','asc'))===0,'Priority sorting remains entity scoped');
    sql('UPDATE '.MAIN_DB_PREFIX.'kreaeats_settlement SET net=net-1 WHERE rowid='.$oldestId.' AND entity=42');
    for($n=0;$n<55;$n++) { sql('INSERT INTO '.MAIN_DB_PREFIX."bank (rowid,label,num_chq,amount,dateo,fk_account) VALUES (".(9000+$n).",'SORT-".$n."','',".($n+1).",'2027-04-01',7)"); }
    $sortedCandidates=$service->candidates('bank',$store,'SORT-',0,false,array('sort'=>'amount','direction'=>'asc','offset'=>50));
    check(count($sortedCandidates)===5 && (int)$sortedCandidates[0]['rowid']===9050,'Candidate amount sorting happens before pagination');

    $autoSource=$new;$autoSource['meta']['id']='auto-sales';$autoSource['meta']['start_date']='2027-02-01';$autoSource['meta']['end_date']='2027-02-07';$autoSource['rows']=array();
    foreach (array('AUTO-A','AUTO-B','AUTO-C','AUTO-D','AUTO-Z') as $code) {
        $r=paymentFixture($uuid);$r['Order ID']='#'.$code;$r['Workflow ID']='workflow-'.$code;$r['Order Date']='2/1/27';$r['Payout reference ID']='AUTO-PAYOUT';$autoSource['rows'][]=$r;
    }
    $autoBatch=$service->import(1,$autoSource,$profile);$autoId=$service->settlements(0,0,'2027-02-01','2027-02-07')[0]['rowid'];
    foreach (array(301=>'AUTO-A',302=>'AUTO-B',303=>'AUTO-B',304=>'AUTO-C',305=>'AUTO-Z') as $invoiceId=>$code) {
        $amount=$invoiceId===304 ? '15.21' : '15.20';
        sql("INSERT INTO ".MAIN_DB_PREFIX."facture VALUES ($invoiceId,42,'AUTO-$invoiceId','','',$amount,'2027-02-01',8,1,0,'EUR')");
        $props=$db->escape(json_encode(array('store'=>2,'properties'=>array(74=>array(strtolower($code))))));
        sql("INSERT INTO ".MAIN_DB_PREFIX."facture_extrafields (fk_object,zs_sale_properties) VALUES ($invoiceId,'$props')");
    }
    $plan=$service->automaticSalesPlan($autoId);
    check(array_column($plan,'state')===array('ready','duplicate','amount','noapprox','ready'),'Exact normalized code/date/amount plans; duplicates and differences remain open');
    $conf->global->KREAEATS_UBER_PROPERTY_ID=88;
    check(in_array($service->automaticSalesPlan($autoId)[1]['state'],array('suggested','ambiguous','noapprox'),true),'Only configured source property is eligible');
    $conf->global->KREAEATS_UBER_PROPERTY_ID=74;$sourceEnabled=false;
    check($service->automaticSales($autoId)===0 && count($service->links($autoId))===0,'Inactive DoliZSynch never uses Uber codes');
    $sourceEnabled=true;
    rejects(fn()=>$other->automaticSales($autoId),'KreaEatsNotFound');
    $restricted->socid=0;
    rejects(fn()=>$restrictedService->automaticSales($autoId),'KreaEatsForbidden');
    class AutoFailureDb {
        private $db;private $auditCount=0;
        public function __construct($db){$this->db=$db;}
        public function __call($name,$args){return $this->db->$name(...$args);}
        public function query($sql){if(strpos($sql,'INSERT INTO '.MAIN_DB_PREFIX.'kreaeats_audit')===0 && ++$this->auditCount===2){return false;}return $this->db->query($sql);}
    }
    $failing=new KreaEatsService(new AutoFailureDb($db),$user,42);
    rejects(fn()=>$failing->automaticSales($autoId),'KreaEatsDatabaseError');
    check(count($service->links($autoId))===0 && count($service->history($autoId))===0,'Second allocation failure rolls back all payout allocations and audit events');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'facture ORDER BY rowid');$invoicesBefore=array();while($r=$db->fetch_array($q)){$invoicesBefore[]=$r;}
    check($service->automaticSalesBatch($autoBatch)===array('matched'=>2,'failed'=>0,'skipped'=>false),'Import batch runs eligible matches');
    check($service->automaticSales($autoId)===0 && count($service->links($autoId))===2,'Repeat execution is idempotent');
    check($service->summary($service->settlement($autoId))['allocated']['sale']===3040,'Automatic matches allocate exact invoice totals only');
    check(count($service->history($autoId))===2,'Each automatic association has audit evidence');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'facture ORDER BY rowid');$invoicesAfter=array();while($r=$db->fetch_array($q)){$invoicesAfter[]=$r;}
    check($invoicesBefore===$invoicesAfter,'Automatic matching leaves native invoices unchanged');
    $autoLink=$service->links($autoId)[0];$service->unlink($autoId,$autoLink['rowid'],'Reviewed automatic association');
    check($service->automaticSales($autoId)===0 && $service->automaticSalesPlan($autoId)[1]['state']==='manual','Removed automatic association is not recreated');
    sql('UPDATE '.MAIN_DB_PREFIX.'facture SET total_ttc=15.21 WHERE rowid=305');
    rejects(fn()=>$service->automaticSales($autoId),'KreaEatsAutoStale');
    sql('UPDATE '.MAIN_DB_PREFIX.'facture SET total_ttc=15.20 WHERE rowid=305');
    check($restrictedService->automaticSalesBatch($autoBatch)['skipped']===true,'Import-only users cannot auto allocate');
    check($service->automaticSalesPeriod('2027-02-01','2027-02-07')['matched']===0,'Period rerun preserves completed and removed associations');
    $bankSource=$new;$bankSource['meta']['id']='auto-bank';$bankSource['meta']['start_date']='2027-03-01';$bankSource['meta']['end_date']='2027-03-07';
    $r=paymentFixture($uuid);$r['Order Date']='3/1/27';$r['Payout Date']='3/8/27';$r['Payout reference ID']='BANK-PAYOUT-123';$bankSource['rows']=array($r);
    $bankBatch=$service->import(1,$bankSource,$profile);$bankId=$service->settlements(0,0,'2027-03-01','2027-03-07')[0]['rowid'];
    sql("INSERT INTO ".MAIN_DB_PREFIX."bank VALUES (401,'UBER BANK-PAYOUT-123','',12.35,'2027-03-09',8),(402,'UBER BANK-PAYOUT-123','',12.35,'2027-03-09',9),(403,'Unrelated deposit','',12.35,'2027-03-09',7)");
    check($service->automaticBankPlan($bankId)['state']==='notfound','Bank plan rejects foreign company, wrong currency/account and amount-only matches');
    sql("INSERT INTO ".MAIN_DB_PREFIX."bank VALUES (404,'UBER BANK-PAYOUT-123','',12.35,'2027-03-09',7),(405,'UBER BANK-PAYOUT-123','',99.00,'2027-03-09',7)");
    check($service->automaticBank($bankId)===0 && $service->automaticBankPlan($bankId)['state']==='duplicate','Duplicate bank references reject even when only one amount matches');
    sql('DELETE FROM '.MAIN_DB_PREFIX.'bank WHERE rowid=405');
    for ($n=500;$n<560;$n++) { sql("INSERT INTO ".MAIN_DB_PREFIX."bank VALUES ($n,'UBER BANK-PAYOUT-123X','',12.35,'2027-03-09',7)"); }
    check($service->automaticBankPlan($bankId)['state']==='ready','All candidate pages are searched and longer reference tokens rejected');
    $duplicateSource=$bankSource;$duplicateSource['meta']['id']='duplicate-bank-ref';$duplicateSource['meta']['start_date']='2027-04-01';$duplicateSource['meta']['end_date']='2027-04-07';$duplicateSource['rows'][0]['Order Date']='4/1/27';
    rejects(fn()=>$service->import(1,$duplicateSource,$profile),'KreaEatsPayoutAlreadyImported');
    $sourceEnabled=false;
    check($service->automaticBankPlan($bankId)['state']==='ready','Bank matching works without DoliZSynch');
    rejects(fn()=>$other->automaticBank($bankId),'KreaEatsNotFound');
    rejects(fn()=>$restrictedService->automaticBank($bankId),'KreaEatsForbidden');
    check($restrictedService->automaticBankBatch($bankBatch)['skipped']===true,'Import-only users cannot associate receipts');
    class BankFailureDb {
        private $db;
        public function __construct($db){$this->db=$db;}
        public function __call($name,$args){return $this->db->$name(...$args);}
        public function query($sql){if(strpos($sql,'INSERT INTO '.MAIN_DB_PREFIX.'kreaeats_audit')===0){return false;}return $this->db->query($sql);}
    }
    $bankFailure=new KreaEatsService(new BankFailureDb($db),$user,42);
    rejects(fn()=>$bankFailure->automaticBank($bankId),'KreaEatsDatabaseError');
    check(count($service->links($bankId))===0 && count($service->history($bankId))===0,'Audit failure rolls back bank allocation');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'bank ORDER BY rowid');$bankBefore=array();while($r=$db->fetch_array($q)){$bankBefore[]=$r;}
    check($service->automaticBankBatch($bankBatch)===array('matched'=>1,'failed'=>0,'skipped'=>false),'Imported payouts associate eligible receipts');
    check($service->automaticBankPeriod('2027-03-01','2027-03-07')['matched']===0,'Bank repeat run is idempotent');
    check($service->automaticBankPlan($bankId)['state']==='matched' && $service->summary($service->settlement($bankId))['allocated']['bank']===1235,'Exact bank coverage is persisted');
    check($service->summary($service->settlement($bankId))['state']!=='matched','Bank match alone never completes sales and fee reconciliation');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'bank ORDER BY rowid');$bankAfter=array();while($r=$db->fetch_array($q)){$bankAfter[]=$r;}
    check($bankBefore===$bankAfter,'Native bank movements remain unchanged');
    sql("UPDATE ".MAIN_DB_PREFIX."bank SET amount=12.36 WHERE rowid=404");
    check($service->automaticBankPlan($bankId)['state']==='stale','Changed bank evidence is shown as stale');
    rejects(fn()=>$service->automaticBank($bankId),'KreaEatsAutoStale');
    sql("UPDATE ".MAIN_DB_PREFIX."bank SET amount=12.35 WHERE rowid=404");
    $bankLink=$service->links($bankId)[0];$service->unlink($bankId,$bankLink['rowid'],'Removed after receipt review');
    $invoiceUser = new TestUser();
    $invoiceUser->denied = array('banque.lire');
    check((new KreaEatsService($db,$invoiceUser,42))->history($bankId) === array() && count($service->history($bankId)) === 2, 'Bank allocation and removal remain visible only with bank permission');
    check($service->automaticBank($bankId)===0 && $service->automaticBankPlan($bankId)['state']==='manual','Removed bank associations stay removed');
    $sourceEnabled=true;
    $approxSource=$new;$approxSource['meta']['id']='approximate-sales';$approxSource['meta']['start_date']='2027-05-01';$approxSource['meta']['end_date']='2027-05-07';$approxSource['rows']=array();
    foreach(array('APPROX-A'=>'20:15:00','APPROX-B'=>'21:15:00') as $code=>$time){$r=paymentFixture($uuid);$r['Order ID']=$code;$r['Workflow ID']=$code;$r['Order Date']='5/1/27';$r['Payout reference ID']='APPROX-PAYOUT';$r['Order Accept Time']=$time;$approxSource['rows'][]=$r;}
    $approxBatch=$service->import(1,$approxSource,$profile);$approxId=$service->settlements(0,0,'2027-05-01','2027-05-07')[0]['rowid'];
    foreach(array(601=>42,602=>42,603=>77) as $invoiceId=>$entity){sql("INSERT INTO ".MAIN_DB_PREFIX."facture VALUES ($invoiceId,$entity,'APPROX-$invoiceId','','',15.20,'2027-05-01',8,1,0,'EUR')");$time=$invoiceId===602?'21:13:00':'20:12:00';sql("INSERT INTO ".MAIN_DB_PREFIX."facture_extrafields (fk_object,invoice_date_time) VALUES ($invoiceId,'2027-05-01 $time')");}
    $sourceEnabled=false;
    $plan=$service->automaticSalesPlan($approxId);
    check($plan[1]['state']==='ready' && $plan[1]['target']['rowid']==601 && $plan[2]['target']['rowid']==602,'Unique date/time/amount fallback works without source codes or DoliZSynch');
    check($plan[1]['method']==='approximate' && count($plan[1]['suggestions'])===2,'Fallback exposes ranked alternatives with method and score');
    rejects(fn()=>$other->automaticSales($approxId),'KreaEatsNotFound');
    rejects(fn()=>$restrictedService->automaticSales($approxId),'KreaEatsForbidden');
    $failingApprox=new KreaEatsService(new AutoFailureDb($db),$user,42);
    rejects(fn()=>$failingApprox->automaticSales($approxId),'KreaEatsDatabaseError');
    check(count($service->links($approxId))===0 && count($service->history($approxId))===0,'Fallback rolls back all allocations when the second audit fails');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'facture ORDER BY rowid');$nativeBefore=array();while($r=$db->fetch_array($q))$nativeBefore[]=$r;
    check($service->automaticSalesBatch($approxBatch)['matched']===2,'Import batch allocates clear fallback matches');
    check($service->automaticSales($approxId)===0,'Fallback rerun is idempotent');
    $summary=$service->summary($service->settlement($approxId));check($summary['allocated']['sale']===3040 && $summary['state']!=='stale','Fallback metadata does not mark unchanged native invoices stale');
    $link=$service->links($approxId)[0];$snapshot=json_decode($link['snapshot_json'],true);
    check($snapshot['_matching']['sale_time']==='2027-05-01 20:12:00' && $snapshot['_matching']['seconds']===180,'Fallback audit snapshot retains the original timestamp and time difference');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'facture ORDER BY rowid');$nativeAfter=array();while($r=$db->fetch_array($q))$nativeAfter[]=$r;
    check($nativeBefore===$nativeAfter,'Fallback does not change invoice financial records');
    sql("UPDATE ".MAIN_DB_PREFIX."facture_extrafields SET invoice_date_time='2027-05-01 20:13:00' WHERE fk_object=601");
    check($service->summary($service->settlement($approxId))['state']==='stale','Changed POS timestamp invalidates approximate evidence');
    rejects(fn()=>$service->automaticSales($approxId),'KreaEatsAutoStale');
    sql("UPDATE ".MAIN_DB_PREFIX."facture_extrafields SET invoice_date_time='2027-05-01 20:12:00' WHERE fk_object=601");
    $service->unlink($approxId,$link['rowid'],'Review approximate association');
    check($service->automaticSales($approxId)===0 && $service->automaticSalesPlan($approxId)[1]['state']==='manual','Removed approximate association stays removed');
    $sourceEnabled=true;
    rejects(fn()=>$service->saveUberPaymentMethod(-1),'KreaEatsForbidden');
    rejects(fn()=>$service->saveUberPaymentMethod(999),'KreaEatsInvalidPaymentMethod');
    $user->admin=0;
    rejects(fn()=>$service->saveUberPaymentMethod(0),'KreaEatsForbidden');
    $user->admin=1;
    // Reverse matching is configured, entity-scoped and independent of source codes.
    check($service->unmatchedUberSales($approxId)['state']==='unconfigured','Reverse check explicitly requires configuration');
    $conf->global->KREAEATS_UBER_PAYMENT_METHOD_ID=157;
    sql("INSERT INTO ".MAIN_DB_PREFIX."paiement VALUES (1,42,157),(2,77,157),(3,42,9)");
    sql("INSERT INTO ".MAIN_DB_PREFIX."paiement_facture VALUES (601,1,15.20),(602,1,15.20),(603,2,15.20)");
    $reverse=$service->unmatchedUberSales($approxId);
    check(array_column($reverse['rows'],'rowid')==array(601),'Unlinked invoice returns; existing other invoice and foreign entity excluded');
    $user->denied=array('societe.client.voir');
    check(!$service->unmatchedUberSales($approxId)['rows'],'Reverse sales obey salesperson visibility');
    $user->denied=array();
    sql("UPDATE ".MAIN_DB_PREFIX."paiement SET entity=77 WHERE rowid=1");
    check(!$service->unmatchedUberSales($approxId)['rows'],'Foreign payment cannot declare a local invoice as Uber');
    sql("UPDATE ".MAIN_DB_PREFIX."facture SET fk_mode_reglement=157 WHERE rowid=601");
    check(count($service->unmatchedUberSales($approxId)['rows'])===1,'Native invoice payment method also declares Uber');
    $sourceEnabled=false;
    check(count($service->unmatchedUberSales($approxId)['rows'])===1,'Reverse payment declaration works without DoliZSynch');
    for($i=10000;$i<10055;$i++){sql("INSERT INTO ".MAIN_DB_PREFIX."facture VALUES ($i,42,'REVERSE-$i','','',15.20,'2027-05-01',8,1,0,'EUR')");sql("UPDATE ".MAIN_DB_PREFIX."facture SET fk_mode_reglement=157 WHERE rowid=$i");}
    check(count($service->unmatchedUberSales($approxId)['rows'])===56,'Reverse scan includes all native pages');
    check($service->candidateCount('sale',$service->store(1),'',array('start'=>'2027-05-01','end'=>'2027-05-01','unmatched_uber'=>true,'offset'=>50))===56,'Candidate count covers all pages with identical filters');
    check($service->candidateCount('sale',$service->store(1),'REVERSE-1000',array('start'=>'2027-05-01','end'=>'2027-05-01'))===10,'Filtered candidate total respects the search');
    // Native product ownership and cost permission are independent of invoice visibility.
    sql("UPDATE ".MAIN_DB_PREFIX."facture SET total_ht=13.45 WHERE rowid=602");
    sql("INSERT INTO ".MAIN_DB_PREFIX."product VALUES (1,43,'COST','Shared cost',2.50,3.00),(2,77,'PRIVATE','Foreign cost',1.00,2.00)");
    sql("INSERT INTO ".MAIN_DB_PREFIX."facturedet VALUES (1,602,1,2,0,0,0,15.20)");
    $s=$service->settlement($approxId);$rows=json_decode($s['evidence_json'],true);
    $cost=$service->saleProfitability($s,$rows,$service->summary($s));
    check($cost['orders'][2]['known_cost']===500 && $cost['profit']===(int)$s['net']-500 && $cost['partial'],'Payout profit deducts known costs and exposes unmatched cost coverage');
    $business=$service->dashboard('2027-05-01','2027-05-07');
    check($business['profitability']['costs']['profit']===$business['net']-$business['profitability']['costs']['known_cost'] && $business['profitability']['costs']['partial'],'General dashboard uses the same payout-minus-costs formula');
    sql("UPDATE ".MAIN_DB_PREFIX."facturedet SET fk_product=2 WHERE rowid=1");
    $cost=$service->saleProfitability($s,$rows,$service->summary($s));
    check($cost['orders'][2]['partial'] && $cost['orders'][2]['missing'][0]['id']===0,'Foreign product cost and reference stay hidden');
    check($cost['missing_products'][0]['id']===0 && $cost['missing_products'][0]['ref']==='', 'Dashboard cost blockers cannot expose foreign products');
    $user->denied=array('margins.liretous');
    check($service->saleProfitability($s,$rows,$service->summary($s))['state']==='forbidden','Costs require native margin permission');
    $user->denied=array();
    sql("UPDATE ".MAIN_DB_PREFIX."facturedet SET fk_product=1,total_ttc=15.20 WHERE rowid=1");
    sql("INSERT INTO ".MAIN_DB_PREFIX."facturedet VALUES (2,601,1,1,0,0,0,15.20),(3,601,1,99,0,0,0,0),(4,603,1,99,0,0,0,200),(5,601,2,1,0,0,0,10)");
    $a=$service->salesAnalytics('2027-05-01','2027-05-01');
    check($a['invoices']===57 && $a['sales']===86640 && $a['average']===1520,'Analytics counts declared and associated invoices once with entity isolation');
    check(count($a['products'])===1 && (int)$a['products'][0]['quantity']===3 && $a['products'][0]['amount']===3040,'Product ranking excludes free components, foreign invoices and foreign products');
    check(count($a['days'])===1 && $a['days'][0]['sales']===86640,'Native trend uses the same eligible invoices');
    $conf->global->KREAEATS_UBER_PAYMENT_METHOD_ID=0;
    check($service->salesAnalytics('2027-05-01','2027-05-01')['invoices']===1,'No configured payment method falls back only to active associations');
    $user->denied=array('societe.client.voir');
    check($service->salesAnalytics('2027-05-01','2027-05-01')['invoices']===0,'Analytics obeys salesperson access');
    $user->denied=array('produit.lire');
    $a=$service->salesAnalytics('2027-05-01','2027-05-01');
    check(!$a['can_products'] && !$a['products'] && $a['invoices']===1,'Invoice analytics cannot expose products without product permission');
    $user->denied=array();
    check($service->salesAnalytics('2027-01-01','2027-12-31')['monthly'],'Long periods use monthly chart buckets');
    rejects(fn()=>$service->salesAnalytics('2027-05-02','2027-05-01'),'KreaEatsInvalidPeriod');
    $conf->global->KREAEATS_UBER_PAYMENT_METHOD_ID=157;
    sql("UPDATE ".MAIN_DB_PREFIX."paiement SET entity=42 WHERE rowid=1");
    sql("INSERT INTO ".MAIN_DB_PREFIX."paiement_facture VALUES (601,1,2.00)");
    check($service->salesAnalytics('2027-05-01','2027-05-01')['invoices']===57,'Multiple payment links and evidence do not duplicate an invoice');
    sql("INSERT INTO ".MAIN_DB_PREFIX."product VALUES (3,42,'HIGH','High value',1,1)");
    sql("INSERT INTO ".MAIN_DB_PREFIX."facturedet VALUES (6,601,3,1,1,0,0,50.00)");
    check((int)$service->salesAnalytics('2027-05-01','2027-05-01','amount')['products'][0]['rowid']===3 && (int)$service->salesAnalytics('2027-05-01','2027-05-01','quantity')['products'][0]['rowid']===1,'Ranking switches between units and value');
    check(!$service->salesAnalytics('2027-05-02','2027-05-02')['products'],'Product ranking respects the requested date interval');
    check($service->salesAnalytics('2027-05-01','2027-05-01','amount DESC; DROP')['metric']==='amount','Product sort is whitelisted');
    $feeSource=$bankSource;$feeSource['meta']['id']='auto-fee';$feeSource['meta']['start_date']='2027-06-01';$feeSource['meta']['end_date']='2027-06-07';$feeSource['rows'][0]['Order Date']='6/1/27';$feeSource['rows'][0]['Payout reference ID']='FEE-PAYOUT-567';
    $service->import(1,$feeSource,$profile);$feeId=$service->settlements(0,0,'2027-06-01','2027-06-07')[0]['rowid'];
    $feeAmount=KreaEatsReport::money(-(int)$service->settlement($feeId)['fees']);
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture_fourn VALUES (701,77,'FEE-PAYOUT-567','','',".$feeAmount.",'2027-06-08',9,1,0,'EUR'),(702,42,'FEE-PAYOUT-567','','',".$feeAmount.",'2027-06-08',99,1,0,'EUR'),(703,42,'UNRELATED','','',".$feeAmount.",'2027-06-08',9,1,0,'EUR')");
    check($service->automaticFees($feeId)===0,'Fee automation rejects foreign entity, wrong supplier and amount-only matches');
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture_fourn VALUES (704,42,'FEE-PAYOUT-567','','',".$feeAmount.",'2027-06-08',9,1,0,'EUR'),(705,42,'FEE-PAYOUT-567','','',999,'2027-06-08',9,1,0,'EUR')");
    check($service->automaticFees($feeId)===0,'Duplicate fee reference rejects even if only one amount matches');
    sql('DELETE FROM '.MAIN_DB_PREFIX.'facture_fourn WHERE rowid=705');
    rejects(fn()=>$other->automaticFees($feeId),'KreaEatsNotFound');
    rejects(fn()=>$restrictedService->automaticFees($feeId),'KreaEatsForbidden');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'facture_fourn ORDER BY rowid');$feeBefore=array();while($r=$db->fetch_array($q)){$feeBefore[]=$r;}
    check($service->automaticFees($feeId)===1,'Unique exact supplier fee associated');
    check($service->automaticFees($feeId)===0,'Repeated fee automation is idempotent');
    $q=$db->query('SELECT * FROM '.MAIN_DB_PREFIX.'facture_fourn ORDER BY rowid');$feeAfter=array();while($r=$db->fetch_array($q)){$feeAfter[]=$r;}
    check($feeBefore===$feeAfter,'Automatic fee match leaves native supplier invoices unchanged');
    $feeLink=$service->links($feeId)[0];$service->unlink($feeId,$feeLink['rowid'],'Operator rejected fee link');
    check($service->automaticFees($feeId)===0,'Removed fee association is never recreated');
    $fragmentSource = $bankSource;
    $fragmentSource['meta']['id'] = 'fragment-first';
    $fragmentSource['meta']['start_date'] = '2028-01-01'; $fragmentSource['meta']['end_date'] = '2028-01-07';
    $fragmentSource['rows'] = array(paymentFixture($uuid));
    $fragmentSource['rows'][0]['Order Date'] = '12/31/27';
    $fragmentSource['rows'][0]['Payout Date'] = '1/15/28';
    $fragmentSource['rows'][0]['Payout reference ID'] = 'SPLIT-PAYOUT-890';
    $firstBatch = $service->import(1, $fragmentSource, $profile);
    $firstId = $service->settlements(0, 0, '2027-12-31', '2028-01-07')[0]['rowid'];
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture VALUES (810,42,'FRAGMENT-SALE','','',15.20,'2027-12-31',8,1,0,'EUR')");
    $service->allocate($firstId, 'sale', 810, 1520, 'Confirmed original source sale', $hash('sale', 810), 1, bin2hex(random_bytes(16)));
    $firstEvidence = $service->settlement($firstId); $firstLinks = $service->links($firstId);
    $fragmentSource['meta']['id'] = 'fragment-next';
    $fragmentSource['meta']['start_date'] = '2028-01-08'; $fragmentSource['meta']['end_date'] = '2028-01-14';
    $fragmentSource['rows'][0]['Order ID'] = 'FRAGMENT-NEXT'; $fragmentSource['rows'][0]['Workflow ID'] = 'fragment-workflow';
    $fragmentSource['rows'][0]['Order Date'] = '1/8/28';
    $nextBatch = $service->import(1, $fragmentSource, $profile);
    check($nextBatch !== $firstBatch && $service->import(1, $fragmentSource, $profile) === $nextBatch, 'Disjoint payout fragments import and retry without duplicate batches');
    check($service->settlement($firstId) === $firstEvidence && $service->links($firstId) === $firstLinks, 'Original evidence and sale associations remain immutable');
    $nextId = $service->settlements(0, 0, '2028-01-08', '2028-01-14')[0]['rowid'];
    sql("INSERT INTO ".MAIN_DB_PREFIX."bank VALUES (813,'UBER SPLIT-PAYOUT-890','',12.35,'2028-01-16',7)");
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture_fourn VALUES (814,42,'SPLIT-PAYOUT-890','','',3.60,'2028-01-16',9,1,0,'EUR')");
    check($service->automaticBankPlan($nextId)['state'] === 'duplicate' && $service->automaticBank($nextId) === 0 && $service->automaticFees($nextId) === 0, 'Split payouts cannot automatically claim a whole bank receipt or supplier invoice');
    $fragmentSource['meta']['id'] = 'fragment-duplicate';
    $fragmentSource['meta']['start_date'] = '2028-01-15'; $fragmentSource['meta']['end_date'] = '2028-01-21';
    $beforeBatches = $service->batches(1);
    rejects(fn()=>$service->import(1, $fragmentSource, $profile), 'KreaEatsPayoutAlreadyImported');
    check($service->batches(1) === $beforeBatches, 'Duplicate payout movements roll back without importing partial evidence');
    $service->review($firstId, 'Reviewed complete payout evidence');
    $fragmentSource['rows'][0]['Order ID'] = 'FRAGMENT-THIRD'; $fragmentSource['rows'][0]['Workflow ID'] = 'third-workflow';
    $fragmentSource['rows'][0]['Order Date'] = '1/15/28';
    rejects(fn()=>$service->import(1, $fragmentSource, $profile), 'KreaEatsPayoutAlreadyImported');
    $futureSource = $fragmentSource; $futureSource['rows'][0]['Order Date'] = '1/22/28';
    rejects(fn()=>$service->import(1, $futureSource, $profile), 'KreaEatsReportDateOutsidePeriod');
    $capacitySource = $fragmentSource;
    $capacitySource['meta']['id'] = 'capacity-refund'; $capacitySource['meta']['start_date'] = '2028-02-01'; $capacitySource['meta']['end_date'] = '2028-02-07';
    $positive = array_fill_keys(KreaEatsPayment::COLUMNS, '0');
    $positive = array_replace($positive, array('Order ID'=>'CAPACITY-ORDER','Workflow ID'=>'capacity-workflow','Store UUID'=>$uuid,'Currency Code'=>'EUR','Order Date'=>'2/1/28','Payout Date'=>'2/8/28','Payout reference ID'=>'CAPACITY-PAYOUT','Sales (incl. VAT)'=>'50.00','Total Order (incl VAT)'=>'50.00','Total payout'=>'50.00'));
    $negative = array_replace($positive, array('Order ID'=>'CAPACITY-REFUND','Workflow ID'=>'capacity-refund-workflow','Order Status'=>'Refund','Sales (incl. VAT)'=>'0','Chargeback Amount (incl. VAT)'=>'-5.00','Total Order (incl VAT)'=>'-5.00','Total payout'=>'-5.00'));
    $capacitySource['rows'] = array($positive,$negative);
    $capacityBatch = $service->import(1,$capacitySource,$profile);
    $capacityId = $service->settlements(0,0,'2028-02-01','2028-02-07')[0]['rowid'];
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture VALUES (820,42,'CAPACITY-SALE','CAPACITY-ORDER','',50.00,'2028-02-01',8,1,0,'EUR')");
    sql("INSERT INTO ".MAIN_DB_PREFIX."facture_extrafields (fk_object,zs_sale_properties) VALUES (820,'{\"store\":2,\"properties\":{\"74\":[\"CAPACITY-ORDER\"]}}')");
    $sourceEnabled = true; $conf->global->KREAEATS_UBER_PROPERTY_ID = 74;
    $capacityPlan = $service->automaticSalesPlan($capacityId);
    check($capacityPlan[1]['state']==='capacity' && $capacityPlan[2]['state']==='refund','Refund-netted payout caps remain visible in the read-only sales plan');
    check($service->automaticSales($capacityId)===0 && !$service->links($capacityId) && !$service->history($capacityId),'Over-capacity sales plans do not choose arbitrary partial matches or create failed bulk writes');
    rejects(fn()=>$service->allocate($capacityId,'sale',820,5000,'Protected payout capacity',$hash('sale',820),1,bin2hex(random_bytes(16))),'KreaEatsOverAllocated');

    // A financing value late in the export must reject the entire batch before any evidence is saved.
    $financing = $source;
    $financing['meta'] = array_replace($source['meta'], array('id'=>'financing', 'start_date'=>'2028-05-01', 'end_date'=>'2028-05-28'));
    $financing['rows'] = array();
    $payment = array_replace(paymentFixture($uuid), array('Order Date'=>'5/2/28', 'Payout Date'=>'5/9/28', 'Payout reference ID'=>'FINANCING-TEST', 'Financing Payments'=>'0.00'));
    $financing['columns'] = array_keys($payment);
    for ($i=1; $i<=201; $i++) {
        $financing['rows'][] = array_replace($payment, array('Order ID'=>'ORDER-'.$i, 'Workflow ID'=>'workflow-'.$i));
    }
    $financing['rows'][200]['Financing Payments'] = '-0.01';
    $financing['hash'] = hash('sha256', json_encode($financing['rows'], JSON_THROW_ON_ERROR));
    $beforeBatches = $service->batches(1);
    rejects(fn()=>$service->import(1, $financing, $profile), 'KreaEatsUnknownSchema');
    check($service->batches(1) === $beforeBatches, 'Nonzero financing on the last row leaves no partial import');

    $financing['rows'][200]['Financing Payments'] = '0';
    $financing['hash'] = hash('sha256', json_encode($financing['rows'], JSON_THROW_ON_ERROR));
    $financingBatch = $service->import(1, $financing, $profile);
    check($service->import(1, $financing, $profile) === $financingBatch && count($service->batches(1)) === count($beforeBatches)+1, 'Zero financing retries reuse the batch');
    $payouts = $service->settlements(1, 0, '2028-05-01', '2028-05-28');
    check(count($payouts) === 1 && (int) $payouts[0]['net'] === 201*1235, 'Every movement contributes once to the payout');
    $payoutId = $payouts[0]['rowid'];
    $entries = json_decode($service->settlement($payoutId)['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
    check(array_column($entries, 'raw') === $financing['rows'] && array_column($entries, 'source_row') === range(1, 201), 'Financing evidence retains raw values and positions');
    check($service->provenance($payoutId)['source_hash'] === $financing['hash'], 'Financing report retains its source hash');
    require __DIR__.'/orders.php';
    echo "$checks checks passed, including real Dolibarr MySQLi/MariaDB integration.\n";
} finally {
    $db->rollback();
    foreach (array_reverse($created) as $table) { if (strpos($table,MAIN_DB_PREFIX)!==0) {throw new RuntimeException('Unsafe cleanup');} $db->query('DROP TABLE IF EXISTS '.$table); }
    $db->close();
}
