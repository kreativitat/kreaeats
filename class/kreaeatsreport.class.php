<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Strict, explicitly mapped payment-detail evidence. No country schema is assumed. */
class KreaEatsReport
{
    /** Movement dates describe a payout; export dates only bound incomplete evidence. */
    public static function movementPeriod(array $rows, $exportStart, $exportEnd)
    {
        $dates = array();
        foreach ($rows as $row) {
            $date = $row['order_date'] ?? '';
            if (is_string($date) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                $dates[] = $date;
            }
        }
        $complete = count($dates) > 0 && count($dates) === count($rows);
        if (!$complete) {
            // Do not hide undated legacy movements behind an artificially narrow period.
            $dates[] = self::date($exportStart);
            $dates[] = self::date($exportEnd);
        }
        return array('date_start'=>min($dates), 'date_end'=>max($dates), 'period_source'=>$complete ? 'movements' : 'report');
    }

    /** Select only explicitly configured textual evidence from the active source store. */
    public static function selectedCodes($json, $propertyId, $storeId)
    {
        if ($propertyId <= 0 || $storeId <= 0) {
            return array();
        }
        $data = json_decode((string) $json, true);
        if (!is_array($data) || (int) ($data['store'] ?? 0) !== $storeId) {
            return array();
        }
        $values = $data['properties'][(string) $propertyId] ?? array();
        if (!is_array($values)) {
            return array();
        }
        return array_values(array_filter($values, static function ($value) {
            return is_string($value) && $value !== '' && strlen($value) <= 190 && !preg_match('/[\\x00-\\x1f\\x7f]/', $value);
        }));

    }

    public static function cents($value, $decimal = '.')
    {
        $value = trim((string) $value);
        if (!in_array($decimal, array('.', ','), true)) {
            throw new RuntimeException('KreaEatsInvalidAmount');
        }
        $pattern = '/^([+-]?)([0-9]{1,10})(?:'.preg_quote($decimal, '/').'([0-9]{1,2}))?$/D';
        if (!preg_match($pattern, $value, $m)) {
            throw new RuntimeException('KreaEatsInvalidAmount');
        }
        return ($m[1] === '-' ? -1 : 1) * ((int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0'));
    }

    /** Dolibarr decimal columns may contain trailing zeroes beyond the currency precision. */
    public static function nativeCents($value)
    {
        $value = (string) $value;
        if (strpos($value, '.') !== false) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        return self::cents($value);
    }

    public static function money($cents)
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function date($value)
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new RuntimeException('KreaEatsInvalidDate');
        }
        return $value;
    }

    public static function normalize(array $columns, array $rows, array $mapping)
    {
        if (isset($mapping['profile'])) {
            require_once __DIR__.'/kreaeatspayment.class.php';
            return KreaEatsPayment::normalize($columns, $rows, $mapping);
        }
        if (count($rows) > 10000) { throw new RuntimeException('KreaEatsReportRowLimit'); }
        if (!$rows || count(array_unique($columns)) !== count($columns)) {
            throw new RuntimeException('KreaEatsInvalidReport');
        }
        foreach (array('order', 'payout', 'gross', 'fees', 'adjustments', 'net') as $key) {
            if (empty($mapping[$key]) || !in_array($mapping[$key], $columns, true)) {
                throw new RuntimeException('KreaEatsInvalidMapping');
            }
        }
        if (count(array_unique(array_intersect_key($mapping, array_flip(array('order', 'payout', 'gross', 'fees', 'adjustments', 'net'))))) !== 6) {
            throw new RuntimeException('KreaEatsInvalidMapping');
        }
        $groups = array();
        $seen = array();
        foreach ($rows as $index => $row) {
            if (array_keys($row) !== $columns || count(array_filter($row, 'is_string')) !== count($row)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
            $payout = trim($row[$mapping['payout']]);
            $order = trim($row[$mapping['order']]);
            if (strlen($payout) > 190 || strlen($order) > 190 || preg_match('/[\x00-\x1f]/', $payout.$order)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
            $fingerprint = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
            if (isset($seen[$fingerprint])) {
                throw new RuntimeException('KreaEatsDuplicateRow');
            }
            $seen[$fingerprint] = true;
            // A missing payout reference is pending evidence, never proof of a late payment.
            $key = hash('sha256', $payout);
            if (!isset($groups[$key])) {
                $groups[$key] = array('payout_ref' => $payout, 'gross' => 0, 'fees' => 0, 'adjustments' => 0, 'net' => 0, 'rows' => array());
            }
            $entry = array('order_ref' => $order, 'source_row' => $index + 1, 'raw' => $row);
            foreach (array('gross', 'fees', 'adjustments', 'net') as $field) {
                $amount = self::cents($row[$mapping[$field]], $mapping['decimal'] ?? '.');
                if ($field === 'fees' && ($mapping['fee_sign'] ?? '') === 'deduction') {
                    $amount = -$amount;
                }
                $entry[$field] = $amount;
                $groups[$key][$field] += $amount;
                if (abs($groups[$key][$field]) > 999999999999) {
                    throw new RuntimeException('KreaEatsInvalidAmount');
                }
            }
            $groups[$key]['rows'][] = $entry;
        }
        return array_values($groups);
    }

    /** A link reconciles evidence only; it does not settle an ERP invoice. */
    public static function status(array $s, array $allocated, $stale = false)
    {
        if ($stale) {
            return 'stale';
        }
        if ($s['payout_ref'] === '') {
            return 'pending';
        }
        $difference = $s['gross'] + $s['fees'] + $s['adjustments'] - $s['net'];
        $rowDifference = false;
        foreach (json_decode($s['evidence_json'] ?? '[]', true) ?: array() as $row) {
            if (!empty($row['difference']) || ($row['gross'] ?? 0) < 0) { $rowDifference = true; }
        }
        if ($rowDifference) { return 'investigate'; }
        $covered = ($allocated['sale'] === (int) $s['gross'] && $allocated['fee'] === -(int) $s['fees'] && $allocated['bank'] === (int) $s['net']);
        if (!$covered) {
            return $difference !== 0 ? 'investigate' : 'review';
        }
        $explainedBySource = false;
        if (!empty($s['evidence_json'])) {
            $evidence = json_decode($s['evidence_json'], true);
            $explainedBySource = !empty($evidence);
            foreach ($evidence ?: array() as $row) {
                if (($row['profile'] ?? '') !== 'uber-payment-eur-v1' || !isset($row['difference']) || $row['difference'] !== 0 || !empty($row['components']['Other payments (incl VAT)'])) { $explainedBySource = false; }
            }
        }
        if ($difference !== 0 || ((int) $s['adjustments'] !== 0 && !$explainedBySource)) {
            return !empty($s['review_note']) ? 'explained' : 'investigate';
        }
        return 'matched';
    }
}
