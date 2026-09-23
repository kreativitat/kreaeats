<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require __DIR__.'/lib/bootstrap.php';
if (!$user->hasRight('kreaeats', 'import')) {
    accessforbidden();
}
$storeId = GETPOSTINT('store');
$reportId = GETPOST('report', 'alphanohtml');
$sectionId = GETPOST('section', 'alphanohtml');
$source = null;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (GETPOST('action', 'aZ09') !== 'import' || GETPOSTINT('verified') !== 1) {
            throw new RuntimeException('KreaEatsInvalidMapping');
        }
        $store = $service->store($storeId);
        $client = new KreaEatsConnector($conf->entity);
        $source = $client->section($reportId, $sectionId, $store['store_uuid']);
        if (!hash_equals($source['hash'], GETPOST('source_hash', 'alphanohtml'))) {
            throw new RuntimeException('KreaEatsReportChanged');
        }
        $mapping = array();
        foreach (array('order', 'payout', 'gross', 'fees', 'adjustments', 'net', 'decimal', 'fee_sign') as $key) {
            $mapping[$key] = GETPOST('map_'.$key, 'alphanohtml');
        }
        if (!in_array($mapping['fee_sign'], array('signed', 'deduction'), true)) {
            throw new RuntimeException('KreaEatsInvalidMapping');
        }
        $service->import($storeId, $source, $mapping);
        setEventMessages($langs->trans('KreaEatsImported'), null, 'mesgs');
        header('Location: '.dol_buildpath('/kreaeats/kreaeatsindex.php', 1).'?mainmenu=billing&leftmenu=&store='.$storeId);
        exit;
    }
} catch (Throwable $e) {
    kreaeatsError($e);
}
kreaeatsHeader($langs->transnoentities('KreaEatsImport'));
print '<p class="ke-notice">'.kreaeatsText('KreaEatsImportHelp').'</p>';
try {
    $stores = $service->stores();
    if (!$stores) {
        print '<section class="ke-empty"><h2>'.kreaeatsText('KreaEatsNoRestaurants').'</h2><p>'.kreaeatsText('KreaEatsNoRestaurantsHelp').'</p></section>';
    }
    if ($stores) {
        print '<form method="get" class="ke-toolbar"><input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value=""><label>'.kreaeatsText('KreaEatsRestaurant').' <select name="store" required><option value="">'.kreaeatsText('Select').'</option>';
        foreach ($stores as $store) {
            print '<option value="'.(int) $store['rowid'].'"'.((int) $store['rowid'] === $storeId ? ' selected' : '').'>'.kreaeatsEscape($store['label']).'</option>';
        }
        print '</select></label><button>'.kreaeatsText('KreaEatsLoadReports').'</button></form>';
    }
    if ($storeId) {
        $store = $service->store($storeId);
        $client = new KreaEatsConnector($conf->entity);
        if (!$reportId) {
            $reports = array_values(array_filter($client->reports($store['store_uuid']), static function ($report) {
                return ($report['report_type'] ?? '') === 'PAYMENT_DETAILS_REPORT';
            }));
            if (!$reports) {
                $status = $client->get('/status');
                $message = empty($status['reporting_enabled']) ? 'KreaEatsReportingDisabled' : 'KreaEatsNoReports';
                print '<section class="ke-empty"><h2>'.kreaeatsText($message).'</h2><p>'.kreaeatsText($message.'Help').'</p></section>';
            } else {
                print '<section class="ke-panel"><table><tr><th>'.kreaeatsText('Date').'</th><th>'.kreaeatsText('Type').'</th><th>'.kreaeatsText('Status').'</th><th>'.kreaeatsText('Actions').'</th></tr>';
                foreach ($reports as $report) {
                    if ($report['store_id'] !== $store['store_uuid'] || $report['report_type'] !== 'PAYMENT_DETAILS_REPORT') {
                        continue;
                    }
                    print '<tr><td>'.kreaeatsEscape($report['start_date'].' — '.$report['end_date']).'</td><td>'.kreaeatsEscape($report['report_type']).'</td><td>'.kreaeatsEscape($report['state']).'</td><td>';
                    if ($report['state'] === 'complete') {
                        print '<a href="?mainmenu=billing&leftmenu=&store='.$storeId.'&report='.rawurlencode($report['id']).'">'.kreaeatsText('KreaEatsPreview').'</a>';
                    }
                    print '</td></tr>';
                }
                print '</table></section>';
            }
        } elseif (!$sectionId) {
            $meta = $client->get('/reports/'.rawurlencode($reportId));
            if ((int) $meta['entity'] !== (int) $conf->entity || $meta['store_id'] !== $store['store_uuid']) {
                throw new RuntimeException('KreaEatsForbidden');
            }
            print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsSelectSection').'</h2>';
            foreach ($meta['sections'] as $section) {
                if ($section['state'] === 'complete') {
                    print '<p><a href="?mainmenu=billing&leftmenu=&store='.$storeId.'&report='.rawurlencode($reportId).'&section='.rawurlencode($section['section_id']).'">'.kreaeatsEscape($section['section_id']).'</a></p>';
                }
            }
            print '</section>';
        } else {
            $source = $client->section($reportId, $sectionId, $store['store_uuid']);
            print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsMapping').'</h2><p>'.kreaeatsText('KreaEatsMappingHelp').'</p><form method="post">';
            kreaeatsPostFields('import');
            print '<input type="hidden" name="store" value="'.$storeId.'"><input type="hidden" name="report" value="'.kreaeatsEscape($reportId).'"><input type="hidden" name="section" value="'.kreaeatsEscape($sectionId).'"><input type="hidden" name="source_hash" value="'.kreaeatsEscape($source['hash']).'"><div class="ke-form">';
            foreach (array('order'=>'KreaEatsOrderReference','payout'=>'KreaEatsPayoutReference','gross'=>'KreaEatsSales','fees'=>'KreaEatsFees','adjustments'=>'KreaEatsAdjustments','net'=>'KreaEatsPayout') as $key => $label) {
                print '<label>'.kreaeatsText($label).'<select name="map_'.$key.'" required><option value="">'.kreaeatsText('Select').'</option>';
                foreach ($source['columns'] as $column) {
                    print '<option value="'.kreaeatsEscape($column).'">'.kreaeatsEscape($column).'</option>';
                }
                print '</select></label>';
            }
            print '<label>'.kreaeatsText('KreaEatsDecimal').'<select name="map_decimal"><option value=".">1234.56</option><option value=",">1234,56</option></select></label><label>'.kreaeatsText('KreaEatsFeeSign').'<select name="map_fee_sign"><option value="signed">'.kreaeatsText('KreaEatsSignedFee').'</option><option value="deduction">'.kreaeatsText('KreaEatsPositiveFee').'</option></select></label></div><p><label><input type="checkbox" name="verified" value="1" required> '.kreaeatsText('KreaEatsMappingVerified').'</label></p><button>'.kreaeatsText('KreaEatsImportEvidence').'</button></form></section><section class="ke-panel"><h2>'.kreaeatsText('KreaEatsPreview').'</h2><p>'.(int) count($source['rows']).' '.kreaeatsText('KreaEatsRows').'</p><div class="ke-scroll"><table><tr>';
            foreach ($source['columns'] as $column) {
                print '<th>'.kreaeatsEscape($column).'</th>';
            }
            print '</tr>';
            foreach (array_slice($source['rows'], 0, 5) as $row) {
                print '<tr>';
                foreach ($row as $value) {
                    print '<td>'.kreaeatsEscape($value).'</td>';
                }
                print '</tr>';
            }
            print '</table></div><details><summary>'.kreaeatsText('KreaEatsProvenance').'</summary><p>'.kreaeatsEscape($reportId.' / '.$sectionId).'</p><code>'.kreaeatsEscape($source['hash']).'</code></details></section>';
        }
    }
} catch (Throwable $e) {
    kreaeatsError($e);
    print '<section class="ke-empty"><h2>'.kreaeatsText('KreaEatsConnectionRequired').'</h2><p>'.kreaeatsText('KreaEatsConnectionHelp').'</p></section>';
}
kreaeatsFooter();
