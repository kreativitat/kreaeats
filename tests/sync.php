<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/class/kreaeatsreport.class.php';
require dirname(__DIR__).'/class/kreaeatssync.class.php';
class SyncService {
    public $coverage=array();public $importError='';
    public function importCoverage($id) { $this->store($id);return $this->coverage; }
    public $bankCalls=0;
    public function automaticBankBatch($id) {$this->bankCalls++;return array("matched"=>1,"failed"=>0,"skipped"=>false);}
    public $imports=0;public $autoCalls=0;
    public function automaticSalesBatch($id) {$this->autoCalls++;return array("matched"=>2,"failed"=>0,"skipped"=>false);}
    public function store($id) { if ($id!==7) {throw new RuntimeException('KreaEatsNotFound');} return array('entity'=>42,'store_uuid'=>'store-test'); }
    public function import($id,$source,$mapping) {if($this->importError)throw new RuntimeException($this->importError);$this->imports++;return 5;}
}
class SyncClient {
    public $requests=0;public $collections=0;public $key='';public $reports=array();public $meta;
    public function reports($store) {return $this->reports;}
    public function requestReport($store,$start,$end,$key) {$this->requests++;$this->key=$key;return array('id'=>'demo');}
    public function get($path) {return $this->meta;}
    public function collect($id,$store) {$this->collections++;return $this->meta;}
    public function section($id,$section,$store) {return array('rows'=>array());}
}
$service=new SyncService();$client=new SyncClient();$sync=new KreaEatsSync($service,$client);
$client->meta=array('id'=>'demo','entity'=>42,'store_id'=>'store-test','report_type'=>'PAYMENT_DETAILS_REPORT','start_date'=>'2026-09-01','end_date'=>'2026-09-07','state'=>'pending','sections'=>array());
$checks=0;
function syncCheck($ok){global $checks;if(!$ok)throw new RuntimeException('Sync check failed');$checks++;}
function syncFail($call,$key){try{$call();}catch(RuntimeException $e){syncCheck($e->getMessage()===$key);return;}throw new RuntimeException('Expected rejection');}
syncFail(fn()=>$sync->request(8,'2026-09-01','2026-09-07'),'KreaEatsNotFound');
syncFail(fn()=>$sync->request(7,'2026-09-07','2026-09-01'),'KreaEatsInvalidPeriod');
syncFail(fn()=>$sync->request(7,'2025-01-01','2025-07-02'),'KreaEatsInvalidPeriod');
syncCheck($client->requests===0);
syncCheck($sync->request(7,'2026-09-01','2026-09-07')['state']==='pending' && $service->imports===0);
$key=$client->key;$sync->request(7,'2026-09-01','2026-09-07');syncCheck($client->key===$key);
$client->reports=array($client->meta);$before=$client->requests;$sync->request(7,'2026-09-01','2026-09-07');syncCheck($client->requests===$before);
$client->meta['state']='complete';$client->meta['sections']=array(array('section_id'=>'one'));
syncCheck($sync->collect(7,'demo')['state']==='imported' && $service->imports===1);
$client->meta['sections'][]=array('section_id'=>'two');syncFail(fn()=>$sync->collect(7,'demo'),'KreaEatsUnknownSchema');syncCheck($service->imports===1);syncCheck($service->autoCalls===1);syncCheck($service->bankCalls===1);
$client->meta['entity']=77;syncFail(fn()=>$sync->collect(7,'demo'),'KreaEatsForbidden');
// Six calendar months, leap years, and gap coverage have no missing or duplicated dates.
syncCheck(KreaEatsSync::shiftMonths('2024-08-31',-6)==='2024-02-29');
syncCheck(KreaEatsSync::shiftMonths('2025-08-31',-6)==='2025-02-28');
syncCheck(count($sync->plan(7,'2025-02-28','2025-08-31'))>1);
$plan=$sync->plan(7,'2025-01-01','2025-07-01');
$cursor='2025-01-01';
foreach($plan as $part){
    syncCheck($part['start']===$cursor && (new DateTimeImmutable($part['start']))->diff(new DateTimeImmutable($part['end']))->days<30);
    $cursor=(new DateTimeImmutable($part['end']))->modify('+1 day')->format('Y-m-d');
}
syncCheck($cursor==='2025-07-02');
syncFail(fn()=>$sync->plan(7,'2025-01-01','2025-07-02'),'KreaEatsInvalidPeriod');
syncFail(fn()=>$sync->plan(7,date('Y-m-d'),date('Y-m-d',strtotime('+1 day'))),'KreaEatsInvalidPeriod');
$service->coverage=array(
 array('rowid'=>1,'date_start'=>'2026-09-21','date_end'=>'2026-09-27','protected'=>1),
 array('rowid'=>2,'date_start'=>'2026-09-28','date_end'=>'2026-09-28','protected'=>0));
$plan=$sync->plan(7,'2026-09-01','2026-09-30');
syncCheck(array_column($plan,'state')===array('request','preserved','preserved','request'));
syncCheck($plan[0]['end']==='2026-09-20' && $plan[3]['start']==='2026-09-29');
$before=$client->requests;$imports=$service->imports;
syncCheck($sync->request(7,'2026-09-21','2026-09-27',true)['state']==='preserved');
syncCheck($client->requests===$before && $service->imports===$imports);
syncCheck($sync->plan(7,'2026-09-01','2026-09-30',true)[2]['refresh']===true);
syncCheck($sync->plan(7,'2026-09-22','2026-09-25',true)[0]['state']==='preserved');
$service->coverage=array(array('rowid'=>3,'date_start'=>'2026-08-01','date_end'=>'2026-09-01','protected'=>0));
syncCheck($sync->plan(7,'2026-08-01','2026-09-01',true)[0]['state']==='preserved');
$client->meta['entity']=42;$client->meta['sections']=array(array('section_id'=>'one'));
$service->coverage=array(array('rowid'=>4,'date_start'=>'2026-09-01','date_end'=>'2026-09-07','protected'=>1));
$service->importError='KreaEatsReviewedPeriod';
syncCheck($sync->collect(7,'demo')['state']==='preserved' && $service->imports===$imports);
$service->importError='KreaEatsOverlappingReport';
syncCheck($sync->collect(7,'demo')['state']==='preserved');
$service->coverage[0]['date_end']='2026-09-03';$before=$client->requests;
$recovery=$sync->collect(7,'demo');syncCheck($recovery['state']==='range' && $client->requests===$before+1 && $service->imports===$imports);
$service->importError='KreaEatsReportChanged';syncFail(fn()=>$sync->collect(7,'demo'),'KreaEatsReportChanged');
echo "$checks synchronization checks passed.\n";
