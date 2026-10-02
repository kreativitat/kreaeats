<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require_once __DIR__.'/kreaeatsreport.class.php';

/** Conservative, deterministic sales matching; never identifies a sale by amount alone. */
class KreaEatsAutoMatch
{
    public static function code($value)
    {
        $value = strtoupper(ltrim(trim((string) $value), '#'));
        return preg_match('/^[A-Z0-9][A-Z0-9-]{1,189}$/D', $value) ? $value : '';
    }

    public static function sourceKey(array $row)
    {
        $code = self::code($row['order_ref'] ?? '');
        $date = $row['order_date'] ?? '';
        try { KreaEatsReport::date($date); } catch (RuntimeException $e) { return ''; }
        return $code !== '' ? $date.'|'.$code : '';
    }

    public static function plan(array $rows, array $candidates, array $links, array $sourceCounts, $enabled)
    {
        $index = array();
        foreach ($candidates as $candidate) {
            foreach (array_unique(array_map(array(self::class, 'code'), $candidate['uber_codes'] ?? array())) as $code) {
                if ($code !== '') { $index[substr($candidate['document_date'], 0, 10).'|'.$code][] = $candidate; }
            }
        }
        $used = array(); $removed = array(); $grouped = false;
        foreach ($links as $link) {
            if ($link['kind'] !== 'sale') { continue; }
            $rowId = (int) $link['source_row'];
            if ((int) $link['active']) {
                $used[$rowId] = ($used[$rowId] ?? 0) + (int) $link['amount'];
                if (!$rowId) { $grouped = true; }
            } else { $removed[$rowId] = true; }
        }
        $plan = array();
        foreach ($rows as $row) {
            $rowId = (int) $row['source_row']; $gross = (int) $row['gross'];
            $item = array('source_row'=>$rowId, 'amount'=>$gross, 'state'=>'adjustment');
            $key = self::sourceKey($row);
            if ($gross < 0) { $item['state'] = 'refund'; }
            elseif ($gross > 0) {
                if (($used[$rowId] ?? 0) === $gross) { $item['state'] = 'matched'; }
                elseif ($grouped || isset($used[$rowId]) || isset($removed[$rowId]) || isset($removed[0])) { $item['state'] = 'manual'; }
                elseif (!$enabled) { $item['state'] = 'disabled'; }
                elseif ($key === '') { $item['state'] = 'missing'; }
                elseif (!empty($row['difference'])) { $item['state'] = 'difference'; }
                elseif (($sourceCounts[$key] ?? 0) !== 1 || count($index[$key] ?? array()) > 1) { $item['state'] = 'duplicate'; }
                elseif (empty($index[$key])) { $item['state'] = 'notfound'; }
                else {
                    $target = $index[$key][0];
                    if (count(array_unique(array_map(array(self::class, 'code'), $target['uber_codes']))) !== 1) { $item['state'] = 'manual'; }
                    elseif (KreaEatsReport::nativeCents($target['amount']) !== $gross) { $item['state'] = 'amount'; }
                    elseif ((int) $target['available'] !== $gross) { $item['state'] = 'used'; }
                    else { $item['state'] = 'ready'; $item['target'] = $target; }
                }
            }
            $plan[$rowId] = $item;
        }
        return $plan;
    }
}
