<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** User-defined sales profit: Uber payout less recorded billed-product costs. */
class KreaEatsSaleProfit
{
    public static function costs(array $lines)
    {
        $known = 0.0;
        $missing = array();
        $estimated = false;
        $costed = 0;
        foreach ($lines as $line) {
            $qty = (float) $line['qty'];
            if ($qty == 0) { continue; }
            // POS menu components are already represented by the billed menu product.
            if (array_key_exists('total_ttc', $line) && (float) $line['total_ttc'] == 0) { continue; }
            $unit = (float) $line['buy_price_ht'];
            $source = 'invoice';
            if ($unit <= 0) { $unit = (float) ($line['cost_price'] ?? 0); $source = 'catalogue'; }
            if ($unit <= 0) { $unit = (float) ($line['pmp'] ?? 0); $source = 'pmp'; }
            // Zero is not evidence of a free product. Complex/negative lines need review.
            if ($unit <= 0 || $qty < 0 || (int) ($line['special_code'] ?? 0) !== 0 || (int) ($line['fk_parent_line'] ?? 0) > 0) {
                $missing[] = array('id'=>(int) ($line['product_id'] ?? 0), 'ref'=>$line['product_ref'] ?? '', 'label'=>$line['product_label'] ?? '', 'qty'=>$qty);
                continue;
            }
            $known += $qty * $unit;
            $costed++;
            $estimated = $estimated || $source !== 'invoice';
        }
        return array('known_cost'=>(int) round($known * 100), 'missing'=>$missing, 'estimated'=>$estimated, 'complete'=>$costed > 0 && !$missing);
    }

    public static function order(array $source, array $invoice, array $lines)
    {
        $cost = self::costs($lines);
        $sales = KreaEatsReport::nativeCents($invoice['total_ht']);
        // The payout already includes Uber fees and adjustments. Do not deduct them twice.
        $payout = (int) $source['net'];
        $result = $payout - $cost['known_cost'];
        return $cost + array('state'=>$cost['complete'] ? 'calculated' : 'missing', 'sales_ht'=>$sales,
            'profit'=>$result, 'partial'=>!$cost['complete'], 'payout'=>$payout,
            'rate'=>$payout > 0 ? (int) round($result * 10000 / $payout) : null);
    }
}
