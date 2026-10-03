<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__.'/ui.php';
class NavigationFixture {
    public $count = 102;
    public function settlements($store,$offset,$start,$end,$sort,$direction) {
        verifyUi($store===0 && $start==='' && $end==='' && $sort==='date' && $direction==='desc', 'Navigation uses company-scoped chronological service');
        $rows=array();
        for($i=$offset;$i<min($offset+51,$this->count);$i++) { $rows[]=array('rowid'=>$this->count-$i,'date_start'=>'2026-09-21','date_end'=>'2026-09-27'); }
        return $rows;
    }
}
$fixture=new NavigationFixture();
$latest=KreaEatsNavigation::periods($fixture);
verifyUi($latest['current']['rowid']===102 && $latest['older']['rowid']===101 && $latest['newer']===null, 'Latest opens first and forward is disabled');
foreach(array(53,52,3,2) as $id) {
    $n=KreaEatsNavigation::periods($fixture,$id);
    verifyUi($n['current']['rowid']===$id && $n['older']['rowid']===$id-1 && $n['newer']['rowid']===$id+1, 'Lookahead boundaries retain both neighbours');
}
$n=KreaEatsNavigation::periods($fixture,1);
verifyUi($n['older']===null && $n['newer']['rowid']===2, 'Oldest has no previous link');
$n=KreaEatsNavigation::periods($fixture,999);
verifyUi($n['current']===null && $n['older']===null && $n['newer']===null, 'Unavailable or archived ID has no misleading neighbours');
$fixture->count=0;
verifyUi(KreaEatsNavigation::periods($fixture)['current']===null, 'Empty company does not select another company');
$service->populated=false;$_GET=array('view'=>'weeks');
$html=renderPage('kreaeatsindex.php');
verifyUi(str_contains($html,'No weeks available yet') && !str_contains($html,'ke-business-kpis'), 'Weekly empty route does not fall back to general dashboard');
$service->populated=true;
$html=renderPage('kreaeatsindex.php');
verifyUi(str_contains($html,'ke-week-nav') && str_contains($html,'Weekly dashboard'), 'Weekly landing resolves latest detail');
verifyUi(str_contains(kreaeatsUrl(array('id'=>1)),'leftmenu=kreaeats') && str_contains(kreaeatsUrl(),'view=overview'), 'Links retain parent menu context and explicit general view');
echo "11 navigation and route checks passed.\n";

$_GET=array('leftmenu'=>'kreaeats');
verifyUi(kreaeatsIsWeekly(), 'Parent leftmenu alone opens weeks');
$_GET=array('leftmenu'=>'kreaeats','view'=>'overview');
verifyUi(!kreaeatsIsWeekly(), 'General submenu overrides weekly landing');
$_GET=array();
verifyUi(!kreaeatsIsWeekly(), 'Legacy bare URL remains general');
echo "3 parent-menu routing checks passed.\n";
