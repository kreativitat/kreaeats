<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/lib/kreaeats.lib.php';
require dirname(__DIR__).'/class/kreaeatsreport.class.php';
require dirname(__DIR__).'/class/kreaeatssync.class.php';
require dirname(__DIR__).'/class/kreaeatsview.class.php';
require dirname(__DIR__).'/class/kreaeatsworkspace.class.php';
require __DIR__.'/payment-fixture.php';
require dirname(__DIR__).'/class/kreaeatsprofitability.class.php';
class UiTranslations {
    public function transnoentities($key) {
        static $labels;
        if (!$labels) {
            foreach (file(dirname(__DIR__).'/langs/en_US/kreaeats.lang') as $line) {
                if (strpos($line, '=') !== false) {
                    [$name, $value] = explode('=', trim($line), 2);
                    $labels[$name] = $value;
                }
            }
        }
        return $labels[$key] ?? $key;
    }
    public function trans($key) { return $this->transnoentities($key); }
}
class UiUser {
    public $canImport = true;
    public $canBank = true;
    public $canReconcile = true;
    public function hasRight($module, $permission) { return ($module !== 'banque' || $this->canBank) && ($permission !== 'import' || $this->canImport) && ($permission !== 'reconcile' || $this->canReconcile); }
}
class UiService {
    public $restaurants = array(array('rowid'=>7, 'label'=>'Example restaurant', 'entity'=>42, 'store_uuid'=>'demo'));
    public function reportPeriod() { return array('date_start'=>'2026-09-01','date_end'=>'2026-09-30'); }
    public function salesAnalytics($start,$end,$metric='amount') { return array('date_start'=>$start,'date_end'=>$end,'invoices'=>2,'sales'=>3040,'average'=>1520,'monthly'=>false,'days'=>array(array('date'=>'2026-09-01','sales'=>3040,'invoices'=>2)),'can_products'=>true,'metric'=>$metric,'products'=>array(array('rowid'=>7,'ref'=>'DEMO','label'=>'Demo <burger>','quantity'=>2,'amount'=>3040,'invoices'=>2))); }
    public function stores() { return $this->restaurants; }
    public $populated = false;
    public $savedBatches = array();
    public function settlements($store, $offset, $start='', $end='') { return $this->populated ? array($this->settlement(1)+array('label'=>'Demo restaurant','date_start'=>'2026-09-01','date_end'=>'2026-09-01','period_source'=>'movements')) : array(); }
    public function dashboard($start,$end) { $totals=array('payouts'=>$this->populated ? 1 : 0,'gross'=>1520,'fees'=>-360,'net'=>1235,'adjustments'=>75,'bank'=>0); return $totals+array('profitability'=>KreaEatsProfitability::calculate($totals,array('marketplace'=>300,'advertising'=>25,'details_complete'=>true))); }
    public function batches($store=0) { return $this->savedBatches; }
    public $refund = false;
    public function settlement($id) { $r=paymentFixture(); if ($this->refund) { $r['Chargeback Amount (incl. VAT)']='-8.97'; $r['Total Order (incl VAT)']='-8.97'; $r['Order Status']='Refund'; $r['Other payments description']='Provider <description>'; }$g=KreaEatsPayment::normalize(array_keys($r),array($r),KreaEatsPayment::mapping($r['Store UUID']))[0];return $g+array('rowid'=>1,'fk_store'=>7,'review_note'=>'','evidence_json'=>json_encode($g['rows'])); }
    public function summary($s) { return array('state'=>'review','allocated'=>array('sale'=>0,'fee'=>0,'bank'=>0), 'link_status'=>array(1=>array('visible'=>true,'stale'=>false))); }
    public function provenance($id) { return array('date_start'=>'2026-09-01','date_end'=>'2026-09-30','superseded_by'=>0,'datec'=>'2026-09-08 09:00:00'); }
    public $savedLinks = array();
    public function links($id) { return $this->savedLinks; }
    public function history($id) { return array(); }
    public $codesEnabled = false;
    public $approximate = false;
    public function usesUberCodes() { return $this->codesEnabled; }
    public function automaticBankPlan($id) { return array('state'=>'notfound'); }
    public function automaticSalesPlan($id) {
        if ($this->approximate) {
            $target=array('rowid'=>11,'ref'=>'Suggested <sale>','external_ref'=>'','document_date'=>'2026-09-01','sale_time'=>'2026-09-01 20:00:00','amount'=>'15.20','available'=>1520);
            $match=array('score'=>95,'seconds'=>600,'difference'=>0,'target'=>$target);
            return array(1=>array('state'=>'suggested','method'=>'approximate','suggestions'=>array($match)));
        }
        return $this->codesEnabled ? array(1=>array('state'=>'ready')) : array();
    }

    public function saleProfitability(...$args) { return array('state'=>'available','profit'=>null,'rate'=>null,'known_cost'=>0,'calculated'=>0,'matched'=>0,'partial'=>true,'total'=>1,'orders'=>array()); }
    public $reverseSales = array();
    public function unmatchedUberSales($id) { return array('state'=>'available','rows'=>$this->reverseSales); }
    public function candidateCount(...$args) { return $this->emptyCandidates ? 0 : 1; }
    public $emptyCandidates = false;
    public function candidates(...$args) { if ($this->emptyCandidates) { return array(); } return array(array('rowid'=>31,'ref'=>'Uber transfer <demo>','external_ref'=>'PAY-DEMO','document_date'=>'2026-09-08','amount'=>'12.35')); }
    public function availableAmount($kind,$id,$amount) { return 1235; }

    public function store($id) {
        foreach ($this->restaurants as $store) { if ($store['rowid'] === $id) { return $store; } }
        throw new RuntimeException('KreaEatsForbidden');
    }
}
class KreaEatsConnector {
    public static $calls = 0;
    public static $offline = false;
    public function __construct($entity) {}
    public function reports($uuid) { self::$calls++; if (self::$offline) {throw new RuntimeException('KreaEatsConnectorUnavailable');} return array(); }
    public function get($path) { return array('reporting_enabled'=>false); }
}
function isModEnabled($module) { return false; }
function GETPOSTINT($key) { return (int) ($_GET[$key] ?? 0); }
function GETPOST($key, $type) { return $_GET[$key] ?? ''; }
function price($v,...$args) { return number_format($v,2,',',' '); }
function newToken() {return 'fixture-csrf-token';}
function dol_buildpath($path, $mode) { return $path; }
function llxHeader(...$args) {}
function llxFooter() {}
function dol_syslog(...$args) {}
function setEventMessages(...$args) {}
$langs = new UiTranslations();
$user = new UiUser();
$mysoc = (object) array('name'=>'Example company');
$conf = (object) array('entity'=>42);
$service = new UiService();
function renderPage($page) {
    global $langs, $user, $mysoc, $conf, $service;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['PHP_SELF'] = '/custom/kreaeats/'.$page;
    $source = file_get_contents(dirname(__DIR__).'/'.$page);
    $source = str_replace("__DIR__.'/js/import.js'", var_export(dirname(__DIR__).'/js/import.js', true), $source);
    $source = str_replace(array("require __DIR__.'/lib/bootstrap.php';", "require_once __DIR__.'/class/kreaeatsview.class.php';", "require_once __DIR__.'/class/kreaeatsworkspace.class.php';", "require_once __DIR__.'/class/kreaeatssync.class.php';"), '', $source);
    ob_start();
    eval('?>'.$source);
    return ob_get_clean();
}
function verifyUi($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }
$_GET = array();
$workspace = renderPage('kreaeatsindex.php');
verifyUi(!str_contains($workspace, '<select') && str_contains($workspace, 'Example company'), 'Workspace context');
$import = renderPage('import.php');
verifyUi(KreaEatsConnector::$calls === 1 && !str_contains($import, '<select'), 'Sole restaurant loads without selection');
verifyUi(str_contains($import, $langs->transnoentities('KreaEatsReportingDisabled')), 'Disabled reporting shown');
$user->canImport = false;
verifyUi(!str_contains(renderPage('kreaeatsindex.php'), 'import.php'), 'Import action respects permission');
$user->canImport = true;
$_GET = array('store'=>999);
renderPage('import.php');
verifyUi(KreaEatsConnector::$calls === 1, 'Foreign store cannot access connector');
$_GET = array();
$service->restaurants[] = array('rowid'=>8, 'label'=>'Second local restaurant', 'store_uuid'=>'demo2');
$multiple = renderPage('import.php');
verifyUi(str_contains($multiple, 'Second local restaurant') && KreaEatsConnector::$calls === 1, 'Multiple restaurants require explicit local choice');
$service->populated = true;
$populated = renderPage('kreaeatsindex.php');
verifyUi(str_contains($populated, '19,74 %') && str_contains($populated, '23,68 %') && str_contains($populated, '81,25 %'), 'Profitability shows weighted commission, fee and retained rates');
verifyUi(str_contains($populated, 'Profit after business costs: Not yet determinable') && str_contains($populated, 'Missing costs are never treated as zero'), 'Unknown business costs do not produce a false net profit');
verifyUi(str_contains($populated, '12,35 €') && str_contains($populated, 'Review payout'), 'Live renderer shows evidence totals');
verifyUi(str_contains($populated, '01/09/2026 — 01/09/2026'), 'Overview shows movement dates');
$_GET = array('view'=>'settlement','id'=>1,'kind'=>'bank');
$detail = renderPage('kreaeatsindex.php');
verifyUi(str_contains($detail, 'name="amount"') && str_contains($detail, 'value="12.35"') && str_contains($detail, 'fixture-csrf-token'), 'Matching amount and CSRF are present');
verifyUi(!str_contains($detail, '<demo>') && str_contains($detail, '&lt;demo&gt;'), 'Provider and document text escaped');
verifyUi(str_contains($detail, '<h2>01/09/2026 — 01/09/2026</h2>') && str_contains($detail, '2026-09-30'), 'Detail movement period is distinct from preserved export provenance');
$_GET = array('view'=>'settlement','id'=>1,'kind'=>'sale');
$sales = renderPage('kreaeatsindex.php');
verifyUi(str_contains($sales, 'name="from" value="2026-09-01"') && str_contains($sales, 'name="to" value="2026-09-01"'), 'Sales candidate defaults use movement dates');
verifyUi(str_contains(KreaEatsView::movementPeriod(array('date_start'=>'2026-09-01','date_end'=>'2026-09-30','period_source'=>'report')), 'incomplete movement dates'), 'Undated legacy evidence identifies its fallback');
$service->codesEnabled = true;
$automatic = renderPage('kreaeatsindex.php');
verifyUi(str_contains($automatic, 'name="action" value="autosales"') && str_contains($automatic, 'fixture-csrf-token') && str_contains($automatic, 'ready for automatic matching'), 'Automatic action is scoped, protected and explains available matches');
$service->approximate=true;$service->codesEnabled=false;$_GET=array('view'=>'settlement','id'=>1,'kind'=>'sale','orderrow'=>1);
$approximatePage=renderPage('kreaeatsindex.php');
verifyUi(str_contains($approximatePage,'Suggested sales for this order') && str_contains($approximatePage,'95/100') && str_contains($approximatePage,'10 min'),'Fallback suggestions expose score and timing without a code');
verifyUi(str_contains($approximatePage,'Suggested &lt;sale&gt;') && str_contains($approximatePage,'value="15.20"') && str_contains($approximatePage,'fixture-csrf-token'),'Suggestion confirmation is escaped, exact and CSRF protected');
$_GET=array();
verifyUi(str_contains(renderPage('kreaeatsindex.php'),'name="action" value="autosales"'),'Period fallback stays available without DoliZSynch codes');
$service->approximate=false;$_GET=array('view'=>'settlement','id'=>1,'kind'=>'sale');
$user->canReconcile = false;
verifyUi(!str_contains(renderPage('kreaeatsindex.php'), 'name="action" value="autosales"'), 'Read-only users cannot run automatic matching');
$service->codesEnabled = false;
$service->refund = true;
$refundPage = renderPage('kreaeatsindex.php');
verifyUi(str_contains($refundPage, 'Status reported by Uber: Refund') && str_contains($refundPage, '-8,97 €'), 'Refund displays actual provider status and signed amount');
verifyUi(str_contains($refundPage, 'Uber did not supply the specific refund reason') && str_contains($refundPage, 'Inaccurate orders'), 'Missing reason is explicit and guides the user to Uber');
verifyUi(str_contains($refundPage, 'Provider &lt;description&gt;') && !str_contains($refundPage, 'Provider <description>'), 'Provider refund description is escaped');
$service->refund = false;
verifyUi(!str_contains(renderPage('kreaeatsindex.php'), 'Uber refund details'), 'Ordinary sales have no refund warning');

verifyUi(!str_contains(renderPage('kreaeatsindex.php'), 'name="action" value="allocate"'), 'Read-only user cannot allocate');
verifyUi(str_contains($automatic, 'name="action" value="autobank"') && str_contains($automatic, 'No bank receipt with this full payout reference'), 'Bank action explains missing evidence');
verifyUi(!str_contains(renderPage('kreaeatsindex.php'), 'name="action" value="autobank"'), 'Read-only users cannot run bank matching');
$user->canReconcile = true;

$_GET = array('view'=>'settlement','id'=>1);
$closedSearch = renderPage('kreaeatsindex.php');
verifyUi(str_contains($closedSearch, 'Movements and reconciliation') && !str_contains($closedSearch, 'id="matches"'), 'Default detail has one ledger and no unsolicited document search');
$service->savedLinks = array(array('rowid'=>1,'kind'=>'sale','source_row'=>1,'fk_target'=>31,'amount'=>1520,'snapshot_json'=>json_encode(array('ref'=>'Linked sale <demo>'))));
$linkedPage = renderPage('kreaeatsindex.php');
verifyUi(substr_count($linkedPage, 'Linked sale &lt;demo&gt;') === 1 && !str_contains($linkedPage, '<h2>'.$langs->transnoentities('KreaEatsLinkedEvidence')), 'Linked sale appears once with its source and no separate association table');
verifyUi(str_contains($linkedPage, 'name="action" value="unlink"') && str_contains($linkedPage, 'fixture-csrf-token'), 'Unified linked document retains protected unlink action');
$user->canReconcile=false;
verifyUi(!str_contains(renderPage('kreaeatsindex.php'), 'name="action" value="unlink"'), 'Read-only unified table has no unlink control');
$user->canReconcile=true;$service->savedLinks=array();
$_GET=array('view'=>'settlement','id'=>1,'kind'=>'bank','rowsort'=>'date','rowdir'=>'desc');$service->emptyCandidates=true;
$emptySearch=renderPage('kreaeatsindex.php');$searchPart=substr($emptySearch,strpos($emptySearch,'id="matches"'));
verifyUi(str_contains($searchPart,'No bank receipts match these filters') && !str_contains(substr($searchPart,0,strpos($searchPart,'</section>')), '<table'), 'Empty bank search has guidance rather than empty table headers');
verifyUi(str_contains($searchPart,'allreceipts=1') && str_contains($searchPart,'class="ke-search-form"'), 'Empty bank search offers wider amounts and structured filters');
verifyUi(str_contains($searchPart,'name="rowsort" value="date"') && str_contains($emptySearch,'aria-sort="descending"'), 'Sorting remains selected across the search form');
$service->emptyCandidates=false;$_GET=array('view'=>'settlement','id'=>1,'kind'=>'bank','search'=>'REF','from'=>'2026-09-01','to'=>'2026-09-30','allreceipts'=>1,'candidatesort'=>'amount','candidatedir'=>'asc');
$sortedSearch=renderPage('kreaeatsindex.php');
verifyUi(str_contains($sortedSearch,'candidatesort=amount&amp;candidatedir=desc') && str_contains($sortedSearch,'search=REF') && str_contains($sortedSearch,'allreceipts=1'), 'Candidate sort links toggle direction and preserve filters');

$_GET = array();$service->populated=false;
KreaEatsConnector::$offline=true;
$service->savedBatches=array(array('report_id'=>'saved-report','superseded_by'=>0,'payouts'=>0,'date_start'=>'2026-09-01','date_end'=>'2026-09-07','datec'=>'2026-09-08'));
$service->restaurants=array(array('rowid'=>7,'label'=>'Example restaurant','store_uuid'=>'demo'));
$offline=renderPage('import.php');
verifyUi(str_contains($offline,'Loaded · no transactions') && !str_contains($offline,'Choose a period above to request your first report.'),'Saved periods remain visible offline');
KreaEatsConnector::$offline=false;$service->savedBatches=array();
$service->restaurants = array();
verifyUi(str_contains(renderPage('kreaeatsindex.php'), $langs->transnoentities('KreaEatsNoRestaurants')), 'Missing mapping state');
if (isset($argv[1])) {
    file_put_contents($argv[1], '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>KreaEats UI verification</title><style>body{font-family:Arial,sans-serif;margin:24px;background:#fafbfa}'.file_get_contents(dirname(__DIR__).'/css/kreaeats.css').'</style><body><p style="padding:12px;background:#fff1df">DESIGN VERIFICATION · FICTIONAL DATA · Production uses the same PHP views.</p>'.$populated.$detail.$import.'</body></html>');
}
$_GET=array('view'=>'settlement','id'=>1);
$service->restaurants=array(array('rowid'=>7,'label'=>'Example restaurant','store_uuid'=>'demo'));
$service->savedLinks=array();
$service->refund=false;
$service->reverseSales=array_fill(0,26,array('rowid'=>91,'ref'=>'UNMATCHED <sale>','external_ref'=>'','amount'=>'17.00','document_date'=>'2026-09-01'));
$reverse=renderPage('kreaeatsindex.php');
verifyUi(str_contains($reverse,'Page 1 / 2 · 29 items in total'),'Ledger pagination includes all source, native and payout rows');
verifyUi(str_contains($reverse,'No Uber association') && str_contains($reverse,'UNMATCHED &lt;sale&gt;'),'Native unmatched sale shares the escaped unified ledger');
verifyUi(!str_contains($reverse,'Estimated profit: Reconciliation data could not be loaded'),'Unknown profit uses a value label, not a data-load error');
verifyUi(str_contains($reverse,'ke-profitability') && str_contains($reverse,'Estimated profit'),'Payout detail includes economics and cost coverage');
$_GET=array('view'=>'settlement','id'=>1,'rowpage'=>999);
verifyUi(str_contains(renderPage('kreaeatsindex.php'),'Page 2 / 2 · 29 items in total'),'Out of range ledger page clamps to last page');
$service->reverseSales=array();
$_GET=array('view'=>'settlement','id'=>1,'kind'=>'bank','candidatepage'=>999);
$service->emptyCandidates=false;
verifyUi(str_contains(renderPage('kreaeatsindex.php'),'Page 1 / 1 · 1 items in total'),'Candidate count and clamped page reflect complete result set');
$_GET=array('view'=>'settlement','id'=>1,'kind'=>'sale','productsort'=>'quantity');
$visual=renderPage('kreaeatsindex.php');
verifyUi(str_contains($visual,'Uber · imported movement dates:') && str_contains($visual,'Dolibarr · invoice dates:'),'Different data sources show their actual date intervals');
verifyUi(substr_count($visual,'<svg')===1 && str_contains($visual,'ke-money-equation') && str_contains($visual,'role="img"'),'Dashboard has explicit payout arithmetic and an accessible trend');
verifyUi(str_contains($visual,'Demo &lt;burger&gt;') && !str_contains($visual,'Demo <burger>'),'Product names are escaped');
verifyUi(str_contains($visual,'productsort=amount') && str_contains($visual,'aria-current="true"'),'Product ranking switch retains navigation');
verifyUi(strpos($visual,'id="matches"')<strpos($visual,'id="orders"'),'Explicit document search appears before the long ledger');
verifyUi(str_contains($visual,'<details class="ke-tools" id="automation">') && strpos($visual,'id="business"')<strpos($visual,'id="automation"'),'Business summary leads; matching explanations are collapsed');
$_GET=array('range'=>'all');
$history=renderPage('kreaeatsindex.php');
verifyUi(str_contains($history,'name="end" value="2026-09-30"'),'General dashboard supports all imported history');
verifyUi(str_contains($visual,'Tue · 01/09') && str_contains($visual,'>Tue</text>'),'Weekday appears in trend labels and accessible values');
verifyUi(str_contains($visual,'Estimated profit') && str_contains($visual,'Profit = Uber payout'),'Profit is prominent and unknown costs remain explicit');
$economics=KreaEatsProfitability::calculate(array('payouts'=>1,'gross'=>1520,'fees'=>-360,'net'=>1235,'adjustments'=>75),array('marketplace'=>300,'advertising'=>25,'details_complete'=>true));
$economics['costs']=array('state'=>'available','profit'=>null,'known_cost'=>0,'calculated'=>0,'total'=>1,'missing_products'=>array(array('view'=>'settlement','id'=>7,'ref'=>'P','label'=>'Missing <cost>','qty'=>1)));
ob_start(); KreaEatsDashboardView::render($economics,$service->salesAnalytics('2026-09-01','2026-09-30'),array()); $profitHtml=ob_get_clean();
verifyUi(str_contains($profitHtml,'Missing &lt;cost&gt;') && str_contains($profitHtml,'/product/card.php?id=7'),'Dashboard provides escaped native links to unresolved product costs');
$economics['costs']['state']='forbidden';
ob_start(); KreaEatsDashboardView::render($economics,$service->salesAnalytics('2026-09-01','2026-09-30'),array()); $privateHtml=ob_get_clean();
verifyUi(!str_contains($privateHtml,'Missing &lt;cost&gt;'),'Missing product details are hidden without margin permission');
$economics['costs']=array('state'=>'available','profit'=>-200,'rate'=>-1000,'calculated'=>1,'total'=>1,'known_cost'=>1435);
ob_start(); KreaEatsDashboardView::render($economics,$service->salesAnalytics('2026-09-01','2026-09-30'),array()); $lossHtml=ob_get_clean();
verifyUi(str_contains($lossHtml,'-2,00 €') && str_contains($lossHtml,'-10,00 %'),'Verified loss and negative margin stay visible');
$economics['costs']=array('state'=>'available','profit'=>1000,'rate'=>8097,'calculated'=>0,'matched'=>1,'total'=>2,'known_cost'=>235,'partial'=>true);
ob_start(); KreaEatsDashboardView::render($economics,$service->salesAnalytics('2026-09-01','2026-09-30'),array()); $partialHtml=ob_get_clean();
verifyUi(str_contains($partialHtml,'10,00 €') && str_contains($partialHtml,'12,35 € − 2,35 €') && str_contains($partialHtml,'Estimate with incomplete costs'),'Dashboard shows payout minus available costs even when cost coverage is incomplete');
$user->canBank = false;
$_GET = array('view'=>'overview');
$restrictedOverview = renderPage('kreaeatsindex.php');
verifyUi(str_contains($restrictedOverview, 'id="business"') && !str_contains($restrictedOverview, 'value="autobank"'), 'Overview works and hides bank automation without bank permission');
$_GET = array('view'=>'settlement', 'id'=>1, 'kind'=>'bank');
$restrictedDetail = renderPage('kreaeatsindex.php');
verifyUi(str_contains($restrictedDetail, 'id="orders"') && !str_contains($restrictedDetail, 'id="matches"') && !str_contains($restrictedDetail, 'value="autobank"'), 'Direct bank search cannot expose bank controls in payout detail');
$user->canBank = true;
verifyUi(!str_contains($restrictedDetail, 'Associate bank receipt') && !str_contains($restrictedDetail, '<strong>Bank receipt</strong>'), 'No bank ledger entry or matching link without bank rights');
verifyUi(str_contains(renderPage('kreaeatsindex.php'), 'Associate bank receipt'), 'Bank ledger action remains available to permitted reconcilers');
echo "60 UI checks passed using rendered page controllers.\n";
