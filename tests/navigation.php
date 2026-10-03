<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__.'/ui.php';
require_once __DIR__.'/../class/kreaeatsweek.class.php';
class CalendarFixture extends UiService {
    public function settlements($store,$offset,$start='', $end='', $sort='date',$direction='desc') {
        $rows=array(array('rowid'=>173,'date_start'=>'2026-09-29','date_end'=>'2026-10-03'),array('rowid'=>4,'date_start'=>'2026-09-28','date_end'=>'2026-09-28'),array('rowid'=>3,'date_start'=>'2026-09-21','date_end'=>'2026-09-27'));
        return array_slice($rows,$offset,51);
    }
    public function settlement($id) {
        if(!in_array($id,array(173,4,3),true))throw new RuntimeException('KreaEatsNotFound');
        $rows=array();$dates=$id===4 ? array('2026-09-28') : ($id===173 ? array('2026-09-29','2026-10-03') : array('2026-09-21'));
        foreach($dates as $i=>$date)$rows[]=array('source_row'=>$i+1,'order_date'=>$date,'gross'=>1000,'fees'=>-200,'adjustments'=>0,'net'=>800,'components'=>array());
        return array('rowid'=>$id,'fk_store'=>7,'evidence_json'=>json_encode($rows));
    }
    public function summary($s) { return array('state'=>'pending'); }
}
$service=new CalendarFixture();
$n=KreaEatsNavigation::weeks($service);
verifyUi($n['current']==='2026-09-28' && $n['older']==='2026-09-21' && $n['newer']===null, 'Latest combines fragment dates into one calendar week');
$n=KreaEatsNavigation::weeks($service,'2026-09-23');
verifyUi($n['current']==='2026-09-21' && $n['newer']==='2026-09-28' && $n['older']===null, 'Previous/next advances exactly seven days');
verifyUi(KreaEatsNavigation::monday('2027-01-01')==='2026-12-28', 'Calendar weeks span year boundaries');
$projection=(new KreaEatsWeek($service))->week('2026-09-28','2026-10-04');
verifyUi(count($projection['payouts'])===2 && $projection['economics']['net']===2400, 'Both report fragments contribute once; other weeks excluded');
verifyUi(array_sum(array_column($projection['payouts'],'week_net'))===2400,'Source contributions equal weekly payout');
$_SERVER['REQUEST_METHOD']='GET';$_GET=array('leftmenu'=>'kreaeats','view'=>'weeks');
$html=renderPage('kreaeatsindex.php');
verifyUi(str_contains($html,'28/09/2026 — 04/10/2026') && str_contains($html,'ke-business-kpis'),'Weekly landing renders full calendar range and data');
verifyUi(str_contains($html,'view=settlement') && str_contains($html,'id=4') && str_contains($html,'id=173'), 'Financial reconciliation retains separate source IDs');
$_GET=array('leftmenu'=>'kreaeats','id'=>4);
$html=renderPage('kreaeatsindex.php');
verifyUi(str_contains($html,'28/09/2026 — 04/10/2026') && str_contains($html,'24,00'),'Legacy one-day ID resolves to combined week');
$_GET=array('id'=>4,'kind'=>'sale');verifyUi(kreaeatsIsSettlement(),'Legacy document actions remain settlement scoped');
$_GET=array('id'=>4,'view'=>'settlement');verifyUi(kreaeatsIsSettlement(),'Explicit source drilldown remains supported');
$_GET=array('leftmenu'=>'kreaeats');verifyUi(kreaeatsIsWeekly(),'Parent menu opens calendar weeks');
$_GET=array('leftmenu'=>'kreaeats','view'=>'overview');verifyUi(!kreaeatsIsWeekly(),'General submenu remains general');
$service=new UiService();$_GET=array('view'=>'weeks');$html=renderPage('kreaeatsindex.php');
verifyUi(str_contains($html,'No weeks available yet'),'Empty company never shows another company data');
echo "13 calendar-week, aggregation and legacy-route checks passed.\n";
