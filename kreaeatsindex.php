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
        if ($action === 'autosales') {
            $result = $id ? array('matched'=>$service->automaticSales($id), 'failed'=>0) : $service->automaticSalesPeriod(GETPOST('start', 'alphanohtml'), GETPOST('end', 'alphanohtml'));
            setEventMessages($langs->trans('KreaEatsAutoResult', $result['matched']), null, 'mesgs');
            if ($result['failed']) { setEventMessages($langs->trans('KreaEatsAutoFailed', $result['failed']), null, 'warnings'); }
        } elseif ($action === 'autobank') {
            $result = $id ? array('matched'=>$service->automaticBank($id), 'failed'=>0) : $service->automaticBankPeriod(GETPOST('start', 'alphanohtml'), GETPOST('end', 'alphanohtml'));
            setEventMessages($langs->trans('KreaEatsBankAutoResult', $result['matched']), null, 'mesgs');
            if ($result['failed']) { setEventMessages($langs->trans('KreaEatsAutoFailed', $result['failed']), null, 'warnings'); }
        } elseif ($action === 'allocate') {
            $service->allocate($id, GETPOST('kind', 'aZ09'), GETPOSTINT('target'), KreaEatsReport::cents(GETPOST('amount', 'alphanohtml')), GETPOST('reason', 'alphanohtml'), GETPOST('snapshot', 'alphanohtml'), GETPOSTINT('orderrow'), GETPOST('request_key', 'alphanohtml'));
        } elseif ($action === 'unlink') {
            $service->unlink($id, GETPOSTINT('link'), GETPOST('reason', 'alphanohtml'));
        } elseif ($action === 'review') {
            $service->review($id, GETPOST('reason', 'alphanohtml'));
        } else {
            throw new RuntimeException('KreaEatsInvalidAllocation');
        }
        if (!in_array($action, array('autosales', 'autobank'), true)) { setEventMessages($langs->trans('KreaEatsSaved'), null, 'mesgs'); }
        header('Location: '.dol_buildpath('/kreaeats/kreaeatsindex.php', 1).'?mainmenu=billing&leftmenu=kreaeats&view='.($id ? 'weeks' : 'overview').'&id='.$id.(!$id && in_array($action, array('autosales', 'autobank'), true) ? '&start='.rawurlencode(GETPOST('start', 'alphanohtml')).'&end='.rawurlencode(GETPOST('end', 'alphanohtml')) : ''));
        exit;
    }
} catch (Throwable $e) {
    kreaeatsError($e);
}
require_once __DIR__.'/class/kreaeatsworkspace.class.php';
$weekly = kreaeatsIsWeekly();
kreaeatsHeader($langs->transnoentities($weekly ? 'KreaEatsWeeklyDashboard' : 'KreaEatsGeneralDashboard'));
try {
    $workspace = new KreaEatsWorkspace($service, $user);
    if ($weekly && !$id) {
        $navigation = KreaEatsNavigation::periods($service);
        $id = (int) ($navigation['current']['rowid'] ?? 0);
    }
    if ($id) { $workspace->detail($id); }
    elseif ($weekly) {
        print '<section class="ke-empty"><h2>'.kreaeatsText('KreaEatsNoWeeks').'</h2><p>'.kreaeatsText('KreaEatsNoWeeksHelp').'</p></section>';
    } else { $workspace->dashboard(); }
} catch (Throwable $e) {
    kreaeatsError($e);
    print '<section class="ke-notice">'.kreaeatsText('KreaEatsUnavailable').'</section>';
}
kreaeatsFooter();
