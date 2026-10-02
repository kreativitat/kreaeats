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
    public $bankCalls=0;
    public function automaticBankBatch($id) {$this->bankCalls++;return array("matched"=>1,"failed"=>0,"skipped"=>false);}
    public $imports=0;public $autoCalls=0;
    public function automaticSalesBatch($id) {$this->autoCalls++;return array("matched"=>2,"failed"=>0,"skipped"=>false);}
    public function store($id) { if ($id!==7) {throw new RuntimeException('KreaEatsNotFound');} return array('entity'=>42,'store_uuid'=>'store-test'); }
    public function import($id,$source,$mapping) {$this->imports++;return 5;}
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
syncFail(fn()=>$sync->request(7,'2026-08-01','2026-09-01'),'KreaEatsInvalidPeriod');
syncCheck($client->requests===0);
syncCheck($sync->request(7,'2026-09-01','2026-09-07')['state']==='pending' && $service->imports===0);
$key=$client->key;$sync->request(7,'2026-09-01','2026-09-07');syncCheck($client->key===$key);
$client->reports=array($client->meta);$before=$client->requests;$sync->request(7,'2026-09-01','2026-09-07');syncCheck($client->requests===$before);
$client->meta['state']='complete';$client->meta['sections']=array(array('section_id'=>'one'));
syncCheck($sync->collect(7,'demo')['state']==='imported' && $service->imports===1);
$client->meta['sections'][]=array('section_id'=>'two');syncFail(fn()=>$sync->collect(7,'demo'),'KreaEatsUnknownSchema');syncCheck($service->imports===1);syncCheck($service->autoCalls===1);syncCheck($service->bankCalls===1);
$client->meta['entity']=77;syncFail(fn()=>$sync->collect(7,'demo'),'KreaEatsForbidden');
echo "$checks synchronization checks passed.\n";
