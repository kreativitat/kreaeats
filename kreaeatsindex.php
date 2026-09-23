<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require __DIR__.'/lib/bootstrap.php';
require_once __DIR__.'/class/kreaeatsview.class.php';
$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($action === 'allocate') {
            $service->allocate($id, GETPOST('kind', 'aZ09'), GETPOSTINT('target'), KreaEatsReport::cents(GETPOST('amount', 'alphanohtml')), GETPOST('reason', 'alphanohtml'), GETPOST('snapshot', 'alphanohtml'), GETPOSTINT('orderrow'), GETPOST('request_key', 'alphanohtml'));
        } elseif ($action === 'unlink') {
            $service->unlink($id, GETPOSTINT('link'), GETPOST('reason', 'alphanohtml'));
        } elseif ($action === 'review') {
            $service->review($id, GETPOST('reason', 'alphanohtml'));
        } else {
            throw new RuntimeException('KreaEatsInvalidAllocation');
        }
        setEventMessages($langs->trans('KreaEatsSaved'), null, 'mesgs');
        header('Location: '.dol_buildpath('/kreaeats/kreaeatsindex.php', 1).'?mainmenu=billing&leftmenu=&id='.$id);
        exit;
    }
} catch (Throwable $e) {
    kreaeatsError($e);
}
kreaeatsHeader($langs->transnoentities('KreaEatsReconciliation'));
print '<p class="ke-notice">'.kreaeatsText('KreaEatsEvidenceOnly').'</p>';
try {
    if (!$id) {
        $storeId = GETPOSTINT('store');
        $page = max(0, GETPOSTINT('page'));
        $stores = $service->stores();
        print '<form method="get" class="ke-toolbar"><input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value=""><label>'.kreaeatsText('KreaEatsRestaurant').' <select name="store"><option value="0">'.kreaeatsText('KreaEatsAllRestaurants').'</option>';
        foreach ($stores as $store) {
            print '<option value="'.(int) $store['rowid'].'"'.($storeId === (int) $store['rowid'] ? ' selected' : '').'>'.kreaeatsEscape($store['label']).'</option>';
        }
        print '</select></label><button>'.kreaeatsText('Search').'</button></form>';
        $settlements = $service->settlements($storeId, $page * 50);
        $next = count($settlements) > 50;
        $settlements = array_slice($settlements, 0, 50);
        if (!$settlements) {
            print '<section class="ke-empty"><h2>'.kreaeatsText('KreaEatsEmptyTitle').'</h2><p>'.kreaeatsText('KreaEatsEmptyBody').'</p><a href="'.dol_buildpath('/kreaeats/import.php', 1).'?mainmenu=billing&amp;leftmenu=">'.kreaeatsText('KreaEatsImport').'</a></section>';
        } else {
            print '<section class="ke-panel ke-scroll"><h2>'.kreaeatsText('KreaEatsSettlements').'</h2><table><thead><tr>';
            foreach (array('KreaEatsRestaurant','KreaEatsPayoutReference','KreaEatsSales','KreaEatsFees','KreaEatsPayout','Status') as $key) {
                print '<th>'.kreaeatsText($key).'</th>';
            }
            print '</tr></thead><tbody>';
            foreach ($settlements as $row) {
                $s = $service->settlement($row['rowid']);
                $summary = $service->summary($s);
                print '<tr><td>'.kreaeatsEscape($row['label']).'<span class="ke-sub">'.kreaeatsEscape($row['date_start'].' — '.$row['date_end']).'</span></td><td><a href="?mainmenu=billing&leftmenu=&id='.(int) $row['rowid'].'">'.($row['payout_ref'] !== '' ? kreaeatsEscape($row['payout_ref']) : kreaeatsText('KreaEatsStatePending')).'</a></td>';
                foreach (array((int) $row['gross'], -(int) $row['fees'], (int) $row['net']) as $amount) {
                    print '<td class="ke-number">'.KreaEatsReport::money($amount).' EUR</td>';
                }
                print '<td>'.KreaEatsView::status($summary['state']).'</td></tr>';
            }
            print '</tbody></table></section>';
        }
        print '<div class="ke-toolbar">';
        if ($page > 0) {
            print '<a href="?mainmenu=billing&leftmenu=&store='.$storeId.'&page='.($page - 1).'">'.kreaeatsText('Previous').'</a>';
        }
        if ($next) {
            print '<a href="?mainmenu=billing&leftmenu=&store='.$storeId.'&page='.($page + 1).'">'.kreaeatsText('Next').'</a>';
        }
        print '</div>';
    } else {
        $s = $service->settlement($id);
        $store = $service->store($s['fk_store']);
        $summary = $service->summary($s);
        print '<h2>'.kreaeatsEscape($store['label']).' <span class="ke-sub">'.kreaeatsEscape($s['payout_ref']).'</span></h2>';
        KreaEatsView::flow($s, $summary);
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsLinkedEvidence').'</h2><div class="ke-scroll"><table><thead><tr><th>'.kreaeatsText('Type').'</th><th>'.kreaeatsText('Ref').'</th><th>'.kreaeatsText('Amount').'</th><th>'.kreaeatsText('KreaEatsReason').'</th><th>'.kreaeatsText('Actions').'</th></tr></thead><tbody>';
        foreach ($service->links($id) as $link) {
            $snapshot = json_decode($link['snapshot_json'], true, 16, JSON_THROW_ON_ERROR);
            $route = $link['kind'] === 'sale' ? '/compta/facture/card.php?facid=' : ($link['kind'] === 'fee' ? '/fourn/facture/card.php?facid=' : '/compta/bank/line.php?rowid=');
            $visibleTarget = $service->candidates($link['kind'], $store, '', $link['fk_target']);
            $reference = $visibleTarget ? '<a href="'.kreaeatsEscape(dol_buildpath($route.(int) $link['fk_target'], 1)).'">'.kreaeatsEscape($snapshot['ref']).'</a>' : kreaeatsText('KreaEatsTargetUnavailable');
            print '<tr><td>'.kreaeatsText('KreaEatsKind'.ucfirst($link['kind'])).'</td><td>'.$reference.'</td><td>'.KreaEatsReport::money((int) $link['amount']).' EUR</td><td>'.kreaeatsEscape($link['reason']).((int) $link['source_row'] > 0 ? '<span class="ke-sub">'.kreaeatsText('KreaEatsSourceRow').' #'.(int) $link['source_row'].'</span>' : '').'</td><td>';
            if ($user->hasRight('kreaeats', 'reconcile')) {
                print '<form method="post" class="ke-inline">';
                kreaeatsPostFields('unlink', $id);
                print '<input type="hidden" name="link" value="'.(int) $link['rowid'].'"><input name="reason" required minlength="5" maxlength="1000" aria-label="'.kreaeatsText('KreaEatsReason').'" placeholder="'.kreaeatsText('KreaEatsReason').'"><button>'.kreaeatsText('KreaEatsUnlink').'</button></form>';
            }
            print '</td></tr>';
        }
        print '</tbody></table></div></section>';
        $kind = GETPOST('kind', 'aZ09');
        $kind = in_array($kind, array('sale', 'fee', 'bank'), true) ? $kind : 'sale';
        $search = GETPOST('search', 'alphanohtml');
        $orderRow = GETPOSTINT('orderrow');
        $selectedOrder = null;
        foreach (json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR) as $row) {
            if ((int) $row['source_row'] === $orderRow) { $selectedOrder = $row; }
        }
        if ($selectedOrder) {
            $kind = 'sale';
            if ($search === '' && $service->usesUberCodes()) { $search = $selectedOrder['order_ref']; }
            print '<p class="ke-notice">'.kreaeatsText('KreaEatsSelectedOrder').' '.kreaeatsEscape($selectedOrder['order_ref']).' — '.KreaEatsReport::money($selectedOrder['gross']).' EUR <a href="?mainmenu=billing&leftmenu=&id='.$id.'">'.kreaeatsText('KreaEatsGroupedMode').'</a></p>';
        } else { $orderRow = 0; }
        print '<section class="ke-panel"><h2 id="find-evidence">'.kreaeatsText('KreaEatsFindEvidence').'</h2><p>'.kreaeatsText('KreaEatsCandidateHelp').'</p><form method="get" class="ke-toolbar"><input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value=""><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="orderrow" value="'.$orderRow.'"><select name="kind" aria-label="'.kreaeatsText('Type').'">';
        foreach (array('sale','fee','bank') as $option) {
            print '<option value="'.$option.'"'.($option === $kind ? ' selected' : '').'>'.kreaeatsText('KreaEatsKind'.ucfirst($option)).'</option>';
        }
        print '</select><input name="search" maxlength="100" value="'.kreaeatsEscape($search).'" placeholder="'.kreaeatsText('KreaEatsSearchReference').'"><button>'.kreaeatsText('Search').'</button></form><div class="ke-scroll"><table><thead><tr><th>'.kreaeatsText('Ref').'</th><th>'.kreaeatsText('Date').'</th><th>'.kreaeatsText('Amount').'</th><th>'.kreaeatsText('KreaEatsAllocation').'</th></tr></thead><tbody>';
        foreach ($service->candidates($kind, $store, substr($search, 0, 100)) as $candidate) {
            print '<tr><td>'.kreaeatsEscape($candidate['ref']).'<span class="ke-sub">'.kreaeatsEscape($candidate['external_ref']).'</span>'.(!empty($candidate['uber_codes']) ? '<span class="ke-sub">Uber: '.kreaeatsEscape(implode(', ', $candidate['uber_codes'])).'</span>' : '').'</td><td>'.kreaeatsEscape($candidate['document_date']).'</td><td>'.kreaeatsEscape($candidate['amount']).' EUR</td><td>';
            if ($user->hasRight('kreaeats', 'reconcile')) {
                print '<form method="post" class="ke-inline">';
                kreaeatsPostFields('allocate', $id);
                print '<input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'">';
                print '<input type="hidden" name="kind" value="'.$kind.'"><input type="hidden" name="orderrow" value="'.$orderRow.'"><input type="hidden" name="target" value="'.(int) $candidate['rowid'].'"><input type="hidden" name="snapshot" value="'.hash('sha256', json_encode($candidate, JSON_THROW_ON_ERROR)).'"><input name="amount" size="9" required pattern="[0-9]+([.][0-9]{1,2})?" placeholder="0.00" aria-label="'.kreaeatsText('Amount').'"><input name="reason" required minlength="5" maxlength="1000" placeholder="'.kreaeatsText('KreaEatsReason').'" aria-label="'.kreaeatsText('KreaEatsReason').'"><button>'.kreaeatsText('KreaEatsAllocate').'</button></form>';
            }
            print '</td></tr>';
        }
        print '</tbody></table></div></section>';
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsExplanation').'</h2><p>'.kreaeatsText('KreaEatsExplanationHelp').'</p><p>'.nl2br(kreaeatsEscape($s['review_note'])).'</p>';
        if ($user->hasRight('kreaeats', 'reconcile')) {
            print '<form method="post" class="ke-inline">';
            kreaeatsPostFields('review', $id);
            print '<input name="reason" minlength="5" maxlength="2000" required aria-label="'.kreaeatsText('KreaEatsExplanation').'"><button>'.kreaeatsText('Save').'</button></form>';
        }
        print '</section><section class="ke-panel"><details><summary>'.kreaeatsText('KreaEatsSourceRows').'</summary><p>'.kreaeatsText('KreaEatsSourceRowsHelp').'</p><div class="ke-scroll"><table><thead><tr><th>'.kreaeatsText('KreaEatsOrderReference').'</th><th>'.kreaeatsText('KreaEatsSales').'</th><th>'.kreaeatsText('KreaEatsFees').'</th><th>'.kreaeatsText('KreaEatsAdjustments').'</th><th>'.kreaeatsText('KreaEatsPayout').'</th><th>'.kreaeatsText('KreaEatsOriginalEvidence').'</th></tr></thead><tbody>';
        $evidence = json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
        $rowPage = max(0, GETPOSTINT('rowpage'));
        $rowAllocations = array();
        foreach ($service->links($id) as $link) {
            $rowAllocations[(int) $link['source_row']] = ($rowAllocations[(int) $link['source_row']] ?? 0) + (int) $link['amount'];
        }
        foreach (array_slice($evidence, $rowPage * 100, 100) as $row) {
            print '<tr><td>'.kreaeatsEscape($row['order_ref']).'<span class="ke-sub">#'.(int) $row['source_row'].'</span><span class="ke-sub">'.kreaeatsText('KreaEatsAllocated').': '.KreaEatsReport::money($rowAllocations[(int) $row['source_row']] ?? 0).'</span>'.($row['gross'] > 0 ? '<a href="?mainmenu=billing&leftmenu=&id='.$id.'&orderrow='.(int) $row['source_row'].'#find-evidence">'.kreaeatsText('KreaEatsMatchOrder').'</a>' : '').'</td>';
            foreach (array('gross','fees','adjustments','net') as $column) {
                print '<td>'.KreaEatsReport::money($row[$column]).'</td>';
            }
            print '<td><details><summary>'.kreaeatsText('Show').'</summary><pre>'.kreaeatsEscape(json_encode($row['raw'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)).'</pre></details></td></tr>';
        }
        print '</tbody></table></div>';
        if ($rowPage > 0) {
            print '<a href="?mainmenu=billing&leftmenu=&id='.$id.'&rowpage='.($rowPage - 1).'">'.kreaeatsText('Previous').'</a> ';
        }
        if (count($evidence) > ($rowPage + 1) * 100) {
            print '<a href="?mainmenu=billing&leftmenu=&id='.$id.'&rowpage='.($rowPage + 1).'">'.kreaeatsText('Next').'</a>';
        }
        print '</details></section><section class="ke-panel"><details><summary>'.kreaeatsText('KreaEatsAudit').'</summary><table>';
        foreach ($service->history($id) as $event) {
            print '<tr><td>'.kreaeatsEscape($event['datec']).'</td><td>#'.(int) $event['fk_user_author'].'</td><td>'.kreaeatsEscape($event['event']).'</td><td>'.kreaeatsEscape($event['detail']).'</td></tr>';
        }
        print '</table></details></section>';
        print '<section class="ke-panel"><details><summary>'.kreaeatsText('KreaEatsProvenance').'</summary><pre>'.kreaeatsEscape(json_encode($service->provenance($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)).'</pre></details></section>';
    }
} catch (Throwable $e) {
    kreaeatsError($e);
    print '<p class="ke-notice">'.kreaeatsText('KreaEatsUnavailable').'</p>';
}
kreaeatsFooter();
