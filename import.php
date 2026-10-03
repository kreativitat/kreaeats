<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require __DIR__.'/lib/bootstrap.php';
require_once __DIR__.'/class/kreaeatssync.class.php';
require_once __DIR__.'/class/kreaeatsview.class.php';
if (!$user->hasRight('kreaeats', 'import')) { accessforbidden(); }
$stores = $service->stores();
$requestMethod = $_SERVER['REQUEST_METHOD'] === 'POST' ? 2 : 1;
$storeId = GETPOSTINT('store', $requestMethod);
if (!$storeId && count($stores) === 1) { $storeId = (int) $stores[0]['rowid']; }
$start = GETPOST('start', 'alphanohtml', $requestMethod) ?: date('Y-m-d', strtotime('monday last week'));
$end = GETPOST('end', 'alphanohtml', $requestMethod) ?: date('Y-m-d', strtotime('sunday last week'));
$ajax = $_SERVER['REQUEST_METHOD'] === 'POST' && GETPOSTINT('ajax', 2) === 1;
$result = null;
$reports = array();
$status = array();
$error = null;
try {
    KreaEatsReport::date($start); KreaEatsReport::date($end);
    if ($storeId) {
        $store = $service->store($storeId);
        $client = new KreaEatsConnector($conf->entity);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $sync = new KreaEatsSync($service, $client);
            $action = GETPOST('action', 'aZ09', 2);
            if ($action === 'plan' && $ajax) {
                $result = array('plan'=>$sync->plan($storeId, $start, $end, GETPOSTINT('refresh', 2) === 1));
            } elseif ($action === 'sync') { $result = $sync->request($storeId, $start, $end, GETPOSTINT('refresh', 2) === 1); }
            elseif ($action === 'collect') { $result = $sync->collect($storeId, GETPOST('report', 'alphanohtml', 2)); }
            else { throw new RuntimeException('KreaEatsInvalidReport'); }
        }
        if ($ajax) { header('Content-Type: application/json; charset=utf-8'); print json_encode($result + array('token'=>newToken()), JSON_THROW_ON_ERROR); exit; }
        $reports = array_values(array_filter($client->reports($store['store_uuid']), static function ($r) { return $r['report_type'] === 'PAYMENT_DETAILS_REPORT'; }));
        $status = $client->get('/status');
    }
} catch (Throwable $e) {
    if ($ajax) {
        $key = preg_match('/^KreaEats[A-Za-z]+$/D', $e->getMessage()) ? $e->getMessage() : 'KreaEatsUnexpectedError';
        dol_syslog('KreaEats import: '.$key, LOG_WARNING);
        http_response_code(422); header('Content-Type: application/json; charset=utf-8');
        print json_encode(array('error'=>$langs->transnoentities($key), 'token'=>newToken()), JSON_THROW_ON_ERROR); exit;
    }
    $error = $e; kreaeatsError($e);
}
kreaeatsHeader($langs->transnoentities('KreaEatsImport'));
if (!$stores) {
    print '<section class="ke-empty"><h2>'.kreaeatsText('KreaEatsNoRestaurants').'</h2><p>'.kreaeatsText('KreaEatsNoRestaurantsHelp').'</p></section>';
} else {
    if (count($stores) > 1) {
        print '<nav class="ke-restaurants">';
        foreach ($stores as $r) { print '<a href="?mainmenu=billing&amp;leftmenu=&amp;store='.(int) $r['rowid'].'">'.kreaeatsEscape($r['label']).'</a>'; }
        print '</nav>';
    }
    if ($result) {
        foreach ($result['results'] ?? array($result) as $part) {
            $key = $part['state'] === 'imported' ? ($part['rows'] ? 'KreaEatsSyncDone' : 'KreaEatsNoMovements') : 'KreaEatsExport'.ucfirst($part['state']);
            print '<section class="ke-notice" role="status">'.(isset($part['start']) ? KreaEatsView::period($part['start'], $part['end']).' · ' : '').kreaeatsText($key).'</section>';
        }
        print '<a href="'.kreaeatsUrl(array('start'=>$start, 'end'=>$end)).'">'.kreaeatsText('KreaEatsOpenWorkspace').'</a>';
    }
    if (isset($result['automatic_bank'])) {
        $bank = $result['automatic_bank'];
        print '<p class="ke-notice" role="status">'.kreaeatsEscape($langs->transnoentities($bank['skipped'] ? 'KreaEatsAutoNoPermission' : 'KreaEatsBankAutoResult', $bank['matched'])).'</p>';
        if ($bank['failed']) { print '<p class="ke-alert">'.kreaeatsEscape($langs->transnoentities('KreaEatsAutoFailed', $bank['failed'])).'</p>'; }
    }
    if (isset($result['automatic_sales'])) {
        $auto = $result['automatic_sales'];
        print '<p class="ke-notice" role="status">'.kreaeatsEscape($langs->transnoentities($auto['skipped'] ? 'KreaEatsAutoNoPermission' : 'KreaEatsAutoResult', $auto['matched'])).'</p>';
        if ($auto['failed']) { print '<p class="ke-alert">'.kreaeatsEscape($langs->transnoentities('KreaEatsAutoFailed', $auto['failed'])).'</p>'; }
    }
    if ($storeId && isset($store)) {
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsFetchPeriod').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsSyncHelp').'</p><form method="post" id="ke-range-import">';
        $sixMonths = KreaEatsSync::shiftMonths(date('Y-m-d'), -6);
        print '<button type="button" id="ke-six-months" data-start="'.$sixMonths.'" data-end="'.date('Y-m-d').'">'.kreaeatsText('KreaEatsLastSixMonths').'</button>';
        kreaeatsPostFields('sync');
        print '<input type="hidden" name="store" value="'.$storeId.'"><div class="ke-toolbar"><label>'.kreaeatsText('DateStart').'<input type="date" name="start" required max="'.date('Y-m-d').'" value="'.kreaeatsEscape($start).'"></label><label>'.kreaeatsText('DateEnd').'<input type="date" name="end" required max="'.date('Y-m-d').'" value="'.kreaeatsEscape($end).'"></label><button'.(empty($status['reporting_enabled']) ? ' disabled' : '').'>'.kreaeatsText('KreaEatsUpdateData').'</button></div><label class="ke-muted"><input type="checkbox" name="refresh" value="1"> '.kreaeatsText('KreaEatsRefreshExport').'</label></form></section>';
        $labels = array('working'=>$langs->transnoentities('KreaEatsRangeWorking'), 'done'=>$langs->transnoentities('KreaEatsRangeDone'), 'error'=>$langs->transnoentities('KreaEatsRangeError'));
        foreach (array('preserved','imported','pending','sending','available','unknown','collection_failed') as $state) { $labels[$state] = $langs->transnoentities('KreaEatsExport'.($state === 'collection_failed' ? 'Failed' : ucfirst($state))); }
        print '<section id="ke-range-progress" class="ke-notice" hidden data-labels="'.kreaeatsEscape(json_encode($labels, JSON_THROW_ON_ERROR)).'"><p role="status"></p><ol></ol><a href="'.kreaeatsEscape(dol_buildpath('/kreaeats/import.php', 1).'?mainmenu=billing&leftmenu=&store='.$storeId).'">'.kreaeatsText('KreaEatsRefreshHistory').'</a></section>';
        print '<script src="'.kreaeatsEscape(dol_buildpath('/kreaeats/js/import.js', 1)).'?v='.filemtime(__DIR__.'/js/import.js').'" defer></script>';
        if (!$error && empty($status['reporting_enabled'])) { print '<p class="ke-notice">'.kreaeatsText('KreaEatsReportingDisabled').'</p>'; }
        $batches = $service->batches($storeId);
        $imported = array();
        $listed = array_column($reports, 'id');
        foreach ($batches as $b) {
            $imported[$b['report_id']] = $b;
            if (!in_array($b['report_id'], $listed, true)) {
                $reports[] = array('id'=>$b['report_id'], 'state'=>'complete', 'start_date'=>$b['date_start'], 'end_date'=>$b['date_end']);
                $listed[] = $b['report_id'];
            }
        }
        print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsDataHistory').'</h2><div class="ke-scroll"><table><thead><tr><th>'.kreaeatsText('KreaEatsPeriod').'</th><th>'.kreaeatsText('Status').'</th><th>'.kreaeatsText('KreaEatsActions').'</th></tr></thead><tbody>';
        foreach ($reports as $r) {
            $b = $imported[$r['id']] ?? null;
            $state = $b ? ((int) $b['superseded_by'] ? 'archived' : ((int) $b['payouts'] ? 'imported' : 'empty')) : $r['state'];
            print '<tr><td>'.KreaEatsView::period($r['start_date'], $r['end_date']).'</td><td><span class="ke-status">'.kreaeatsText('KreaEatsExport'.ucfirst($state)).'</span>'.($b ? '<span class="ke-sub">'.kreaeatsText('KreaEatsUpdatedAt').' '.kreaeatsEscape($b['datec']).'</span>' : '').'</td><td>';
            if ($b) {
                if (!(int) $b['superseded_by']) { print '<a href="'.kreaeatsUrl(array('start'=>$r['start_date'],'end'=>$r['end_date'])).'">'.kreaeatsText('KreaEatsOpenWorkspace').'</a>'; }
            } else {
                print '<form method="post">'; kreaeatsPostFields('collect');
                print '<input type="hidden" name="store" value="'.$storeId.'"><input type="hidden" name="report" value="'.kreaeatsEscape($r['id']).'"><button>'.kreaeatsText($r['state'] === 'complete' ? 'KreaEatsLoadData' : 'KreaEatsCheckReady').'</button></form>';
            }
            print '</td></tr>';
        }
        if (!$reports) { print '<tr><td colspan="3">'.kreaeatsText('KreaEatsNoDataYet').'</td></tr>'; }
        print '</tbody></table></div></section>';
    }
}
kreaeatsFooter();
