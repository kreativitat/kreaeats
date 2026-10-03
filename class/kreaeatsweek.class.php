<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Calendar-week projection; source settlement identities and allocations remain unchanged. */
class KreaEatsWeek
{
    private $service;

    public function __construct($service)
    {
        $this->service = $service;
    }

    public function week($start, $end, $metric = 'amount')
    {
        $totals = array('gross'=>0, 'fees'=>0, 'adjustments'=>0, 'net'=>0, 'payouts'=>0);
        $components = array('marketplace'=>0, 'advertising'=>0, 'details_complete'=>true);
        $costs = array('known_cost'=>0, 'matched'=>0, 'total'=>0, 'partial'=>false, 'state'=>'available');
        $payouts = array();
        $excludedDates = 0;
        for ($offset = 0; ; $offset += 50) {
            $page = $this->service->settlements(0, $offset, $start, $end);
            foreach (array_slice($page, 0, 50) as $item) {
                $settlement = $this->service->settlement($item['rowid']);
                $sources = json_decode($settlement['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
                $selected = array();
                foreach ($sources as $source) {
                    $date = $source['order_date'] ?? '';
                    if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) { $excludedDates++; continue; }
                    // Allocate movements, not whole transfers, across calendar weeks.
                    if ($date >= $start && $date <= $end) { $selected[] = $source; }
                }
                if (!$selected) { continue; }
                $summary = $this->service->summary($settlement);
                $part = $this->service->saleProfitability($settlement, $selected, $summary);
                if (!array_key_exists('partial', $part) || !array_key_exists('matched', $part)) { throw new RuntimeException('KreaEats 1.14.0 or later is required'); }
                foreach (array('known_cost','matched','total') as $key) { $costs[$key] += $part[$key]; }
                $costs['partial'] = $costs['partial'] || $part['partial'];
                if ($part['state'] !== 'available') { $costs['state'] = $part['state']; }
                foreach ($selected as $source) {
                    foreach (array('gross','fees','adjustments','net') as $key) { $totals[$key] += (int) $source[$key]; }
                }
                $partComponents = KreaEatsProfitability::components($selected);
                foreach (array('marketplace','advertising') as $key) { $components[$key] += $partComponents[$key]; }
                $components['details_complete'] = $components['details_complete'] && $partComponents['details_complete'];
                $totals['payouts']++;
                $payouts[] = array('id'=>(int) $item['rowid'], 'start'=>$item['date_start'], 'end'=>$item['date_end'], 'state'=>$summary['state'], 'week_net'=>array_sum(array_column($selected, 'net')));
            }
            if (count($page) <= 50) { break; }
        }
        $economics = KreaEatsProfitability::calculate($totals, $components);
        $economics['adjustments'] = $totals['adjustments'];
        $costs['profit'] = $totals['payouts'] && $costs['state'] === 'available' ? $totals['net'] - $costs['known_cost'] : null;
        if ($costs['state'] === 'forbidden') { $costs['known_cost'] = null; }
        return array('period'=>array('start'=>$start, 'end'=>$end), 'economics'=>$economics,
            'costs'=>$costs, 'payouts'=>$payouts, 'excluded_dates'=>$excludedDates,
            'analytics'=>$this->service->salesAnalytics($start, $end, $metric));
    }
}
