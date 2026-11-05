<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

require __DIR__.'/sync.php';
require dirname(__DIR__).'/class/kreaeatsautomation.class.php';
class AutomationService extends SyncService {
    public $checks=array();
    public function stores() { return array(array('rowid'=>7,'store_uuid'=>'store-test')); }
    public function batches($id) { return array(array('report_id'=>'already-imported')); }
    public function automaticSalesPeriod($start,$end) {$this->checks[]='sales';return array('matched'=>0,'failed'=>0,'skipped'=>false);}
    public function automaticBankPeriod($start,$end) {$this->checks[]='bank';return array('matched'=>0,'failed'=>0,'skipped'=>false);}
    public function automaticFeesPeriod($start,$end) {$this->checks[]='fees';return array('matched'=>0,'failed'=>0,'skipped'=>false);}
}
$s=new AutomationService();$c=new SyncClient();
$c->meta=array('id'=>'demo','entity'=>42,'store_id'=>'store-test','report_type'=>'PAYMENT_DETAILS_REPORT','start_date'=>'2026-09-01','end_date'=>'2026-09-07','state'=>'pending','sections'=>array());
$c->reports=array($c->meta);
$a=new KreaEatsAutomation($s,$c);$result=$a->run('2026-09-01','2026-09-07');
syncCheck($result['pending']>0 && $s->imports===0 && $c->requests===0);
syncCheck($s->checks===array('sales','bank','fees'));
$c->meta['state']='complete';$c->meta['sections']=array(array('section_id'=>'part'));$c->reports=array($c->meta);
$result=$a->run('2026-09-01','2026-09-07');syncCheck($result['imports']>0 && !$result['errors']);
$s->importError='KreaEatsReportChanged';$result=$a->run('2026-09-01','2026-09-07');syncCheck(count($result['errors'])>0 && count($s->checks)===9);
$s->importError='KreaEatsOverlappingReport';$s->coverage=array(array('date_start'=>'2026-09-01','date_end'=>'2026-09-07','protected'=>1));
$result=$a->run('2026-09-01','2026-09-07');syncCheck($result['preserved']===1 && !$result['errors']);
$c->meta['entity']=77;$result=$a->run('2026-09-01','2026-09-07');syncCheck($result['errors'][0]['code']==='KreaEatsForbidden');
$c->meta['entity']=42;$s->coverage=array();$s->importError='KreaEatsPayoutAlreadyImported';
$result=$a->run('2026-09-01','2026-09-07');
syncCheck(!$result['errors'] && count($result['reviews'])>0 && $result['reviews'][0]['code']==='KreaEatsPayoutAlreadyImported');
$s->importError='KreaEatsUnknownSchema';$result=$a->run('2026-09-01','2026-09-07');
syncCheck(count($result['errors'])>0 && !$result['reviews']);
$s->importError='';$c->meta['state']='unknown';$c->reports=array($c->meta);$requests=$c->requests;
$result=$a->run('2026-09-01','2026-09-07');
syncCheck(!$result['errors'] && $result['reviews'][0]['state']==='unknown' && $result['reviews'][0]['report']==='demo');
syncCheck($c->requests===$requests);
echo "Automation checks passed.\n";
