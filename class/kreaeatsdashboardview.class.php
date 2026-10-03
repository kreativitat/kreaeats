<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Accessible server-rendered business charts. No external assets or browser tracking. */
class KreaEatsDashboardView
{
    private static function number($number)
    {
        global $langs;
        return kreaeatsEscape(price($number, 0, $langs, 1, 0, 2));
    }

    public static function render(array $economics, array $analytics, array $params)
    {
        $costs = $economics['costs'] ?? array('profit'=>null,'state'=>'available','known_cost'=>0,'calculated'=>0,'total'=>0);
        print '<section class="ke-business" id="business"><div class="ke-data-scope">';
        foreach (array('KreaEatsImportedMovements'=>$economics['report_period'] ?? null,'KreaEatsNativeDates'=>isset($analytics['date_start']) ? $analytics : null) as $label=>$dates) {
            if ($dates) { print '<span><strong>'.kreaeatsText($label).'</strong> '.kreaeatsEscape(date('d/m/Y',strtotime($dates['date_start'])).' — '.date('d/m/Y',strtotime($dates['date_end']))).'</span>'; }
        }
        print '</div><div class="ke-kpis ke-business-kpis">';
        $cards = array(
            array('KreaEatsSales', $economics['has_data'] ? $economics['sales'] : null, 'KreaEatsReportedSales'),
            array('KreaEatsFees', $economics['has_data'] ? $economics['fees'] : null, 'KreaEatsFeesHint'),
            array('KreaEatsPayout', $economics['has_data'] ? $economics['net'] : null, 'KreaEatsAfterUberHelp'),
            array('KreaEatsProfitHeading', $costs['profit'], 'KreaEatsProfitShort')
        );
        foreach ($cards as $index=>$card) {
            print '<article><span>'.kreaeatsText($card[0]).'</span><strong>'.($card[1] === null ? kreaeatsText('KreaEatsValueUnavailable') : kreaeatsMoney($card[1])).'</strong>';
            if ($index === 1 || $index === 2) {
                $rate = $economics[$index === 1 ? 'fee_rate' : 'retained_rate'];
                print '<div class="ke-rate">'.($rate === null ? '—' : self::number($rate / 100).' %').' '.kreaeatsText('KreaEatsOfSales').'</div>';
            }
            if ($index === 3) {
                print '<div class="ke-rate">'.($costs['state'] === 'forbidden' ? kreaeatsText('KreaEatsCostForbidden') : ($card[1] === null ? kreaeatsText('KreaEatsNoReportChart') : kreaeatsMoney($economics['net']).' − '.kreaeatsMoney($costs['known_cost']))).'</div>';
                if (!empty($costs['partial'])) { print '<span class="ke-sub">'.kreaeatsText('KreaEatsProfitPartial').'</span>'; }
            }
            print '<small>'.kreaeatsText($card[2]).'</small></article>';
        }
        print '</div>';
        self::profit($costs);
        print '<div class="ke-visual-grid"><section class="ke-panel ke-cash-panel"><div class="ke-chart-heading"><div><h2>'.kreaeatsText('KreaEatsMoneyPath').'</h2><p>'.kreaeatsText('KreaEatsReportSource').'</p></div><span class="ke-badge">'.kreaeatsText('KreaEatsCommissionRate').' '.($economics['commission_rate'] === null ? '—' : self::number($economics['commission_rate'] / 100).' %').'</span></div>';
        self::bridge($economics);
        print '</section><section class="ke-panel"><div class="ke-chart-heading"><div><h2>'.kreaeatsText('KreaEatsNativeTrend').'</h2><p>'.kreaeatsText('KreaEatsNativeSource').'</p></div></div><div class="ke-mini-kpis"><span><strong>'.$analytics['invoices'].'</strong>'.kreaeatsText('KreaEatsNativeInvoices').'</span><span><strong>'.($analytics['average'] === null ? '—' : kreaeatsMoney($analytics['average'])).'</strong>'.kreaeatsText('KreaEatsAverageTicket').'</span><span><strong>'.kreaeatsMoney($analytics['sales']).'</strong>'.kreaeatsText('KreaEatsNativeSales').'</span></div>';
        self::trend($analytics);
        print '</section></div><section class="ke-panel ke-products" id="products"><div class="ke-chart-heading"><div><h2>'.kreaeatsText('KreaEatsTopProducts').'</h2><p>'.kreaeatsText('KreaEatsProductBasis').'</p></div><nav class="ke-segment" aria-label="'.kreaeatsText('KreaEatsProductRank').'">';
        foreach (array('amount'=>'KreaEatsRankAmount','quantity'=>'KreaEatsRankQuantity') as $metric=>$label) {
            print '<a'.($analytics['metric'] === $metric ? ' aria-current="true"' : '').' href="'.kreaeatsUrl(array_replace($params,array('productsort'=>$metric))).'#products">'.kreaeatsText($label).'</a>';
        }
        print '</nav></div><div>';
        if (!$analytics['can_products']) { print '<p class="ke-muted">'.kreaeatsText('KreaEatsProductsForbidden').'</p>'; }
        elseif (!$analytics['products']) { print '<p class="ke-chart-empty">'.kreaeatsText('KreaEatsNoProductData').'</p>'; }
        else {
            $maximum = max(array_column($analytics['products'],$analytics['metric']));
            print '<ol class="ke-ranking">';
            foreach ($analytics['products'] as $rank=>$product) {
                $width = $maximum > 0 ? max(0,min(100,100 * $product[$analytics['metric']] / $maximum)) : 0;
                print '<li><span class="ke-rank">'.($rank+1).'</span><div class="ke-product-name"><a href="'.kreaeatsEscape(dol_buildpath('/product/card.php',1).'?id='.(int) $product['rowid']).'">'.kreaeatsEscape($product['label']).'</a><span class="ke-sub">'.kreaeatsEscape($product['ref']).' · '.(int) $product['invoices'].' '.kreaeatsText('KreaEatsNativeInvoices').'</span><div class="ke-product-track" aria-hidden="true"><span style="width:'.sprintf('%.2F',$width).'%"></span></div></div><div class="ke-product-value"><strong>'.($analytics['metric'] === 'quantity' ? ((float) $product['quantity'] == (int) $product['quantity'] ? (string) (int) $product['quantity'] : self::number($product['quantity'])).' '.kreaeatsText('KreaEatsUnits') : kreaeatsMoney($product['amount'])).'</strong><span>'.($analytics['metric'] === 'quantity' ? kreaeatsMoney($product['amount']) : ((float) $product['quantity'] == (int) $product['quantity'] ? (string) (int) $product['quantity'] : self::number($product['quantity'])).' '.kreaeatsText('KreaEatsUnits')).'</span></div></li>';
            }
            print '</ol>';
        }
        print '</div><details class="ke-data-note"><summary>'.kreaeatsText('KreaEatsDataCoverage').'</summary><p>'.kreaeatsText('KreaEatsAnalyticsCoverage').'</p></details></section></section>';
    }

    private static function profit(array $costs)
    {
        if ($costs['state'] === 'forbidden') { return; }
        print '<details class="ke-profit-focus" id="profit"><summary>'.kreaeatsText('KreaEatsProfitDetails').'</summary><div class="ke-profit-result">';
        if ($costs['profit'] !== null && isset($costs['rate'])) { print '<span>'.self::number($costs['rate']/100).' % · '.kreaeatsText('KreaEatsMarginNetSales').'</span>'; }
        print '</div><div class="ke-profit-detail"><p>'.($costs['matched'] ?? $costs['calculated']).' / '.$costs['total'].' '.kreaeatsText('KreaEatsCostCoverage').'</p>';
        print '<p>'.kreaeatsText('KreaEatsSalesProfitHelp').'</p>';
        if (!empty($costs['partial'])) { print '<p>'.kreaeatsText('KreaEatsProfitPartialHelp').'</p>'; }
        $products = $costs['missing_products'] ?? array();
        if ($products) {
            print '<details><summary>'.kreaeatsText('KreaEatsReviewProductCosts').' ('.count($products).')</summary><ul class="ke-cost-links">';
            foreach ($products as $product) {
                print '<li>';
                if ($product['id']) { print '<a href="'.kreaeatsEscape(dol_buildpath('/product/card.php',1).'?id='.(int) $product['id']).'">'.kreaeatsEscape($product['ref'].' · '.$product['label']).'</a>'; }
                else { print kreaeatsText('KreaEatsCostLineUnknown'); }
                print '</li>';
            }
            print '</ul><p>'.kreaeatsText('KreaEatsCostReviewReason').'</p></details>';
        }
        print '</div></details>';
    }

    private static function bridge(array $e)
    {
        if (!$e['has_data']) { print '<p class="ke-chart-empty">'.kreaeatsText('KreaEatsNoReportChart').'</p>'; return; }
        $adjustments = $e['net'] - $e['sales'] + $e['fees'] + $e['difference'];
        $steps = array(
            array('KreaEatsChartSales', $e['sales'], 'sale'),
            array('KreaEatsChartFees', -$e['fees'], 'fee'),
            array('KreaEatsChartAdjustments', $adjustments, 'adjustment'),
            array('KreaEatsChartPayout', $e['net'], 'total')
        );
        $maximum = max(1, max(array_map('abs', array_column($steps, 1))));
        print '<div class="ke-money-equation" aria-label="'.kreaeatsText('KreaEatsMoneyPath').'">';
        foreach ($steps as $step) {
            $sign = $step[2] === 'total' ? '=' : ($step[1] < 0 ? '−' : ($step[2] === 'sale' ? '' : '+'));
            print '<div class="ke-money-row ke-money-'.$step[2].'"><span class="ke-money-sign" aria-hidden="true">'.$sign.'</span><div><span>'.kreaeatsText($step[0]).'</span><div class="ke-money-track" aria-hidden="true"><span style="width:'.sprintf('%.2F',100 * abs($step[1]) / $maximum).'%"></span></div></div><strong aria-label="'.kreaeatsEscape(strip_tags(kreaeatsMoney($step[1]))).'">'.kreaeatsMoney(in_array($step[2], array('fee','adjustment'), true) ? abs($step[1]) : $step[1]).'</strong></div>';
        }
        print '</div><p class="ke-money-help">'.kreaeatsText('KreaEatsMoneyEquationHelp').'</p>';
        if ($e['difference']) { print '<p class="ke-alert">'.kreaeatsText('KreaEatsProfitDifference').': '.kreaeatsMoney($e['difference']).'</p>'; }
    }

    private static function chartDate($date, $monthly)
    {
        if ($monthly) { return date('m/Y', strtotime($date.'-01')); }
        return kreaeatsText('KreaEatsWeekday'.date('N', strtotime($date))).' · '.date('d/m', strtotime($date));
    }

    private static function trend(array $a)
    {
        if (!$a['days']) { print '<p class="ke-chart-empty">'.kreaeatsText('KreaEatsNoNativeTrend').'</p>'; return; }
        $max = max(1, max(array_column($a['days'], 'sales')));
        $count = count($a['days']);
        $canvas = max(620, $count * 48 + 60);
        $width = ($canvas - 60) / $count;
        print '<div class="ke-trend-scroll" tabindex="0" role="region" aria-label="'.kreaeatsText('KreaEatsNativeTrend').'"><svg viewBox="0 0 '.$canvas.' 190" style="min-width:'.$canvas.'px" class="ke-trend" role="img" aria-label="'.kreaeatsText('KreaEatsNativeTrend').'"><title>'.kreaeatsText('KreaEatsNativeTrend').'</title><line x1="30" y1="135" x2="'.($canvas-30).'" y2="135" stroke="#d8e2ea"/>';
        foreach ($a['days'] as $i=>$day) {
            $height = 110 * $day['sales'] / $max;
            $date = self::chartDate($day['date'], $a['monthly']);
            $x = 30 + $i * $width;
            $weekend = !$a['monthly'] && (int) date('N', strtotime($day['date'])) >= 6;
            print '<g tabindex="0" aria-label="'.kreaeatsEscape($date).' '.kreaeatsMoney($day['sales']).'"><title>'.kreaeatsEscape($date).' · '.kreaeatsMoney($day['sales']).' · '.(int) $day['invoices'].' '.kreaeatsText('KreaEatsNativeInvoices').'</title><rect x="'.($x+5).'" y="'.(135-$height).'" width="'.max(1,$width-10).'" height="'.$height.'" rx="3" fill="'.($weekend ? '#294f67' : '#719fac').'"/>';
            if (!$a['monthly']) {
                print '<text x="'.($x+$width/2).'" y="155" text-anchor="middle" class="ke-axis">'.kreaeatsText('KreaEatsWeekday'.date('N',strtotime($day['date']))).'</text>';
            }
            print '<text x="'.($x+$width/2).'" y="173" text-anchor="middle" class="ke-axis">'.kreaeatsEscape($a['monthly'] ? $date : date('d/m',strtotime($day['date']))).'</text></g>';
        }
        print '</svg></div><details class="ke-data-note"><summary>'.kreaeatsText('KreaEatsChartValues').'</summary><div class="ke-scroll"><table><tr><th>'.kreaeatsText('Date').'</th><th>'.kreaeatsText('KreaEatsNativeInvoices').'</th><th>'.kreaeatsText('KreaEatsNativeSales').'</th></tr>';
        foreach ($a['days'] as $day) { print '<tr><td>'.kreaeatsEscape(self::chartDate($day['date'],$a['monthly'])).'</td><td>'.(int) $day['invoices'].'</td><td>'.kreaeatsMoney($day['sales']).'</td></tr>'; }
        print '</table></div></details>';
    }
}
