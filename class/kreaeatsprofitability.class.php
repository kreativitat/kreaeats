<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Report-backed cash economics. A payout is never labelled as business profit. */
class KreaEatsProfitability
{
    public static function components(array $rows)
    {
        $result = array('marketplace'=>0, 'advertising'=>0, 'details_complete'=>true);
        foreach ($rows as $row) {
            $components = $row['components'] ?? array();
            if (!array_key_exists('Marketplace Fee after discount (incl VAT)', $components)) {
                $result['details_complete'] = false;
                continue;
            }
            $result['marketplace'] -= (int) $components['Marketplace Fee after discount (incl VAT)'];
            $raw = array();
            foreach ($row['raw'] ?? array() as $key=>$value) { $raw[trim($key)] = $value; }
            if (in_array(trim($raw['Other payments description'] ?? ''), array('Ad Spend', 'Ad Credits'), true)) {
                if (!array_key_exists('Other payments (incl VAT)', $components)) { $result['details_complete'] = false; }
                else { $result['advertising'] -= (int) $components['Other payments (incl VAT)']; }
            }
        }
        return $result;
    }

    public static function calculate(array $totals, array $components)
    {
        $sales = (int) $totals['gross'];
        $fees = -(int) $totals['fees'];
        $net = (int) $totals['net'];
        $hasData = (int) $totals['payouts'] > 0;
        $complete = $hasData && $components['details_complete'];
        return array(
            'has_data'=>$hasData,
            'sales'=>$sales,
            'fees'=>$fees,
            'net'=>$net,
            'marketplace'=>$complete ? $components['marketplace'] : null,
            'advertising'=>$complete ? $components['advertising'] : null,
            'other_adjustments'=>$complete ? (int) $totals['adjustments'] + $components['advertising'] : null,
            'commission_rate'=>$complete ? self::ratio($components['marketplace'], $sales) : null,
            'fee_rate'=>$hasData ? self::ratio($fees, $sales) : null,
            'retained_rate'=>$hasData ? self::ratio($net, $sales) : null,
            'difference'=>$sales - $fees + (int) $totals['adjustments'] - $net,
            'profit'=>null
        );
    }

    /** Weighted effective rate in hundredths of a percentage point. */
    private static function ratio($numerator, $denominator)
    {
        return $denominator > 0 ? (int) round($numerator * 10000 / $denominator) : null;
    }
}
