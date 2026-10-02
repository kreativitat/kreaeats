<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/class/kreaeatsapproxmatch.class.php';
$checks = 0;
function approxCheck($ok) { global $checks; if (!$ok) { throw new RuntimeException('Approximate check failed: '.($checks + 1)); } $checks++; }
$r = array('source_row'=>1, '_uid'=>'1:1', 'order_ref'=>'#ABC12', 'order_date'=>'2026-09-01', 'gross'=>2500, 'difference'=>0, 'raw'=>array('Order Accept Time'=>'20:15:00'));
$t = array('rowid'=>11, 'ref'=>'SALE11', 'document_date'=>'2026-09-01', 'sale_time'=>'2026-09-01 20:12:00', 'amount'=>'25.00', 'available'=>2500);
function approxPlan($rows, $targets, $others=null, $state='notfound', $enabled=true) {
    $strict=array();foreach($rows as $row){$strict[$row['source_row']]=array('state'=>$state,'amount'=>$row['gross'],'source_row'=>$row['source_row']);}
    return KreaEatsApproxMatch::plan($rows,$targets,$strict,$others??$rows,$enabled);
}
approxCheck(approxPlan(array($r),array($t))[1]['state']==='ready');
approxCheck(approxPlan(array($r),array($t),null,'disabled',false)[1]['state']==='ready');
foreach(array('matched','manual','duplicate','amount','difference','refund') as $state){approxCheck(approxPlan(array($r),array($t),null,$state)[1]['state']===$state);}
approxCheck(approxPlan(array($r),array($t+array('uber_codes'=>array('OTHER'))))[1]['state']==='noapprox');
approxCheck(approxPlan(array($r),array(array_replace($t,array('available'=>0))))[1]['state']==='noapprox');
approxCheck(approxPlan(array($r),array(array_replace($t,array('sale_time'=>''))))[1]['state']==='suggested');
approxCheck(approxPlan(array(array_replace($r,array('raw'=>array()))),array($t))[1]['state']==='suggested');
approxCheck(approxPlan(array($r),array(array_replace($t,array('amount'=>'25.20','available'=>2520))))[1]['state']==='suggested');
approxCheck(approxPlan(array($r),array(array_replace($t,array('amount'=>'26.00','available'=>2600))))[1]['state']==='noapprox');
approxCheck(approxPlan(array($r),array(array_replace($t,array('sale_time'=>'2026-09-01 19:15:00'))))[1]['state']==='suggested');
approxCheck(approxPlan(array($r),array(array_replace($t,array('sale_time'=>'2026-09-01 18:15:00'))))[1]['state']==='noapprox');
approxCheck(approxPlan(array($r),array($t,array_replace($t,array('rowid'=>12))))[1]['state']==='ambiguous');
$other=array_replace($r,array('_uid'=>'2:1'));
approxCheck(approxPlan(array($r),array($t),array($r,$other))[1]['state']==='ambiguous');
$far=array_replace($t,array('rowid'=>12,'sale_time'=>'2026-09-01 19:15:00'));
approxCheck(approxPlan(array($r),array($far,$t))[1]['target']['rowid']===11);
$r2=array_replace($r,array('source_row'=>2,'_uid'=>'1:2','raw'=>array('Order Accept Time'=>'20:16:00')));
$p=approxPlan(array($r,$r2),array($t));approxCheck($p[1]['state']==='ambiguous' && $p[2]['state']==='ambiguous');
$midnight=array_replace($r,array('order_date'=>'2026-09-02','raw'=>array('Order Accept Time'=>'00:03:00')));
approxCheck(approxPlan(array($midnight),array(array_replace($t,array('sale_time'=>'2026-09-01 23:58:00'))))[1]['state']==='ready');
approxCheck(approxPlan(array($r),array(array_replace($t,array('document_date'=>'2026-09-02'))))[1]['state']==='noapprox');
approxCheck(approxPlan(array(array_replace($r,array('difference'=>1))),array($t))[1]['state']==='noapprox');
approxCheck(KreaEatsApproxMatch::timestamp('2026-09-01','8:15 PM')===KreaEatsApproxMatch::orderTime($r));
approxCheck(KreaEatsApproxMatch::timestamp('2026-09-01','25:00')===null);
approxCheck(KreaEatsApproxMatch::timestamp('2026-02-30','20:00')===null);
approxCheck(KreaEatsApproxMatch::timestamp('2026-09-01','0')===null);
approxCheck(KreaEatsApproxMatch::orderTime(array_replace($r,array('raw'=>array('Order Accept Time '=>'8:15 PM','Order Completion time '=>'2026-09-01 21:00:00'))))===KreaEatsApproxMatch::orderTime($r));
approxCheck(KreaEatsApproxMatch::orderTime(array_replace($r,array('raw'=>array('Order Completion time '=>'2026-09-01 21:00:00'))))===null);
echo "$checks approximate matching checks passed.\n";
