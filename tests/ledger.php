<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/class/kreaeatsledger.class.php';
$checks = 0;
function verifyLedger($value, $message) { global $checks; if (!$value) { throw new RuntimeException($message); } $checks++; }
$s = array('gross'=>6000,'fees'=>-1000,'net'=>5000,'payout_ref'=>'PAY');
$rows = array();
for ($i=1; $i<=30; $i++) {
    $rows[] = array('source_row'=>$i,'order_ref'=>'ORDER-'.$i,'order_date'=>'2026-09-01','gross'=>200,'fees'=>-20,'net'=>180,'difference'=>0,'raw'=>array());
}
$links=array();$status=array();
for ($i=1; $i<30; $i++) {
    $links[]=array('rowid'=>$i,'source_row'=>$i,'kind'=>'sale','amount'=>200);
    $status[$i]=array('visible'=>true,'stale'=>false);
}
$rows[29]['gross']=-897;
$entries=KreaEatsLedger::rows($s,$rows,$links,$status,array());
$sorted=KreaEatsLedger::sort($entries,'priority','asc');
verifyLedger($sorted[0]['id']==='source-30','Refund from later page is first before pagination');
verifyLedger($sorted[1]['source']===null && $sorted[1]['priority']===1,'Missing whole-payout evidence precedes matched orders');
verifyLedger(count($entries)===32 && array_sum(array_map(fn($r)=>count($r['links']),$entries))===29,'Every source and link is shown once with two payout checks');
$numeric=KreaEatsLedger::sort($entries,'gross','asc');
verifyLedger($numeric[0]['gross']===-897 && $numeric[count($numeric)-1]['gross']===null,'Numeric amount sorting keeps absent summary amounts last');
$byRef=KreaEatsLedger::sort($entries,'ref','asc');
verifyLedger($byRef[1]['ref']==='ORDER-2','Reference sorting is natural');
$reverse=KreaEatsLedger::sort($entries,'ref','desc');
verifyLedger($reverse[0]['ref']==='PAY' || $reverse[0]['ref']==='ORDER-30','Reference direction is reversible');
$status[1]['stale']=true;$status[1]['visible']=false;
$stale=KreaEatsLedger::rows($s,$rows,$links,$status,array());
verifyLedger($stale[0]['style']==='stale' && !$stale[0]['links'][0]['_status']['visible'],'Changed or inaccessible documents are never presented as matched');
$links[]=array('rowid'=>99,'source_row'=>0,'kind'=>'sale','amount'=>200);$status[99]=array('visible'=>true,'stale'=>false);
$rows[29]['gross']=200;
$grouped=KreaEatsLedger::rows($s,$rows,$links,$status,array());
verifyLedger($grouped[29]['label']==='KreaEatsGroupedCoverage','Grouped sales do not invent an order-level association');
$g=array_values(array_filter($grouped,fn($r)=>$r['id']==='group-sale'))[0];
verifyLedger(count($g['links'])===1 && $g['used']===6000 && $g['style']==='stale','Group row preserves its document and accounts for existing order allocations');
$s['payout_ref']='';$pending=KreaEatsLedger::rows($s,array(),array(),array(),array());
verifyLedger($pending[1]['label']==='KreaEatsStatePending','Awaiting a payout is distinguished from a missing bank receipt');
verifyLedger(KreaEatsLedger::sort($entries,'unsupported','asc')===KreaEatsLedger::sort($entries,'priority','asc'),'Unknown sort fields safely fall back');
echo "$checks ledger checks passed.\n";
