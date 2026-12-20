<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

require_once __DIR__.'/kreaeatsledger.class.php';
require_once __DIR__.'/kreaeatsdashboardview.class.php';
require_once __DIR__.'/kreaeatsanalysis.class.php';
require_once __DIR__.'/kreaeatsnavigation.class.php';

/** Business workspace backed only by current-entity persisted evidence. */
class KreaEatsWorkspace
{
    private $service;
    private $user;

    public function __construct($service, $user)
    {
        $this->service = $service;
        $this->user = $user;
    }

    public function dashboard()
    {
        $start = GETPOST('start', 'alphanohtml') ?: date('Y-m-01', strtotime('-1 month'));
        $end = GETPOST('end', 'alphanohtml') ?: date('Y-m-d');
        if (GETPOST('range','aZ09') === 'all') { $period=$this->service->reportPeriod(); $start=$period['date_start']; $end=$period['date_end']; }
        KreaEatsReport::date($start); KreaEatsReport::date($end);
        if ($start > $end) { throw new RuntimeException('KreaEatsInvalidPeriod'); }
        $page = max(0, GETPOSTINT('page'));
        $sort = $this->sortOptions('payout', array('priority','date','amount'), 'priority');
        $params = array('start'=>$start, 'end'=>$end, 'payoutsort'=>$sort[0], 'payoutdir'=>$sort[1]);
        $totals = $this->service->dashboard($start, $end);
        $stores = $this->service->stores();
        print '<div class="ke-heading"><div><h2>'.kreaeatsText('KreaEatsOverview').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsOverviewHelp').'</p></div>';
        if ($this->user->hasRight('kreaeats', 'import') && $stores) { print '<a class="ke-primary" href="'.kreaeatsUrl(array(), 'import.php').'">'.kreaeatsText('KreaEatsUpdateData').'</a>'; }
        print '</div><form method="get" class="ke-toolbar"><input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value="kreaeats"><input type="hidden" name="view" value="overview"><label>'.kreaeatsText('DateStart').'<input type="date" name="start" value="'.kreaeatsEscape($start).'" required></label><label>'.kreaeatsText('DateEnd').'<input type="date" name="end" value="'.kreaeatsEscape($end).'" required></label><button>'.kreaeatsText('KreaEatsApplyPeriod').'</button></form>';
        print '<nav class="ke-period-presets" aria-label="'.kreaeatsText('KreaEatsQuickPeriods').'">';
        foreach (array(array('start'=>date('Y-m-01'),'end'=>date('Y-m-d'),'label'=>'KreaEatsThisMonth'),array('start'=>date('Y-m-01',strtotime('first day of last month')),'end'=>date('Y-m-t',strtotime('first day of last month')),'label'=>'KreaEatsLastMonth'),array('range'=>'all','label'=>'KreaEatsAllHistory')) as $preset) {
            $label=$preset['label'];unset($preset['label']);print '<a href="'.kreaeatsUrl($preset).'">'.kreaeatsText($label).'</a>';
        }
        print '</nav>';
        $this->sectionNavigation(false);
        $metric = GETPOST('productsort','aZ09') === 'quantity' ? 'quantity' : 'amount';
        $params['productsort']=$metric;
        KreaEatsDashboardView::render($totals['profitability'], $this->service->salesAnalytics($start,$end,$metric), $params);
        KreaEatsAnalysis::render($start, $end);
        print '<p class="ke-muted">'.kreaeatsText('KreaEatsPeriodHelp').'</p>';
        print '<details class="ke-tools" id="automation"><summary>'.kreaeatsText('KreaEatsReconciliationTools').'</summary>';
        if ($this->user->hasRight('kreaeats', 'reconcile')) { $this->automaticSalesForm(0, $start, $end); $this->automaticBankForm(0, $start, $end); }
        print KreaEatsView::statusHelp();
        $this->profitability($totals['profitability']);
        print '</details><div id="settlements"><div class="ke-section-title"><h2>'.kreaeatsText('KreaEatsReconcilePayments').'</h2><p>'.kreaeatsText('KreaEatsActionHelp').'</p></div>';
        $page = min($page, max(0, (int) ceil($totals['payouts'] / 50) - 1));
        $rows = $this->service->settlements(0, $page * 50, $start, $end, $sort[0], $sort[1]);
        $this->pagination($params, $page, (int) $totals['payouts']);
        if (!$rows) {
            $empty = false;
            foreach ($this->service->batches() as $batch) {
                if (!(int) $batch['superseded_by'] && $batch['date_start'] <= $end && $batch['date_end'] >= $start && !(int) $batch['payouts']) { $empty = true; }
            }
            print '<section class="ke-empty"><h2>'.kreaeatsText(!$stores ? 'KreaEatsNoRestaurants' : ($empty ? 'KreaEatsNoMovements' : 'KreaEatsEmptyTitle')).'</h2><p>'.kreaeatsText(!$stores ? 'KreaEatsNoRestaurantsHelp' : ($empty ? 'KreaEatsEmptyVerifiedHelp' : 'KreaEatsEmptyBody')).'</p></section>';
        } else {
            print '<section class="ke-panel"><div class="ke-heading"><h2>'.kreaeatsText('KreaEatsSettlements').'</h2><span class="ke-muted">'.(int) $totals['payouts'].' '.kreaeatsText('KreaEatsGroups').'</span></div><div class="ke-scroll"><table><thead><tr>';
            foreach (array('date'=>'KreaEatsPeriod','amount'=>'KreaEatsPayout',''=>'KreaEatsProgress','priority'=>'Status','actions'=>'KreaEatsActions') as $field=>$label) { $this->sortHeading($label, in_array($field, array('date','amount','priority'), true) ? $field : '', 'payout', $sort, $params); }
            print '</tr></thead><tbody>';
            foreach (array_slice($rows, 0, 50) as $row) {
                $s = $this->service->settlement($row['rowid']);
                $summary = $row['_summary'] ?? $this->service->summary($s);
                $evidence = json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
                $dates = array_filter(array_column($evidence, 'payout_date'));
                print '<tr><td><a class="ke-period-link" href="'.kreaeatsUrl(array('id'=>$s['rowid'])).'">'.KreaEatsView::movementPeriod($row).'</a><span class="ke-sub">'.kreaeatsEscape($row['label']).' · '.count($evidence).' '.kreaeatsText('KreaEatsReportLines').'</span></td><td class="ke-number"><strong>'.kreaeatsMoney($s['net']).'</strong><span class="ke-sub">'.($dates ? kreaeatsText('KreaEatsPayoutDate').' '.kreaeatsEscape(date('d/m/Y', strtotime(max($dates)))) : kreaeatsText('KreaEatsNotSettledYet')).'</span></td><td><div class="ke-checklist">';
                foreach (array('sale'=>(int) $s['gross'], 'fee'=>-(int) $s['fees'], 'bank'=>(int) $s['net']) as $kind=>$amount) {
                    if ($kind === 'bank' && !$this->user->hasRight('banque', 'lire')) { continue; }
                    $done = $amount === $summary['allocated'][$kind] && !in_array($summary['state'], array('stale','investigate'), true);
                    print '<span class="'.($done ? 'ke-good' : 'ke-muted').'">'.($done ? '&#10003; ' : '&#9675; ').kreaeatsText('KreaEatsShort'.ucfirst($kind)).'</span>';
                }
                print '</div></td><td>'.KreaEatsView::status($summary['state']).'</td><td><a class="ke-button" href="'.kreaeatsUrl(array('id'=>$s['rowid'])).'">'.kreaeatsText('KreaEatsReconcile').'</a></td></tr>';
            }
            print '</tbody></table></div></section>';
        }
        $this->pagination($params, $page, (int) $totals['payouts']);
        print '</div>';
    }

    private function sectionNavigation($detail)
    {
        print '<nav class="ke-section-nav" aria-label="'.kreaeatsText('KreaEatsWorkspaceSections').'">';
        foreach (array('business'=>'KreaEatsBusinessSummary','products'=>'KreaEatsTopProducts',($detail ? 'orders' : 'settlements')=>'KreaEatsReconcilePayments','automation'=>'KreaEatsReconciliationTools') as $anchor=>$label) {
            print '<a href="#'.$anchor.'">'.kreaeatsText($label).'</a>';
        }
        print '</nav>';
    }

    private function profitability(array $economics)
    {
        global $langs;
        print '<section class="ke-panel ke-profitability"><div class="ke-heading"><div><h2>'.kreaeatsText('KreaEatsProfitability').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsProfitabilityBasis').'</p></div></div>';
        print '<div class="ke-profit-cards">';
        foreach (array('commission_rate'=>'CommissionRate','fee_rate'=>'FeeRate','retained_rate'=>'RetainedRate') as $field=>$label) {
            $value = $economics[$field];
            print '<article><span>'.kreaeatsText('KreaEats'.$label).'</span><strong>'.($value === null ? '—' : kreaeatsEscape(price($value / 100, 0, $langs, 1, 2, 2)).' %').'</strong><small>'.kreaeatsText('KreaEats'.$label.'Help').'</small></article>';
        }
        print '<article class="ke-profit-result"><span>'.kreaeatsText('KreaEatsAfterUber').'</span><strong>'.($economics['has_data'] ? kreaeatsMoney($economics['net']) : '—').'</strong><small>'.kreaeatsText('KreaEatsAfterUberHelp').'</small></article></div>';
        if (!isset($economics['costs'])) {
            print '<div class="ke-profit-pending"><strong>'.kreaeatsText('KreaEatsBusinessProfit').': '.kreaeatsText('KreaEatsProfitUnavailable').'</strong><p>'.kreaeatsText('KreaEatsProfitUnavailableHelp').'</p></div>';
        }
        if (isset($economics['costs'])) {
            $costs = $economics['costs'];
            print '<div class="ke-profit-pending"><strong>'.kreaeatsText('KreaEatsSalesProfit').': '.($costs['profit'] === null ? kreaeatsText('KreaEatsValueUnavailable') : kreaeatsMoney($costs['profit'])).($costs['rate'] === null ? '' : ' · '.kreaeatsEscape(price($costs['rate'] / 100, 0, $langs, 1, 2, 2)).' %').'</strong>';
            if ($costs['state'] === 'forbidden') { print '<p>'.kreaeatsText('KreaEatsCostForbidden').'</p>'; }
            else { print '<p>'.kreaeatsText('KreaEatsKnownProductCosts').': '.kreaeatsMoney($costs['known_cost']).' · '.($costs['matched'] ?? $costs['calculated']).' / '.$costs['total'].' '.kreaeatsText('KreaEatsCostCoverage').'</p><details><summary>'.kreaeatsText('KreaEatsProfitCalculation').'</summary><p>'.kreaeatsText('KreaEatsSalesProfitHelp').'</p></details>'; }
            print '</div>';
        }
        if ($economics['difference']) { print '<p class="ke-alert">'.kreaeatsText('KreaEatsProfitDifference').': '.kreaeatsMoney($economics['difference']).'</p>'; }
        if ($economics['has_data'] && $economics['sales'] <= 0) { print '<p class="ke-muted">'.kreaeatsText('KreaEatsProfitNoDenominator').'</p>'; }
        if ($economics['has_data']) {
            print '<details><summary>'.kreaeatsText('KreaEatsProfitCalculation').'</summary><dl class="ke-profit-breakdown">';
            foreach (array('sales'=>'Sales','fees'=>'Fees','advertising'=>'NetAdvertising','other_adjustments'=>'OtherAdjustments','net'=>'AfterUber') as $field=>$label) {
                print '<dt>'.kreaeatsText('KreaEats'.$label).'</dt><dd>'.($economics[$field] === null ? kreaeatsText('KreaEatsValueUnavailable') : kreaeatsMoney(in_array($field, array('fees','advertising'), true) ? -$economics[$field] : $economics[$field])).'</dd>';
            }
            print '</dl><p class="ke-muted">'.kreaeatsText('KreaEatsProfitFormula').'</p></details>';
        }
        print '</section>';
    }

    private function automaticSalesForm($id, $start, $end, array $plan = array())
    {
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsAutoTitle').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsAutoHelp').'</p>';
        if (!$this->service->usesUberCodes()) {
            print '<p class="ke-notice">'.kreaeatsText('KreaEatsAutoDisabled').'</p>';
        }
        if ($id) {
            $counts = array('matched'=>0, 'ready'=>0, 'review'=>0);
            foreach ($plan as $item) {
                if ($item['state'] === 'adjustment') { continue; }
                $counts[in_array($item['state'], array('matched', 'ready'), true) ? $item['state'] : 'review']++;
            }
            print '<p>'.(int) $counts['matched'].' '.kreaeatsText('KreaEatsAutoCountMatched').' · '.(int) $counts['ready'].' '.kreaeatsText('KreaEatsAutoCountReady').' · '.(int) $counts['review'].' '.kreaeatsText('KreaEatsAutoCountReview').'</p>';
        }
        print '<form method="post">'; kreaeatsPostFields('autosales', $id);
        if (!$id) { print '<input type="hidden" name="start" value="'.kreaeatsEscape($start).'"><input type="hidden" name="end" value="'.kreaeatsEscape($end).'">'; }
        print '<button'.($id && !$counts['ready'] ? ' disabled' : '').'>'.kreaeatsText('KreaEatsAutoRun').'</button></form></section>';
    }

    private function automaticBankForm($id, $start, $end, array $plan = array())
    {
        if (!$this->user->hasRight('banque', 'lire')) { return; }
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsBankAutoTitle').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsBankAutoHelp').'</p>';
        if ($id) { print '<p class="ke-notice">'.kreaeatsText('KreaEatsBankAuto'.ucfirst($plan['state'])).'</p>'; }
        if ($this->user->hasRight('kreaeats', 'reconcile')) {
            print '<form method="post">'; kreaeatsPostFields('autobank', $id);
            if (!$id) { print '<input type="hidden" name="start" value="'.kreaeatsEscape($start).'"><input type="hidden" name="end" value="'.kreaeatsEscape($end).'">'; }
            print '<button>'.kreaeatsText('KreaEatsBankAutoRun').'</button></form>';
        }
        print '</section>';
    }

    private function pagination(array $params, $page, $total, $size = 50, $name = 'page')
    {
        $pages = (int) ceil($total / $size);
        print '<nav class="ke-pagination" aria-label="'.kreaeatsText('KreaEatsPages').'">';
        if ($page > 0) { print '<a href="'.kreaeatsUrl(array_merge($params, array($name=>$page - 1))).'">← '.kreaeatsText('Previous').'</a>'; }
        print '<span>'.kreaeatsText('KreaEatsPage').' '.($total ? $page + 1 : 0).' / '.$pages.' · '.$total.' '.kreaeatsText('KreaEatsItems').'</span>';
        if ($page + 1 < $pages) { print '<a href="'.kreaeatsUrl(array_merge($params, array($name=>$page + 1))).'">'.kreaeatsText('Next').' →</a>'; }
        print '</nav>';
    }

    /** Group dated movements across all active exports without merging financial evidence. */
    public function weekly($date = '')
    {
        $navigation = KreaEatsNavigation::weeks($this->service, $date);
        if (!$navigation['current']) {
            print '<section class="ke-empty"><h2>'.kreaeatsText('KreaEatsNoWeeks').'</h2><p>'.kreaeatsText('KreaEatsNoWeeksHelp').'</p></section>';
            return;
        }
        $start = $navigation['current'];
        $end = date('Y-m-d', strtotime($start.' +6 days'));
        $through = min($end, date('Y-m-d'));
        $metric = GETPOST('productsort','aZ09') === 'quantity' ? 'quantity' : 'amount';
        require_once __DIR__.'/kreaeatsweek.class.php';
        $week = (new KreaEatsWeek($this->service))->week($start, $through, $metric);
        print '<div class="ke-heading"><h2>'.kreaeatsEscape(date('d/m/Y',strtotime($start)).' — '.date('d/m/Y',strtotime($end))).'</h2></div>';
        KreaEatsNavigation::renderWeek($navigation);
        if ($through < $end) { print '<p class="ke-notice">'.kreaeatsText('KreaEatsWeekInProgress').' '.kreaeatsEscape(date('d/m/Y',strtotime($through))).'</p>'; }
        $params = array('view'=>'weeks','week'=>$start,'productsort'=>$metric);
        $economics = $week['economics'] + array('costs'=>$week['costs'],'report_period'=>array('date_start'=>$start,'date_end'=>$through));
        KreaEatsDashboardView::render($economics, $week['analytics'], $params);
        KreaEatsAnalysis::render($start, $through);
        print '<section class="ke-panel" id="settlements"><h2>'.kreaeatsText('KreaEatsWeekSources').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsWeekSourcesHelp').'</p>';
        if ($week['excluded_dates']) { print '<p class="ke-notice">'.kreaeatsText('KreaEatsWeekUndated').' '.(int) $week['excluded_dates'].'</p>'; }
        $sort = $this->sortOptions('payout', array('priority','date','amount'), 'priority');
        $rows = $week['payouts'];
        $priorities = array('stale'=>0,'investigate'=>1,'review'=>2,'pending'=>3,'explained'=>4,'matched'=>5);
        usort($rows, static function ($a, $b) use ($sort, $priorities) {
            $result = $sort[0] === 'date' ? strcmp($a['start'],$b['start']) : ($sort[0] === 'amount' ? $a['week_net'] <=> $b['week_net'] : ($priorities[$a['state']] ?? 9) <=> ($priorities[$b['state']] ?? 9));
            return ($sort[1] === 'desc' ? -1 : 1) * $result ?: $a['id'] <=> $b['id'];
        });
        $params += array('payoutsort'=>$sort[0],'payoutdir'=>$sort[1]);
        $page = min(max(0, GETPOSTINT('page')), max(0, (int) ceil(count($rows)/50)-1));
        $this->pagination($params, $page, count($rows));
        if (!$rows) { print '<p>'.kreaeatsText('KreaEatsNoReportChart').'</p>'; }
        else {
            print '<div class="ke-scroll"><table><thead><tr>';
            foreach (array('date'=>'KreaEatsSourcePeriod','amount'=>'KreaEatsWeekNet','priority'=>'Status',''=>'KreaEatsActions') as $field=>$label) { $this->sortHeading($label,$field,'payout',$sort,$params); }
            print '</tr></thead><tbody>';
            foreach (array_slice($rows,$page*50,50) as $row) {
                print '<tr><td>'.kreaeatsEscape(date('d/m/Y',strtotime($row['start'])).' — '.date('d/m/Y',strtotime($row['end']))).'</td><td>'.kreaeatsMoney($row['week_net']).'</td><td>'.KreaEatsView::status($row['state']).'</td><td><a class="ke-button" href="'.kreaeatsUrl(array('id'=>$row['id'],'view'=>'settlement')).'">'.kreaeatsText('KreaEatsReconcile').'</a></td></tr>';
            }
            print '</tbody></table></div>';
        }
        print '</section>';
    }

    public function detail($id)
    {
        $s = $this->service->settlement($id);
        $store = $this->service->store($s['fk_store']);
        $summary = $this->service->summary($s);
        $batch = $this->service->provenance($id);
        $rows = json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
        $period = KreaEatsReport::movementPeriod($rows, $batch['date_start'], $batch['date_end']);
        $archived = (int) $batch['superseded_by'] > 0;
        $canEdit = !$archived && $this->user->hasRight('kreaeats', 'reconcile');
        print '<a href="'.kreaeatsUrl().'">← '.kreaeatsText('KreaEatsAllSettlements').'</a><div class="ke-heading"><div><h2>'.KreaEatsView::movementPeriod($period).'</h2><p class="ke-muted">'.kreaeatsEscape($store['label']).' · '.count($rows).' '.kreaeatsText('KreaEatsReportLines').'</p></div>'.KreaEatsView::status($archived ? 'archived' : $summary['state']).'</div>';
        print '<p><a class="ke-button" href="'.kreaeatsUrl(array('view'=>'weeks','week'=>KreaEatsNavigation::monday($period['date_start']))).'">'.kreaeatsText('KreaEatsOpenCalendarWeek').'</a></p>';
        $this->sectionNavigation(true);
        $autoPlan = !$archived ? $this->service->automaticSalesPlan($id) : array();
        $costs = $this->service->saleProfitability($s, $rows, $summary);
        $economics = KreaEatsProfitability::calculate($s + array('payouts'=>1), KreaEatsProfitability::components($rows)) + array('costs'=>$costs,'report_period'=>$period);
        $metric = GETPOST('productsort','aZ09') === 'quantity' ? 'quantity' : 'amount';
        KreaEatsDashboardView::render($economics, $this->service->salesAnalytics($period['date_start'],$period['date_end'],$metric), array_replace($this->detailParams($id),array('productsort'=>$metric)));
        KreaEatsAnalysis::render($period['date_start'], $period['date_end']);
        if ($s['payout_ref'] === '') { print '<p class="ke-notice">'.kreaeatsText('KreaEatsPendingHelp').'</p>'; }
        print '<div class="ke-section-title"><h2>'.kreaeatsText('KreaEatsReconcilePayments').'</h2><p>'.kreaeatsText('KreaEatsThreeChecks').'</p></div>';
        $kind = GETPOST('kind', 'aZ09');
        $showMatching = in_array($kind, array('sale','fee','bank'), true) || GETPOSTINT('orderrow') > 0;
        $kind = in_array($kind, array('sale','fee','bank'), true) ? $kind : 'bank';
        $sourceRow = max(0, GETPOSTINT('orderrow'));
        $selected = null;
        foreach ($rows as $row) { if ((int) $row['source_row'] === $sourceRow) { $selected = $row; } }
        if ($selected) { $kind = 'sale'; } else { $sourceRow = 0; }
        print '<section class="ke-match-cards">';
        foreach (array('sale'=>(int) $s['gross'], 'fee'=>-(int) $s['fees'], 'bank'=>(int) $s['net']) as $type=>$expected) {
            if ($type === 'bank' && !$this->user->hasRight('banque', 'lire')) { continue; }
            $matched = $summary['allocated'][$type];
            $remaining = $expected - $matched;
            print '<a class="ke-match-card'.($showMatching && $type === $kind ? ' is-selected' : '').'" href="'.kreaeatsUrl(array('id'=>$id, 'kind'=>$type)).'#matches"><span>'.kreaeatsText('KreaEatsMatch'.ucfirst($type)).'</span><strong>'.kreaeatsMoney($matched).' <small>/ '.kreaeatsMoney($expected).'</small></strong><div class="ke-meter"><span style="width:'.($expected > 0 ? min(100, max(0, (int) ($matched * 100 / $expected))) : 0).'%"></span></div><small>'.kreaeatsText($remaining ? 'KreaEatsRemaining' : 'KreaEatsComplete').($remaining ? ' '.kreaeatsMoney($remaining) : '').'</small></a>';
        }
        print '</section>';
        if ($canEdit && $showMatching && ($kind !== 'bank' || $this->user->hasRight('banque', 'lire'))) { $this->matching($s, $store, $period, $summary, $kind, $selected, $autoPlan[$sourceRow] ?? array()); }
        $this->orders($s, $rows, $canEdit, $autoPlan, $summary, $costs);
        print '<details class="ke-tools" id="automation"><summary>'.kreaeatsText('KreaEatsReconciliationTools').'</summary>';
        if ($canEdit) { $this->automaticSalesForm($id, '', '', $autoPlan); }
        if (!$archived && $this->user->hasRight('banque', 'lire')) { $this->automaticBankForm($id, '', '', $this->service->automaticBankPlan($id)); }
        print KreaEatsView::statusHelp();
        $this->profitability($economics);
        $this->breakdown($rows);
        print '</details>';
        print '<section class="ke-panel"><details'.($s['review_note'] ? ' open' : '').'><summary>'.kreaeatsText('KreaEatsExplanation').'</summary><p class="ke-muted">'.kreaeatsText('KreaEatsExplanationHelp').'</p><p>'.nl2br(kreaeatsEscape($s['review_note'])).'</p>';
        if ($canEdit) { print '<form method="post" class="ke-inline">'; kreaeatsPostFields('review', $id); print '<input name="reason" minlength="5" maxlength="2000" required aria-label="'.kreaeatsText('KreaEatsExplanation').'" placeholder="'.kreaeatsText('KreaEatsNotePlaceholder').'"><button>'.kreaeatsText('Save').'</button></form>'; }
        print '</details></section><section class="ke-panel"><details><summary>'.kreaeatsText('KreaEatsAudit').'</summary><p>'.kreaeatsText('KreaEatsEvidenceOnly').'</p><p>'.kreaeatsText('KreaEatsPayoutReference').': '.kreaeatsEscape($s['payout_ref']).'</p><p>'.kreaeatsText('KreaEatsUpdatedAt').' '.kreaeatsEscape($batch['datec']).'</p><table>';
        foreach ($this->service->history($id) as $event) { print '<tr><td>'.kreaeatsEscape($event['datec']).'</td><td>'.kreaeatsEscape($event['detail']).'</td></tr>'; }
        print '</table><details><summary>'.kreaeatsText('KreaEatsProvenance').'</summary><pre>'.kreaeatsEscape(json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)).'</pre></details></details></section>';
    }

    private function matching(array $s, array $store, array $period, array $summary, $kind, $selected, array $suggestionPlan = array())
    {
        $id = (int) $s['rowid'];
        $sourceRow = $selected ? (int) $selected['source_row'] : 0;
        $expected = $kind === 'sale' ? (int) $s['gross'] : ($kind === 'fee' ? -(int) $s['fees'] : (int) $s['net']);
        $remaining = max(0, $expected - $summary['allocated'][$kind]);
        if ($selected) {
            $used = 0;
            foreach ($this->service->links($id) as $link) { if ($link['kind'] === 'sale' && (int) $link['source_row'] === $sourceRow) { $used += (int) $link['amount']; } }
            $remaining = min($remaining, max(0, (int) $selected['gross'] - $used));
        }
        print '<section class="ke-panel ke-search-panel" id="matches"><div class="ke-heading"><h2>'.kreaeatsText('KreaEatsFind'.ucfirst($kind)).'</h2><a href="'.kreaeatsUrl(array('id'=>$id)).'#orders">'.kreaeatsText('KreaEatsCloseSearch').'</a></div><div class="ke-search-context"><span>'.kreaeatsText('KreaEatsRemaining').'</span><strong>'.kreaeatsMoney($remaining).'</strong>'.($kind === 'bank' ? '<span>'.kreaeatsText('KreaEatsPayoutReference').': '.kreaeatsEscape($s['payout_ref'] ?: '—').'</span>' : '').'</div>';
        if ($selected) { print '<p class="ke-notice">'.kreaeatsText('KreaEatsOrderReference').' '.kreaeatsEscape($selected['order_ref']).' · '.kreaeatsMoney($selected['gross']).' <a href="'.kreaeatsUrl(array('id'=>$id,'kind'=>'sale')).'">'.kreaeatsText('KreaEatsGroupedMode').'</a></p>'; }
        if (!$remaining) { print '<p class="ke-good">'.kreaeatsText($expected >= 0 ? 'KreaEatsNothingToMatch' : 'KreaEatsRefundReview').'</p></section>'; return; }
        if ($selected && !empty($suggestionPlan['suggestions'])) { $this->suggestions($s, $selected, $suggestionPlan); }
        $search = substr(GETPOST('search', 'alphanohtml'), 0, 100);
        if ($selected && !$search && $this->service->usesUberCodes() && empty($suggestionPlan['suggestions'])) { $search = $selected['order_ref']; }
        $from = GETPOST('from', 'alphanohtml') ?: $period['date_start'];
        $to = GETPOST('to', 'alphanohtml') ?: ($kind === 'sale' ? $period['date_end'] : date('Y-m-d', strtotime($period['date_end'].' +45 days')));
        KreaEatsReport::date($from); KreaEatsReport::date($to);
        $page = max(0, GETPOSTINT('candidatepage'));
        $allReceipts = GETPOSTINT('allreceipts') === 1;
        $sort = $this->sortOptions('candidate', array('relevance','ref','date','amount'), 'relevance');
        $params = array_replace($this->detailParams($id), array('id'=>$id, 'kind'=>$kind, 'orderrow'=>$sourceRow, 'search'=>$search, 'from'=>$from, 'to'=>$to, 'allreceipts'=>$allReceipts ? 1 : 0, 'candidatesort'=>$sort[0], 'candidatedir'=>$sort[1]));
        print '<form method="get" action="#matches" class="ke-search-form"><input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value=""><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="kind" value="'.$kind.'"><input type="hidden" name="orderrow" value="'.$sourceRow.'"><label>'.kreaeatsText('KreaEatsSearchReference').'<input name="search" maxlength="100" value="'.kreaeatsEscape($search).'"></label><label>'.kreaeatsText('DateStart').'<input type="date" name="from" value="'.kreaeatsEscape($from).'" required></label><label>'.kreaeatsText('DateEnd').'<input type="date" name="to" value="'.kreaeatsEscape($to).'" required></label><button>'.kreaeatsText('Search').'</button>'.($kind === 'bank' ? '<label class="ke-toggle"><input type="checkbox" name="allreceipts" value="1"'.($allReceipts ? ' checked' : '').'> '.kreaeatsText('KreaEatsShowOtherReceipts').'</label>' : '');
        foreach (array('rowsort','rowdir','rowpage','candidatesort','candidatedir') as $key) {
            if (isset($params[$key])) { print '<input type="hidden" name="'.$key.'" value="'.kreaeatsEscape($params[$key]).'">'; }
        }
        print '</form>';
        $filters = array('start'=>$from, 'end'=>$to, 'amount'=>$remaining, 'offset'=>$page * 50, 'sort'=>$sort[0], 'direction'=>$sort[1]);
        if ($kind === 'bank' && !$allReceipts && $search === '') { $filters['exact_amount'] = $remaining; }
        $total = $this->service->candidateCount($kind, $store, $search, $filters);
        $page = min($page, max(0, (int) ceil($total / 50) - 1));
        $filters['offset'] = $page * 50;
        $params['candidatepage'] = $page;
        $candidates = $this->service->candidates($kind, $store, $search, 0, false, $filters);
        $this->pagination($params, $page, $total, 50, 'candidatepage');
        if (!$candidates) {
            print '<div class="ke-search-empty"><h3>'.kreaeatsText($kind === 'bank' ? 'KreaEatsNoReceiptsTitle' : 'KreaEatsNoDocumentsTitle').'</h3><p>'.kreaeatsText($kind === 'bank' ? 'KreaEatsNoReceiptsHelp' : 'KreaEatsNoCandidates').'</p>';
            if ($kind === 'bank' && !$allReceipts && $search === '') {
                print '<a class="ke-button" href="'.kreaeatsUrl(array_replace($params, array('allreceipts'=>1,'candidatepage'=>0))).'#matches">'.kreaeatsText('KreaEatsShowOtherReceipts').'</a>';
            }
            print '</div></section>'; return;
        }
        print '<div class="ke-scroll"><table><thead><tr>';
        foreach (array('ref'=>'Ref','date'=>'Date','amount'=>'Amount',''=>'KreaEatsAssociateAmount') as $field=>$label) { $this->sortHeading($label, $field, 'candidate', $sort, $params); }
        print '</tr></thead><tbody>';
        foreach (array_slice($candidates, 0, 50) as $c) {
            $available = $this->service->availableAmount($kind, $c['rowid'], $c['amount']);
            $proposed = min($remaining, $available);
            $codeMatch = $selected && !empty($c['uber_codes']) && in_array($selected['order_ref'], $c['uber_codes'], true);
            $codeConflict = $selected && !empty($c['uber_codes']) && !$codeMatch;
            print '<tr><td>'.$this->targetLink($kind, $c['rowid'], $c['ref']).'<span class="ke-sub">'.kreaeatsEscape($c['external_ref']).'</span>';
            if ($codeMatch) { print '<span class="ke-status ke-matched">'.kreaeatsText('KreaEatsCodeMatch').'</span>'; }
            elseif ($available === $remaining) { print '<span class="ke-status">'.kreaeatsText('KreaEatsAmountMatch').'</span>'; }
            if (!empty($c['uber_codes'])) { print '<span class="ke-sub">Uber: '.kreaeatsEscape(implode(', ', $c['uber_codes'])).'</span>'; }
            print '</td><td>'.kreaeatsEscape(date('d/m/Y', strtotime($c['document_date']))).'</td><td class="ke-number">'.kreaeatsMoney(KreaEatsReport::nativeCents($c['amount'])).'<span class="ke-sub">'.kreaeatsText('KreaEatsAvailable').' '.kreaeatsMoney($available).'</span></td><td>';
            if ($proposed > 0 && !$codeConflict) {
                print '<form method="post" class="ke-inline">'; kreaeatsPostFields('allocate', $id);
                print '<input type="hidden" name="kind" value="'.$kind.'"><input type="hidden" name="target" value="'.(int) $c['rowid'].'"><input type="hidden" name="orderrow" value="'.$sourceRow.'"><input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'"><input type="hidden" name="snapshot" value="'.hash('sha256', json_encode($c, JSON_THROW_ON_ERROR)).'"><input type="hidden" name="reason" value="'.kreaeatsText('KreaEatsConfirmedMatch').'"><input class="ke-amount-input" type="number" name="amount" step="0.01" min="0.01" max="'.KreaEatsReport::money($proposed).'" value="'.KreaEatsReport::money($proposed).'" required aria-label="'.kreaeatsText('KreaEatsAssociateAmount').'"><button>'.kreaeatsText('KreaEatsConfirmMatch').'</button></form>';
            } else { print '<span class="ke-muted">'.kreaeatsText($codeConflict ? 'KreaEatsOrderMismatch' : 'KreaEatsAlreadyMatched').'</span>'; }
            print '</td></tr>';
        }
        print '</tbody></table></div>';
        $this->pagination($params, $page, $total, 50, 'candidatepage');
        print '<p class="ke-muted">'.kreaeatsText('KreaEatsManualConfirmHelp').'</p></section>';
    }

    private function suggestions(array $s, array $source, array $plan)
    {
        print '<h3>'.kreaeatsText('KreaEatsApproxSuggestions').'</h3><p class="ke-muted">'.kreaeatsText('KreaEatsApproxHelp').'</p><table><thead><tr><th>'.kreaeatsText('Ref').'</th><th>'.kreaeatsText('KreaEatsApproxEvidence').'</th><th>'.kreaeatsText('KreaEatsActions').'</th></tr></thead><tbody>';
        foreach ($plan['suggestions'] as $match) {
            $target = $match['target'];
            print '<tr><td>'.$this->targetLink('sale', $target['rowid'], $target['ref']).'<span class="ke-sub">'.kreaeatsEscape($target['sale_time'] ?: $target['document_date']).'</span></td><td>'.kreaeatsMoney(KreaEatsReport::nativeCents($target['amount'])).' · '.kreaeatsText('KreaEatsApproxScore').' '.(int) $match['score'].'/100<span class="ke-sub">'.kreaeatsText('KreaEatsApproxTime').' '.($match['seconds'] === null ? kreaeatsText('KreaEatsApproxMissingTime') : (int) round($match['seconds'] / 60).' min').' · '.kreaeatsText('KreaEatsApproxDifference').' '.kreaeatsMoney($match['difference']).'</span></td><td>';
            // Different totals need explicit partial/grouped review in the normal candidate list.
            if ($match['difference'] === 0) {
                unset($target['available'], $target['sale_time']);
                print '<form method="post">'; kreaeatsPostFields('allocate', $s['rowid']);
                print '<input type="hidden" name="kind" value="sale"><input type="hidden" name="target" value="'.(int) $target['rowid'].'"><input type="hidden" name="orderrow" value="'.(int) $source['source_row'].'"><input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'"><input type="hidden" name="snapshot" value="'.hash('sha256', json_encode($target, JSON_THROW_ON_ERROR)).'"><input type="hidden" name="amount" value="'.KreaEatsReport::money($source['gross']).'"><input type="hidden" name="reason" value="'.kreaeatsText('KreaEatsApproxConfirmed').'"><button>'.kreaeatsText('KreaEatsConfirmMatch').'</button></form>';
            } else { print kreaeatsText('KreaEatsApproxAmountReview'); }
            print '</td></tr>';
        }
        print '</tbody></table>';
    }

    private function targetLink($kind, $id, $label)
    {
        $route = $kind === 'sale' ? '/compta/facture/card.php?facid=' : ($kind === 'fee' ? '/fourn/facture/card.php?facid=' : '/compta/bank/line.php?rowid=');
        return '<a href="'.kreaeatsEscape(dol_buildpath($route.(int) $id, 1)).'">'.kreaeatsEscape($label).'</a>';
    }

    private function sortOptions($prefix, array $allowed, $default)
    {
        $sort = GETPOST($prefix.'sort', 'aZ09');
        $direction = GETPOST($prefix.'dir', 'aZ09');
        return array(in_array($sort, $allowed, true) ? $sort : $default, $direction === 'desc' ? 'desc' : 'asc');
    }

    private function detailParams($id)
    {
        $params = array('id'=>(int) $id);
        foreach (array('productsort','kind','search','from','to','rowsort','rowdir','candidatesort','candidatedir') as $key) {
            $value = GETPOST($key, 'alphanohtml');
            if ($value !== '') { $params[$key] = $value; }
        }
        foreach (array('orderrow','allreceipts','rowpage','candidatepage') as $key) {
            if (GETPOSTINT($key)) { $params[$key] = GETPOSTINT($key); }
        }
        return $params;
    }

    private function sortHeading($label, $field, $prefix, array $sort, array $params)
    {
        if ($field === '') { print '<th>'.kreaeatsText($label).'</th>'; return; }
        $active = $sort[0] === $field;
        $params[$prefix.'sort'] = $field;
        $params[$prefix.'dir'] = $active && $sort[1] === 'asc' ? 'desc' : 'asc';
        unset($params[$prefix === 'payout' ? 'page' : ($prefix === 'row' ? 'rowpage' : 'candidatepage')]);
        $anchor = $prefix === 'row' ? '#orders' : ($prefix === 'candidate' ? '#matches' : '');
        print '<th aria-sort="'.($active ? ($sort[1] === 'asc' ? 'ascending' : 'descending') : 'none').'"><a class="ke-sort" href="'.kreaeatsUrl($params).$anchor.'">'.kreaeatsText($label).'<span aria-hidden="true">'.($active ? ($sort[1] === 'asc' ? ' ↑' : ' ↓') : ' ↕').'</span></a></th>';
    }

    private function linkedDocuments(array $links, $id, $canEdit)
    {
        if (!$links) { print '<span class="ke-muted">—</span>'; return; }
        foreach ($links as $link) {
            $snapshot = json_decode($link['snapshot_json'], true, 16, JSON_THROW_ON_ERROR);
            print '<div class="ke-linked-document">';
            print $link['_status']['visible'] ? $this->targetLink($link['kind'], $link['fk_target'], $snapshot['ref']) : kreaeatsText('KreaEatsTargetUnavailable');
            print '<span class="ke-sub">'.kreaeatsText('KreaEatsKind'.ucfirst($link['kind'])).' · '.kreaeatsMoney($link['amount']).'</span>';
            if ($canEdit && ($link['kind'] !== 'bank' || $this->user->hasRight('banque', 'lire'))) {
                print '<details><summary>'.kreaeatsText('KreaEatsUnlink').'</summary><form method="post" class="ke-inline">';
                kreaeatsPostFields('unlink', $id);
                print '<input type="hidden" name="link" value="'.(int) $link['rowid'].'"><input name="reason" required minlength="5" maxlength="1000" placeholder="'.kreaeatsText('KreaEatsReason').'" aria-label="'.kreaeatsText('KreaEatsReason').'"><button>'.kreaeatsText('KreaEatsUnlink').'</button></form></details>';
            }
            print '</div>';
        }
    }

    private function orders(array $s, array $rows, $canEdit, array $autoPlan, array $summary, array $costs)
    {
        $reverse = $this->service->unmatchedUberSales($s['rowid']);
        $entries = KreaEatsLedger::rows($s, $rows, $this->service->links($s['rowid']), $summary['link_status'] ?? array(), $autoPlan, $reverse['rows']);
        if (!$this->user->hasRight('banque', 'lire')) {
            $entries = array_filter($entries, static fn($entry) => $entry['kind'] !== 'bank');
        }
        $sort = $this->sortOptions('row', array('priority','ref','date','gross','fees','net'), 'priority');
        $entries = KreaEatsLedger::sort($entries, $sort[0], $sort[1]);
        $page = max(0, GETPOSTINT('rowpage'));
        $total = count($entries);
        $page = min($page, max(0, (int) ceil($total / 25) - 1));
        $params = array_replace($this->detailParams($s['rowid']), array('rowsort'=>$sort[0], 'rowdir'=>$sort[1]));
        print '<section class="ke-panel" id="orders"><div class="ke-heading"><div><h2>'.kreaeatsText('KreaEatsUnifiedTable').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsUnifiedHelp').'</p></div><a class="ke-button" href="'.kreaeatsUrl(array_replace($params, array('rowsort'=>'priority','rowdir'=>'asc','rowpage'=>0))).'#orders">'.kreaeatsText('KreaEatsProblemsFirst').'</a></div>';
        if ($reverse['state'] === 'available') { print '<p class="ke-notice">'.count($reverse['rows']).' '.kreaeatsText('KreaEatsNativeUnmatchedCount').'</p>'; }
        elseif ($reverse['state'] === 'unconfigured') { print '<p class="ke-notice">'.kreaeatsText('KreaEatsNativeUnconfigured').'</p>'; }
        $this->pagination($params, $page, $total, 25, 'rowpage');
        print '<div class="ke-scroll"><table class="ke-ledger"><thead><tr>';
        foreach (array('ref'=>'KreaEatsOrderReference','date'=>'Date','gross'=>'KreaEatsSales','fees'=>'KreaEatsFees','net'=>'KreaEatsPayout',''=>'KreaEatsLinkedDocuments','priority'=>'Status') as $field=>$label) {
            $this->sortHeading($label, $field, 'row', $sort, $params);
        }
        print '</tr></thead><tbody>';
        foreach (array_slice($entries, $page * 25, 25) as $entry) {
            $row = $entry['source'];
            $native = $entry['native'] ?? null;
            print '<tr class="ke-ledger-'.$entry['style'].'"><td>';
            if ($native) { print '<strong>'.kreaeatsText('KreaEatsNativeSale').'</strong><span class="ke-sub">'.kreaeatsEscape($native['ref']).'</span>'; }
            elseif ($row) { print '<strong>'.kreaeatsEscape($entry['ref']).'</strong>'; }
            else { print '<strong>'.kreaeatsText('KreaEatsPayoutLevel'.ucfirst($entry['kind'])).'</strong><span class="ke-sub">'.kreaeatsText('KreaEatsWholePayout').'</span>'; }
            print '</td><td>'.($entry['date'] !== '' ? kreaeatsEscape(date('d/m/Y', strtotime($entry['date']))) : '—').'</td>';
            foreach (array('gross','fees','net') as $field) { print '<td class="ke-number">'.($entry[$field] === null ? '—' : kreaeatsMoney($entry[$field])).'</td>'; }
            print '<td>';
            if ($native) {
                print $this->targetLink('sale', $native['rowid'], $native['ref']).'<span class="ke-sub">'.kreaeatsMoney(KreaEatsReport::nativeCents($native['amount'])).' · '.kreaeatsEscape($native['external_ref']).'</span>';
                if (!empty($native['uber_codes'])) { print '<span class="ke-sub">Uber: '.kreaeatsEscape(implode(', ', $native['uber_codes'])).'</span>'; }
            } else { $this->linkedDocuments($entry['links'], $s['rowid'], $canEdit); }
            print '</td><td>';
            print '<span class="ke-status ke-'.$entry['style'].'">'.kreaeatsText($entry['label']).'</span>';
            if (!$row && !$native) { print '<span class="ke-sub">'.kreaeatsMoney($entry['used']).' / '.kreaeatsMoney($entry['expected']).'</span>'; }
            if ($canEdit && !$native && (($row && $row['gross'] > 0 && $entry['priority'] !== 4) || (!$row && $entry['priority'] !== 4))) {
                print '<p><a class="ke-button" href="'.kreaeatsUrl(array('id'=>$s['rowid'],'kind'=>$entry['kind'],'orderrow'=>$row ? $row['source_row'] : 0,'rowsort'=>$sort[0],'rowdir'=>$sort[1],'rowpage'=>$page)).'#matches">'.kreaeatsText($row ? 'KreaEatsMatchOrder' : 'KreaEatsFind'.ucfirst($entry['kind'])).'</a></p>';
            }
            if ($row && isset($costs['orders'][(int) $row['source_row']])) {
                $orderProfit = $costs['orders'][(int) $row['source_row']];
                print '<span class="ke-sub">'.kreaeatsText('KreaEatsSalesProfit').': '.($orderProfit['profit'] === null ? kreaeatsText('KreaEatsCost'.ucfirst($orderProfit['state'])) : kreaeatsMoney($orderProfit['profit'])).(!empty($orderProfit['partial']) ? ' · '.kreaeatsText('KreaEatsProfitPartial') : '').'</span>';
            }
            if ($row) {
                print '<details><summary>'.kreaeatsText(isset($costs['orders'][(int) $row['source_row']]) ? 'KreaEatsSaleDetails' : 'KreaEatsOrderDetails').'</summary>';
                $this->saleProfitDetails($costs['orders'][(int) $row['source_row']] ?? array());
                $this->refundDetails($row);
                print '<p>'.kreaeatsText('KreaEatsAdjustments').' '.kreaeatsMoney($row['adjustments']).'</p><pre>'.kreaeatsEscape(json_encode($row['raw'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)).'</pre></details>';
            }
            print '</td></tr>';
        }
        print '</tbody></table></div>';
        $this->pagination($params, $page, $total, 25, 'rowpage');
        print '</section>';
    }

    private function saleProfitDetails(array $cost)
    {
        if (!$cost) { return; }
        print '<div class="ke-sub"><strong>'.kreaeatsText('KreaEatsSalesProfit').'</strong>';
        if (isset($cost['known_cost'])) { print '<p>'.kreaeatsText('KreaEatsKnownProductCosts').': '.kreaeatsMoney($cost['known_cost']).'</p>'; }
        if (!empty($cost['estimated'])) { print '<p>'.kreaeatsText('KreaEatsCurrentCostEstimate').'</p>'; }
        foreach ($cost['missing'] as $product) {
            print '<p>'.kreaeatsText('KreaEatsMissingProductCost').': ';
            if ($product['id']) { print '<a href="'.kreaeatsEscape(dol_buildpath('/product/card.php', 1).'?id='.$product['id']).'">'.kreaeatsEscape($product['ref'].' — '.$product['label']).'</a>'; }
            else { print kreaeatsText('KreaEatsValueUnavailable'); }
            print ' × '.kreaeatsEscape($product['qty']).'</p>';
        }
        print '<p>'.kreaeatsText('KreaEatsSalesProfitHelp').'</p></div>';
    }

    /** Show provider evidence without treating a refund status as its justification. */
    private function refundDetails(array $row)
    {
        $raw = array();
        foreach ($row['raw'] as $key => $value) { $raw[trim($key)] = $value; }
        $status = trim($raw['Order Status'] ?? '');
        $chargeback = $row['components']['Chargeback Amount (incl. VAT)'] ?? 0;
        if ($row['gross'] >= 0 && !$chargeback && strcasecmp($status, 'Refund') !== 0) { return; }
        print '<div class="ke-sub"><strong>'.kreaeatsText('KreaEatsRefundEvidence').'</strong>';
        if ($status !== '') {
            print '<p>'.kreaeatsText('KreaEatsUberOrderStatus').': '.kreaeatsEscape($status).'</p>';
        }
        if ($chargeback) {
            print '<p>'.kreaeatsText('KreaEatsRefundAdjustment').': '.kreaeatsMoney($chargeback).'</p>';
        }
        $description = trim($raw['Other payments description'] ?? '');
        if ($description !== '') {
            print '<p>'.kreaeatsText('KreaEatsUberDescription').': '.kreaeatsEscape($description).'</p>';
        }
        // The verified payment-report schema has no refund-reason field.
        print '<p>'.kreaeatsText('KreaEatsRefundReasonMissing').'</p>';
        print '<details><summary>'.kreaeatsText('KreaEatsRefundReasonWhere').'</summary>';
        print '<p>'.kreaeatsText('KreaEatsRefundReasonGuide').'</p>';
        print '<a href="https://merchants.ubereats.com/manager/" target="_blank" rel="noopener noreferrer">'.kreaeatsText('KreaEatsOpenUberManager').'</a>';
        print '</details></div>';
    }

    private function breakdown(array $rows)
    {
        $totals = array();
        foreach ($rows as $row) { foreach ($row['components'] ?? array() as $name=>$amount) { $totals[$name] = ($totals[$name] ?? 0) + $amount; } }
        if (!$totals) { return; }
        $labels = array('Sales (incl. VAT)'=>'SalesBeforeOffers','Offers on items (incl. VAT)'=>'Offers','Chargeback Amount (incl. VAT)'=>'Chargebacks','Price Adjustments (incl. VAT)'=>'PriceChanges','Bag Fee'=>'BagFee','Marketplace Fee after discount (incl VAT)'=>'MarketplaceFee','Offer Redemption Fee'=>'PromotionFee','VAT On Offer Redemption Fee'=>'PromotionFeeVat','Marketing Adjustment (incl. VAT)'=>'MarketingContribution','Other payments (incl VAT)'=>'OtherPayments');
        print '<section class="ke-panel"><details><summary>'.kreaeatsText('KreaEatsBreakdown').'</summary><p class="ke-muted">'.kreaeatsText('KreaEatsBreakdownHelp').'</p><table>';
        foreach ($totals as $name=>$amount) { if ($amount) { print '<tr><td>'.kreaeatsText('KreaEatsComponent'.$labels[$name]).'</td><td class="ke-number">'.kreaeatsMoney($amount).'</td></tr>'; } }
        print '</table></details></section>';
    }
}
