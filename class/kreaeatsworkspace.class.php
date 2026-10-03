<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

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
        KreaEatsReport::date($start); KreaEatsReport::date($end);
        if ($start > $end) { throw new RuntimeException('KreaEatsInvalidPeriod'); }
        $page = max(0, GETPOSTINT('page'));
        $params = array('start'=>$start, 'end'=>$end);
        $totals = $this->service->dashboard($start, $end);
        $stores = $this->service->stores();
        print '<div class="ke-heading"><div><h2>'.kreaeatsText('KreaEatsOverview').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsOverviewHelp').'</p></div>';
        if ($this->user->hasRight('kreaeats', 'import') && $stores) { print '<a class="ke-primary" href="'.kreaeatsUrl(array(), 'import.php').'">'.kreaeatsText('KreaEatsUpdateData').'</a>'; }
        print '</div><form method="get" class="ke-toolbar"><input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value=""><label>'.kreaeatsText('DateStart').'<input type="date" name="start" value="'.kreaeatsEscape($start).'" required></label><label>'.kreaeatsText('DateEnd').'<input type="date" name="end" value="'.kreaeatsEscape($end).'" required></label><button>'.kreaeatsText('KreaEatsApplyPeriod').'</button></form>';
        print '<section class="ke-kpis">';
        foreach (array(array('KreaEatsSales', $totals['gross'], 'KreaEatsSalesHint'), array('KreaEatsFees', -$totals['fees'], 'KreaEatsFeesHint'), array('KreaEatsPayout', $totals['net'], 'KreaEatsPayoutHint'), array('KreaEatsBankMatched', $totals['bank'], 'KreaEatsBankHint')) as $card) {
            print '<article><span>'.kreaeatsText($card[0]).'</span><strong>'.kreaeatsMoney($card[1]).'</strong><small>'.kreaeatsText($card[2]).'</small></article>';
        }
        print '</section><p class="ke-muted">'.kreaeatsText('KreaEatsPeriodHelp').'</p>';
        print KreaEatsView::statusHelp();
        if ($this->user->hasRight('kreaeats', 'reconcile')) { $this->automaticSalesForm(0, $start, $end); $this->automaticBankForm(0, $start, $end); }
        $rows = $this->service->settlements(0, $page * 50, $start, $end);
        $next = count($rows) > 50;
        $this->pagination($params, $page, $next);
        if (!$rows) {
            $empty = false;
            foreach ($this->service->batches() as $batch) {
                if (!(int) $batch['superseded_by'] && $batch['date_start'] <= $end && $batch['date_end'] >= $start && !(int) $batch['payouts']) { $empty = true; }
            }
            print '<section class="ke-empty"><h2>'.kreaeatsText(!$stores ? 'KreaEatsNoRestaurants' : ($empty ? 'KreaEatsNoMovements' : 'KreaEatsEmptyTitle')).'</h2><p>'.kreaeatsText(!$stores ? 'KreaEatsNoRestaurantsHelp' : ($empty ? 'KreaEatsEmptyVerifiedHelp' : 'KreaEatsEmptyBody')).'</p></section>';
        } else {
            print '<section class="ke-panel"><div class="ke-heading"><h2>'.kreaeatsText('KreaEatsSettlements').'</h2><span class="ke-muted">'.(int) $totals['payouts'].' '.kreaeatsText('KreaEatsGroups').'</span></div><div class="ke-scroll"><table><thead><tr>';
            foreach (array('KreaEatsPeriod','KreaEatsPayout','KreaEatsProgress','Status','KreaEatsActions') as $label) { print '<th>'.kreaeatsText($label).'</th>'; }
            print '</tr></thead><tbody>';
            foreach (array_slice($rows, 0, 50) as $row) {
                $s = $this->service->settlement($row['rowid']);
                $summary = $this->service->summary($s);
                $evidence = json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
                $dates = array_filter(array_column($evidence, 'payout_date'));
                print '<tr><td><a class="ke-period-link" href="'.kreaeatsUrl(array('id'=>$s['rowid'])).'">'.KreaEatsView::movementPeriod($row).'</a><span class="ke-sub">'.kreaeatsEscape($row['label']).' · '.count($evidence).' '.kreaeatsText('KreaEatsReportLines').'</span></td><td class="ke-number"><strong>'.kreaeatsMoney($s['net']).'</strong><span class="ke-sub">'.($dates ? kreaeatsText('KreaEatsPayoutDate').' '.kreaeatsEscape(date('d/m/Y', strtotime(max($dates)))) : kreaeatsText('KreaEatsNotSettledYet')).'</span></td><td><div class="ke-checklist">';
                foreach (array('sale'=>(int) $s['gross'], 'fee'=>-(int) $s['fees'], 'bank'=>(int) $s['net']) as $kind=>$amount) {
                    $done = $amount === $summary['allocated'][$kind] && !in_array($summary['state'], array('stale','investigate'), true);
                    print '<span class="'.($done ? 'ke-good' : 'ke-muted').'">'.($done ? '&#10003; ' : '&#9675; ').kreaeatsText('KreaEatsShort'.ucfirst($kind)).'</span>';
                }
                print '</div></td><td>'.KreaEatsView::status($summary['state']).'</td><td><a class="ke-button" href="'.kreaeatsUrl(array('id'=>$s['rowid'])).'">'.kreaeatsText('KreaEatsReconcile').'</a></td></tr>';
            }
            print '</tbody></table></div></section>';
        }
        $this->pagination($params, $page, $next);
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
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsBankAutoTitle').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsBankAutoHelp').'</p>';
        if ($id) { print '<p class="ke-notice">'.kreaeatsText('KreaEatsBankAuto'.ucfirst($plan['state'])).'</p>'; }
        if ($this->user->hasRight('kreaeats', 'reconcile')) {
            print '<form method="post">'; kreaeatsPostFields('autobank', $id);
            if (!$id) { print '<input type="hidden" name="start" value="'.kreaeatsEscape($start).'"><input type="hidden" name="end" value="'.kreaeatsEscape($end).'">'; }
            print '<button>'.kreaeatsText('KreaEatsBankAutoRun').'</button></form>';
        }
        print '</section>';
    }

    private function pagination(array $params, $page, $next, $name = 'page')
    {
        if (!$page && !$next) { return; }
        print '<nav class="ke-pagination" aria-label="'.kreaeatsText('KreaEatsPages').'">';
        if ($page) { print '<a href="'.kreaeatsUrl(array_merge($params, array($name=>$page - 1))).'">← '.kreaeatsText('Previous').'</a>'; }
        print '<span>'.($page + 1).'</span>';
        if ($next) { print '<a href="'.kreaeatsUrl(array_merge($params, array($name=>$page + 1))).'">'.kreaeatsText('Next').' →</a>'; }
        print '</nav>';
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
        print KreaEatsView::statusHelp();
        $autoPlan = !$archived ? $this->service->automaticSalesPlan($id) : array();
        if ($canEdit) { $this->automaticSalesForm($id, '', '', $autoPlan); }
        if (!$archived) { $this->automaticBankForm($id, '', '', $this->service->automaticBankPlan($id)); }
        if ($s['payout_ref'] === '') { print '<p class="ke-notice">'.kreaeatsText('KreaEatsPendingHelp').'</p>'; }
        $difference = (int) $s['gross'] + (int) $s['fees'] + (int) $s['adjustments'] - (int) $s['net'];
        print '<section class="ke-waterfall">';
        foreach (array('KreaEatsSales'=>$s['gross'], 'KreaEatsFees'=>$s['fees'], 'KreaEatsAdjustments'=>$s['adjustments'], 'KreaEatsPayout'=>$s['net']) as $key=>$value) {
            print '<div><span>'.kreaeatsText($key).'</span><strong>'.kreaeatsMoney($value).'</strong></div>';
        }
        print '</section>';
        if ($difference) { print '<p class="ke-alert">'.kreaeatsText('KreaEatsArithmeticDifference').': '.kreaeatsMoney($difference).'</p>'; }
        $kind = GETPOST('kind', 'aZ09');
        $kind = in_array($kind, array('sale','fee','bank'), true) ? $kind : 'bank';
        $sourceRow = max(0, GETPOSTINT('orderrow'));
        $selected = null;
        foreach ($rows as $row) { if ((int) $row['source_row'] === $sourceRow) { $selected = $row; } }
        if ($selected) { $kind = 'sale'; } else { $sourceRow = 0; }
        print '<section class="ke-match-cards">';
        foreach (array('sale'=>(int) $s['gross'], 'fee'=>-(int) $s['fees'], 'bank'=>(int) $s['net']) as $type=>$expected) {
            $matched = $summary['allocated'][$type];
            $remaining = $expected - $matched;
            print '<a class="ke-match-card'.($type === $kind ? ' is-selected' : '').'" href="'.kreaeatsUrl(array('id'=>$id, 'kind'=>$type)).'#matches"><span>'.kreaeatsText('KreaEatsMatch'.ucfirst($type)).'</span><strong>'.kreaeatsMoney($matched).' <small>/ '.kreaeatsMoney($expected).'</small></strong><div class="ke-meter"><span style="width:'.($expected > 0 ? min(100, max(0, (int) ($matched * 100 / $expected))) : 0).'%"></span></div><small>'.kreaeatsText($remaining ? 'KreaEatsRemaining' : 'KreaEatsComplete').($remaining ? ' '.kreaeatsMoney($remaining) : '').'</small></a>';
        }
        print '</section>';
        if ($canEdit) { $this->matching($s, $store, $period, $summary, $kind, $selected, $autoPlan[$sourceRow] ?? array()); }
        $this->links($id, $store, $canEdit);
        $this->orders($s, $rows, $canEdit, $autoPlan);
        $this->breakdown($rows);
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
        print '<section class="ke-panel" id="matches"><h2>'.kreaeatsText('KreaEatsMatch'.ucfirst($kind)).'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsMatchHelp'.ucfirst($kind)).'</p>';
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
        $params = array('id'=>$id, 'kind'=>$kind, 'orderrow'=>$sourceRow, 'search'=>$search, 'from'=>$from, 'to'=>$to, 'allreceipts'=>$allReceipts ? 1 : 0);
        print '<form method="get" class="ke-toolbar"><input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value=""><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="kind" value="'.$kind.'"><input type="hidden" name="orderrow" value="'.$sourceRow.'"><label>'.kreaeatsText('KreaEatsSearchReference').'<input name="search" maxlength="100" value="'.kreaeatsEscape($search).'"></label><label>'.kreaeatsText('DateStart').'<input type="date" name="from" value="'.kreaeatsEscape($from).'" required></label><label>'.kreaeatsText('DateEnd').'<input type="date" name="to" value="'.kreaeatsEscape($to).'" required></label><button>'.kreaeatsText('Search').'</button>'.($kind === 'bank' ? '<label class="ke-toggle"><input type="checkbox" name="allreceipts" value="1"'.($allReceipts ? ' checked' : '').'> '.kreaeatsText('KreaEatsShowOtherReceipts').'</label>' : '').'</form>';
        $filters = array('start'=>$from, 'end'=>$to, 'amount'=>$remaining, 'offset'=>$page * 50);
        if ($kind === 'bank' && !$allReceipts && $search === '') { $filters['exact_amount'] = $remaining; }
        $candidates = $this->service->candidates($kind, $store, $search, 0, false, $filters);
        $next = count($candidates) > 50;
        $this->pagination($params, $page, $next, 'candidatepage');
        print '<div class="ke-scroll"><table><thead><tr><th>'.kreaeatsText('Ref').'</th><th>'.kreaeatsText('Date').'</th><th>'.kreaeatsText('Amount').'</th><th>'.kreaeatsText('KreaEatsAssociateAmount').'</th></tr></thead><tbody>';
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
        if (!$candidates) { print '<tr><td colspan="4"><p>'.kreaeatsText('KreaEatsNoCandidates').'</p></td></tr>'; }
        print '</tbody></table></div>';
        $this->pagination($params, $page, $next, 'candidatepage');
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

    private function links($id, array $store, $canEdit)
    {
        $links = $this->service->links($id);
        if (!$links) { return; }
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsLinkedEvidence').'</h2><div class="ke-scroll"><table>';
        foreach ($links as $link) {
            $snapshot = json_decode($link['snapshot_json'], true, 16, JSON_THROW_ON_ERROR);
            $visible = $this->service->candidates($link['kind'], $store, '', $link['fk_target']);
            print '<tr><td>'.kreaeatsText('KreaEatsKind'.ucfirst($link['kind'])).'</td><td>'.($visible ? $this->targetLink($link['kind'], $link['fk_target'], $snapshot['ref']) : kreaeatsText('KreaEatsTargetUnavailable')).'</td><td class="ke-number">'.kreaeatsMoney($link['amount']).'</td><td>';
            if ($canEdit) { print '<details><summary>'.kreaeatsText('KreaEatsUnlink').'</summary><form method="post" class="ke-inline">'; kreaeatsPostFields('unlink', $id); print '<input type="hidden" name="link" value="'.(int) $link['rowid'].'"><input name="reason" required minlength="5" maxlength="1000" placeholder="'.kreaeatsText('KreaEatsReason').'" aria-label="'.kreaeatsText('KreaEatsReason').'"><button>'.kreaeatsText('KreaEatsUnlink').'</button></form></details>'; }
            print '</td></tr>';
        }
        print '</table></div></section>';
    }

    private function orders(array $s, array $rows, $canEdit, array $autoPlan)
    {
        $page = max(0, GETPOSTINT('rowpage'));
        $next = count($rows) > ($page + 1) * 25;
        $params = array('id'=>$s['rowid']);
        $used = array();
        foreach ($this->service->links($s['rowid']) as $link) { if ($link['kind'] === 'sale') { $used[(int) $link['source_row']] = ($used[(int) $link['source_row']] ?? 0) + (int) $link['amount']; } }
        print '<section class="ke-panel" id="orders"><h2>'.kreaeatsText('KreaEatsOrders').'</h2>';
        $this->pagination($params, $page, $next, 'rowpage');
        print '<div class="ke-scroll"><table><thead><tr>';
        foreach (array('KreaEatsOrderReference','Date','KreaEatsSales','KreaEatsFees','KreaEatsPayout','KreaEatsActions') as $label) { print '<th>'.kreaeatsText($label).'</th>'; }
        print '</tr></thead><tbody>';
        foreach (array_slice($rows, $page * 25, 25) as $row) {
            print '<tr><td>'.kreaeatsEscape($row['order_ref'] ?: ($row['raw']['Other payments description'] ?? '—')).'</td><td>'.(!empty($row['order_date']) ? kreaeatsEscape(date('d/m/Y', strtotime($row['order_date']))) : '—').'</td>';
            foreach (array('gross','fees','net') as $field) { print '<td class="ke-number">'.kreaeatsMoney($row[$field]).'</td>'; }
            print '<td>';
            if (($autoPlan[$row['source_row']]['method'] ?? '') === 'approximate') { print '<span class="ke-sub">'.kreaeatsText('KreaEatsApproxMethod').'</span>'; }
            if (isset($autoPlan[$row['source_row']]) && $row['gross'] > 0) { print '<span class="ke-sub">'.kreaeatsText(($autoPlan[$row['source_row']]['state'] === 'ready' && ($autoPlan[$row['source_row']]['method'] ?? '') === 'approximate') ? 'KreaEatsApproxReady' : 'KreaEatsAuto'.ucfirst($autoPlan[$row['source_row']]['state'])).'</span>'; }
            if ($row['gross'] > 0 && $canEdit) {
                print '<a href="'.kreaeatsUrl(array('id'=>$s['rowid'],'kind'=>'sale','orderrow'=>$row['source_row'])).'#matches">'.kreaeatsText(($used[$row['source_row']] ?? 0) === $row['gross'] ? 'KreaEatsComplete' : 'KreaEatsMatchOrder').'</a>';
            } elseif ($row['gross'] < 0) { print '<span class="ke-warning">'.kreaeatsText('KreaEatsRefundReview').'</span>'; }
            $this->refundDetails($row);
            print '<details><summary>'.kreaeatsText('KreaEatsOrderDetails').'</summary><p>'.kreaeatsText('KreaEatsAdjustments').' '.kreaeatsMoney($row['adjustments']).'</p><pre>'.kreaeatsEscape(json_encode($row['raw'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)).'</pre></details></td></tr>';
        }
        print '</tbody></table></div>';
        $this->pagination($params, $page, $next, 'rowpage');
        print '</section>';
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
