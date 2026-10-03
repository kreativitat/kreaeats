<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__.'/../../kreaflow/tests/run_eats_analysis_tests.php';
require_once __DIR__.'/../class/kreaeatsreport.class.php';
require_once __DIR__.'/../class/kreaeatsanalysis.class.php';
require_once __DIR__.'/../../kreaflow/class/KreaFlowEatsAnalysisStore.class.php';
$conf = (object) array('entity'=>42);
$user->denied = '';
$user->id = 7;
verifyEats(KreaEatsAnalysis::available($user), 'Native dashboard is available without KreaFlow mobile rights');
foreach (array('kreaflow.mobile.read','kreaflow.dashboard.read') as $right) {
    $user->denied = $right;
    verifyEats(KreaEatsAnalysis::available($user), 'Mobile-only permissions do not gate native analysis');
}
foreach (array('kreaeats.read','facture.lire','fournisseur.facture.lire','banque.lire') as $right) {
    $user->denied = $right;
    verifyEats(!KreaEatsAnalysis::available($user), 'Native financial permission gates UI');
    try { KreaEatsAnalysis::analyse(new EatsDb(), $user, new EatsStub(), 42, '2026-09-21'); throw new LogicException('Permission bypass'); }
    catch (RuntimeException $e) { verifyEats($e->getCode() === 403, 'Native route rejects before reference or cache SQL'); }
}
$user->denied = '';
foreach (array('kreaeats','kreaflow','ai','kreaproducts') as $module) {
    $GLOBALS['eatsDisabledModules'] = array($module);
    verifyEats(!KreaEatsAnalysis::available($user), 'Disabled dependency hides UI');
    try { KreaEatsAnalysis::analyse(new EatsDb(), $user, new EatsStub(), 42, '2026-09-21'); throw new LogicException('Module bypass'); }
    catch (RuntimeException $e) { verifyEats($e->getCode() === 403, 'Disabled dependency rejects before SQL'); }
}
$GLOBALS['eatsDisabledModules'] = array();
try { KreaEatsAnalysis::analyse(new EatsDb(), $user, new EatsStub(), 43, '2026-09-21'); throw new LogicException('Entity bypass'); }
catch (RuntimeException $e) { verifyEats($e->getCode() === 403, 'Foreign entity rejected before SQL'); }
$user->socid = 1;
verifyEats(!KreaEatsAnalysis::available($user), 'External users rejected');
$user->socid = 0;
foreach (array('2026-99-99','2099-01-01','') as $date) {
    try { KreaEatsAnalysis::week(new EatsStub(), $date); throw new LogicException('Date bypass'); }
    catch (RuntimeException $e) { verifyEats($e->getCode() === 400, 'Invalid or future date rejected'); }
}
class NativeAnalysisStub extends EatsStub {
    public function salesAnalytics($start,$end,$metric) {
        return array('invoices'=>1,'sales'=>2000,'days'=>array(),'can_products'=>true,'products'=>array());
    }
}
$stub = new NativeAnalysisStub();
$native = KreaEatsAnalysis::week($stub, '2026-09-23');
$flow = (new KreaFlowEatsDashboard($stub))->week('2026-09-21','2026-09-27','amount');
$flow['period'] += array('limited'=>false,'previous'=>true,'next'=>true);
verifyEats($native['period'] === array('start'=>'2026-09-21','end'=>'2026-09-27','limited'=>false), 'Week is normalized to Monday-Sunday');
$reference = fn($w) => array('current'=>KreaFlowEatsAnalysis::facts($w),'previous'=>null,'weather'=>array());
verifyEats(KreaFlowEatsAnalysisStore::fingerprint($reference($native)) === KreaFlowEatsAnalysisStore::fingerprint($reference($flow)), 'Both dashboards address the same saved reference version');
$today = KreaEatsAnalysis::week($stub, date('Y-m-d'));
verifyEats($today['period']['end'] === date('Y-m-d'), 'Current week never queries future dates');
$restricted = $native;
$restricted['costs']['state'] = 'forbidden';
verifyEats(KreaFlowEatsAnalysisStore::fingerprint($reference($restricted)) !== KreaFlowEatsAnalysisStore::fingerprint($reference($native)), 'Restricted costs cannot reuse a privileged saved analysis');
echo "$checks shared and native analysis checks passed.\n";
