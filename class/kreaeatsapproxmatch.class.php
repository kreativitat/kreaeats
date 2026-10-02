<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require_once __DIR__.'/kreaeatsautomatch.class.php';

/** Explainable fallback ranking; scores are evidence weights, not probabilities. */
class KreaEatsApproxMatch
{
    public static function timestamp($date, $time)
    {
        try { KreaEatsReport::date($date); } catch (RuntimeException $e) { return null; }
        $time = trim((string) $time);
        // Compare local business clocks explicitly; missing time is never midnight.
        foreach (array('H:i:s', 'H:i', 'g:i:s A', 'g:i A') as $format) {
            $value = DateTimeImmutable::createFromFormat('!Y-m-d '.$format, $date.' '.strtoupper($time), new DateTimeZone('UTC'));
            $errors = DateTimeImmutable::getLastErrors();
            if ($value && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))) { return $value->getTimestamp(); }
        }
        return null;
    }

    public static function orderTime(array $row)
    {
        $raw = array();
        foreach (($row['raw'] ?? array()) as $key=>$value) { $raw[trim($key)] = $value; }
        return self::timestamp($row['order_date'] ?? '', $raw['Order Accept Time'] ?? '');
    }

    private static function rank(array $row, array $candidates, $codesEnabled)
    {
        try { KreaEatsReport::date($row['order_date'] ?? ''); } catch (RuntimeException $e) { return array(); }
        $ranked = array(); $orderTime = self::orderTime($row); $gross = (int) $row['gross'];
        if ($gross <= 0 || !empty($row['difference'])) { return array(); }
        foreach ($candidates as $candidate) {
            // Explicit identity always wins; do not bypass another Uber order code.
            if ($codesEnabled && !empty($candidate['uber_codes'])) { continue; }
            $amount = KreaEatsReport::nativeCents($candidate['amount']);
            if ((int) $candidate['available'] !== $amount) { continue; }
            $difference = abs($amount - $gross);
            if ($difference > max(50, (int) round($gross * 0.02))) { continue; }
            $saleTime = $candidate['sale_time'] ?? '';
            $timestamp = strlen($saleTime) === 19 ? self::timestamp(substr($saleTime, 0, 10), substr($saleTime, 11)) : null;
            $delta = $orderTime !== null && $timestamp !== null ? abs($timestamp - $orderTime) : null;
            $sameDate = substr($candidate['document_date'], 0, 10) === $row['order_date'];
            if ($delta !== null ? $delta > 5400 : !$sameDate) { continue; }
            // An inconsistent POS timestamp is not usable identity evidence.
            if ($timestamp !== null && substr($saleTime, 0, 10) !== substr($candidate['document_date'], 0, 10)) { continue; }
            $score = ($difference === 0 ? 50 : 20) + ($sameDate ? 10 : 0);
            if ($delta !== null) { $score += max(10, 40 - (int) floor($delta / 180)); }
            $ranked[] = array('target'=>$candidate, 'score'=>$score, 'seconds'=>$delta, 'difference'=>$amount - $gross);
        }
        usort($ranked, static function ($a, $b) { return ($b['score'] <=> $a['score']) ?: ((int) $a['target']['rowid'] <=> (int) $b['target']['rowid']); });
        return $ranked;
    }

    /** Existing strict-code decisions and manual history remain authoritative. */
    public static function plan(array $rows, array $candidates, array $strict, array $allRows, $codesEnabled)
    {
        $competition = array();
        foreach ($allRows as $other) {
            foreach (self::rank($other, $candidates, $codesEnabled) as $match) {
                $competition[$match['target']['rowid']][$other['_uid']] = $match['score'];
            }
        }
        foreach ($rows as $row) {
            $id = (int) $row['source_row'];
            if (!in_array($strict[$id]['state'], array('disabled', 'missing', 'notfound'), true)) { continue; }
            $matches = self::rank($row, $candidates, $codesEnabled);
            $strict[$id]['suggestions'] = array_slice($matches, 0, 3);
            $strict[$id]['state'] = 'noapprox';
            if (!$matches) { continue; }
            $best = $matches[0];
            $strict[$id]['state'] = 'suggested';
            $strict[$id]['method'] = 'approximate';
            $strict[$id]['score'] = $best['score'];
            $strict[$id]['seconds'] = $best['seconds'];
            $rivals = $competition[$best['target']['rowid']] ?? array();
            unset($rivals[$row['_uid']]);
            $lead = $best['score'] - ($matches[1]['score'] ?? 0);
            $reverseLead = $best['score'] - ($rivals ? max($rivals) : 0);
            if ($lead < 10 || $reverseLead < 10) { $strict[$id]['state'] = 'ambiguous'; }
            elseif ($best['difference'] === 0 && $best['seconds'] !== null && $best['seconds'] <= 900) {
                $strict[$id]['state'] = 'ready';
                $strict[$id]['target'] = $best['target'];
            }
        }
        return $strict;
    }
}
