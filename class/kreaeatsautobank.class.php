<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require_once __DIR__.'/kreaeatsreport.class.php';

/** Full payout identity and exact receipt evidence; no native financial writes. */
class KreaEatsAutoBank
{
    public static function window(array $settlement)
    {
        $dates = array();
        foreach (json_decode($settlement['evidence_json'], true, 32, JSON_THROW_ON_ERROR) as $row) {
            $date = $row['payout_date'] ?? '';
            if ($date === '') { return array(); }
            try { KreaEatsReport::date($date); } catch (RuntimeException $e) { return array(); }
            $dates[$date] = true;
        }
        if (count($dates) !== 1) { return array(); }
        $start = key($dates);
        return array('start'=>$start, 'end'=>(new DateTimeImmutable($start))->modify('+7 days')->format('Y-m-d'));
    }

    public static function reference($value)
    {
        return strtoupper(trim((string) $value));
    }

    public static function plan(array $settlement, array $candidates, array $links, $sourceCount)
    {
        $plan = array('state'=>'notfound', 'amount'=>(int) $settlement['net']);
        $used = 0; $history = false;
        foreach ($links as $link) {
            if ($link['kind'] !== 'bank') { continue; }
            $history = true;
            if ((int) $link['active']) { $used += (int) $link['amount']; }
        }
        $reference = self::reference($settlement['payout_ref']);
        if ($reference === '') { $plan['state'] = 'pending'; }
        elseif ($plan['amount'] <= 0) { $plan['state'] = 'manual'; }
        elseif ($used === $plan['amount']) { $plan['state'] = 'matched'; }
        elseif ($history) { $plan['state'] = 'manual'; }
        elseif (!($window = self::window($settlement))) { $plan['state'] = 'date'; }
        elseif ((int) $sourceCount !== 1) { $plan['state'] = 'duplicate'; }
        else {
            $matches = array();
            // Token boundaries prevent a full reference matching a longer unrelated ID.
            $pattern = '/(?<![A-Z0-9])'.preg_quote($reference, '/').'(?![A-Z0-9])/i';
            foreach ($candidates as $candidate) {
                if (preg_match($pattern, (string) $candidate['ref']) || preg_match($pattern, (string) $candidate['external_ref'])) { $matches[] = $candidate; }
            }
            if (count($matches) > 1) { $plan['state'] = 'duplicate'; }
            elseif ($matches) {
                $target = $matches[0];
                $date = substr($target['document_date'], 0, 10);
                if ($date < $window['start'] || $date > $window['end']) { $plan['state'] = 'date'; }
                elseif (KreaEatsReport::nativeCents($target['amount']) !== $plan['amount']) { $plan['state'] = 'amount'; }
                elseif ((int) $target['available'] !== $plan['amount']) { $plan['state'] = 'used'; }
                else { $plan['state'] = 'ready'; $plan['target'] = $target; }
            }
        }
        return $plan;
    }
}
