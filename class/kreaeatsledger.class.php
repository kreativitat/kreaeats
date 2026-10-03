<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Read-only presentation of source movements and payout-level evidence. */
class KreaEatsLedger
{
    public static function rows(array $settlement, array $sources, array $links, array $linkStatus, array $plan, array $unmatched = array())
    {
        $bySource = array();
        $grouped = array('sale'=>array(), 'fee'=>array(), 'bank'=>array());
        foreach ($links as $link) {
            $link['_status'] = $linkStatus[(int) $link['rowid']] ?? array('visible'=>false, 'stale'=>true);
            if ($link['kind'] === 'sale' && (int) $link['source_row'] > 0) {
                $bySource[(int) $link['source_row']][] = $link;
            } else { $grouped[$link['kind']][] = $link; }
        }
        $entries = array();
        foreach ($sources as $source) {
            $id = (int) $source['source_row'];
            $sourceLinks = $bySource[$id] ?? array();
            $amount = (int) $source['gross'];
            $entry = array('id'=>'source-'.$id, 'kind'=>'sale', 'source'=>$source, 'links'=>$sourceLinks,
                'ref'=>$source['order_ref'] ?: ($source['raw']['Other payments description'] ?? '—'),
                'date'=>$source['order_date'] ?? '', 'gross'=>$amount, 'fees'=>(int) $source['fees'], 'net'=>(int) $source['net']);
            $used = array_sum(array_column($sourceLinks, 'amount'));
            $state = $plan[$id]['state'] ?? 'notfound';
            if (array_filter($sourceLinks, static function ($link) { return $link['_status']['stale']; })) {
                $entry += array('priority'=>0, 'label'=>'KreaEatsStateStale', 'style'=>'stale');
            } elseif ($amount < 0) {
                $entry += array('priority'=>0, 'label'=>'KreaEatsRefundReview', 'style'=>'investigate');
            } elseif (!empty($source['difference'])) {
                $entry += array('priority'=>0, 'label'=>'KreaEatsArithmeticDifference', 'style'=>'investigate');
            } elseif ($amount > 0 && $used === $amount) {
                $entry += array('priority'=>4, 'label'=>'KreaEatsAutoMatched', 'style'=>'matched');
            } elseif ($amount > 0) {
                $label = $used ? 'KreaEatsPartiallyLinked' : ($grouped['sale'] ? 'KreaEatsGroupedCoverage' : 'KreaEatsAuto'.ucfirst($state));
                if ($state === 'ready' && ($plan[$id]['method'] ?? '') === 'approximate') { $label = 'KreaEatsApproxReady'; }
                $entry += array('priority'=>$state === 'ready' ? 2 : 1, 'label'=>$label, 'style'=>'review');
            } else {
                $entry += array('priority'=>3, 'label'=>'KreaEatsAdjustmentOnly', 'style'=>'pending');
            }
            $entries[] = $entry;
        }
        foreach ($grouped as $kind=>$group) {
            $expected = $kind === 'sale' ? (int) $settlement['gross'] : ($kind === 'fee' ? -(int) $settlement['fees'] : (int) $settlement['net']);
            if (($kind === 'sale' && !$group) || (!$expected && !$group)) { continue; }
            $used = array_sum(array_column($kind === 'sale' ? array_filter($links, static function ($link) { return $link['kind'] === 'sale'; }) : $group, 'amount'));
            $stale = (bool) array_filter($group, static function ($link) { return $link['_status']['stale']; });
            if ($kind === 'sale') {
                $stale = (bool) array_filter($links, static function ($link) use ($linkStatus) { return $link['kind'] === 'sale' && ($linkStatus[(int) $link['rowid']]['stale'] ?? true); });
            }
            $done = !$stale && $used === $expected;
            $pending = $kind === 'bank' && $settlement['payout_ref'] === '';
            $entries[] = array('id'=>'group-'.$kind, 'kind'=>$kind, 'source'=>null, 'links'=>$group,
                'ref'=>$kind === 'bank' ? $settlement['payout_ref'] : '', 'date'=>'',
                'gross'=>null, 'fees'=>null, 'net'=>null, 'expected'=>$expected, 'used'=>$used,
                'priority'=>$stale ? 0 : ($done ? 4 : ($pending ? 3 : 1)),
                'label'=>$stale ? 'KreaEatsStateStale' : ($done ? 'KreaEatsComplete' : ($pending ? 'KreaEatsStatePending' : 'KreaEatsRemaining')),
                'style'=>$stale ? 'stale' : ($done ? 'matched' : ($pending ? 'pending' : 'review')));
        }
        foreach ($unmatched as $sale) {
            $entries[] = array('id'=>'native-'.$sale['rowid'], 'kind'=>'sale', 'source'=>null, 'native'=>$sale, 'links'=>array(),
                'ref'=>$sale['ref'], 'date'=>$sale['document_date'], 'gross'=>null, 'fees'=>null, 'net'=>null,
                'priority'=>1, 'label'=>'KreaEatsNativeUnmatched', 'style'=>'review');
        }
        return $entries;
    }

    public static function sort(array $rows, $sort, $direction)
    {
        $sort = in_array($sort, array('priority','ref','date','gross','fees','net'), true) ? $sort : 'priority';
        $sign = $direction === 'desc' ? -1 : 1;
        usort($rows, static function ($a, $b) use ($sort, $sign) {
            // Payout-level checks have no movement amount/date: keep absent values last.
            $av = $a[$sort]; $bv = $b[$sort];
            if ($av === null || $av === '') { if ($bv !== null && $bv !== '') { return 1; } }
            elseif ($bv === null || $bv === '') { return -1; }
            $result = in_array($sort, array('ref','date'), true) ? strnatcasecmp((string) $av, (string) $bv) : ($av <=> $bv);
            return $sign * $result ?: strcmp($a['date'], $b['date']) ?: strnatcmp($a['id'], $b['id']);
        });
        return $rows;
    }
}
