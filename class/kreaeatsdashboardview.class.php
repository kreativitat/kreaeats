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
            array('KreaEatsSalesProfit', $costs['profit'], 'KreaEatsProfitShort')
        );
        foreach ($cards as $index=>$card) {
            print '<article><span>'.kreaeatsText($card[0]).'</span><strong>'.($card[1] === null ? kreaeatsText('KreaEatsValueUnavailable') : kreaeatsMoney($card[1])).'</strong>';
            if ($index === 1 || $index === 2) {
                $rate = $economics[$index === 1 ? 'fee_rate' : 'retained_rate'];
                print '<div class="ke-rate">'.($rate === null ? '—' : self::number($rate / 100).' %').' '.kreaeatsText('KreaEatsOfSales').'</div>';
            }
            if ($index === 3) { print '<div class="ke-rate">'.($costs['state'] === 'forbidden' ? kreaeatsText('KreaEatsCostForbidden') : $costs['calculated'].' / '.$costs['total'].' '.kreaeatsText('KreaEatsCostCoverage')).'</div>'; }
            print '<small>'.kreaeatsText($card[2]).'</small></article>';
        }
        print '</div><div class="ke-visual-grid"><section class="ke-panel ke-cash-panel"><div class="ke-chart-heading"><div><h2>'.kreaeatsText('KreaEatsMoneyPath').'</h2><p>'.kreaeatsText('KreaEatsReportSource').'</p></div><span class="ke-badge">'.kreaeatsText('KreaEatsCommissionRate').' '.($economics['commission_rate'] === null ? '—' : self::number($economics['commission_rate'] / 100).' %').'</span></div>';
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

    private static function bridge(array $e)
    {
        if (!$e['has_data']) { print '<p class="ke-chart-empty">'.kreaeatsText('KreaEatsNoReportChart').'</p>'; return; }
        $adjustments = $e['net'] - $e['sales'] + $e['fees'] + $e['difference'];
        $steps = array(array(0,$e['sales'],'KreaEatsSales',$e['sales']),array($e['sales'],$e['sales']-$e['fees'],'KreaEatsFees',-$e['fees']),array($e['sales']-$e['fees'],$e['sales']-$e['fees']+$adjustments,'KreaEatsAdjustments',$adjustments),array(0,$e['net'],'KreaEatsPayout',$e['net']));
        $values=array_merge(array(0),array_column($steps,0),array_column($steps,1));$min=min($values);$max=max($values);$range=max(1,$max-$min);
        print '<svg viewBox="0 0 620 245" class="ke-bridge" role="img" aria-label="'.kreaeatsText('KreaEatsMoneyPath').'"><title>'.kreaeatsText('KreaEatsMoneyPath').'</title>';
        $zero=185-(0-$min)*135/$range;
        print '<line x1="20" y1="'.$zero.'" x2="600" y2="'.$zero.'" stroke="#d8e2ea"/>';
        foreach($steps as $i=>$step){$y1=185-($step[0]-$min)*135/$range;$y2=185-($step[1]-$min)*135/$range;$x=35+$i*150;$color=$i===1?'#c98959':($i===3?'#183f56':'#719fac');
            print '<g><title>'.kreaeatsText($step[2]).': '.kreaeatsMoney($step[3]).'</title><rect x="'.$x.'" y="'.min($y1,$y2).'" width="100" height="'.max(2,abs($y1-$y2)).'" rx="5" fill="'.$color.'"/><text x="'.($x+50).'" y="'.(min($y1,$y2)-12).'" text-anchor="middle">'.kreaeatsMoney($step[3]).'</text><text x="'.($x+50).'" y="218" text-anchor="middle" class="ke-axis">'.kreaeatsText(array('KreaEatsChartSales','KreaEatsChartFees','KreaEatsChartAdjustments','KreaEatsChartPayout')[$i]).'</text></g>';
        }
        print '</svg>';
        if ($e['difference']) { print '<p class="ke-alert">'.kreaeatsText('KreaEatsProfitDifference').': '.kreaeatsMoney($e['difference']).'</p>'; }
    }

    private static function trend(array $a)
    {
        if (!$a['days']) { print '<p class="ke-chart-empty">'.kreaeatsText('KreaEatsNoNativeTrend').'</p>'; return; }
        $max=max(1,max(array_column($a['days'],'sales')));$count=count($a['days']);$width=560/$count;
        print '<svg viewBox="0 0 620 180" class="ke-trend" role="img" aria-label="'.kreaeatsText('KreaEatsNativeTrend').'"><title>'.kreaeatsText('KreaEatsNativeTrend').'</title><line x1="30" y1="135" x2="590" y2="135" stroke="#d8e2ea"/>';
        foreach($a['days'] as $i=>$day){$height=110*$day['sales']/$max;$date=$a['monthly']?date('m/Y',strtotime($day['date'].'-01')):date('d/m',strtotime($day['date']));
            print '<g tabindex="0" aria-label="'.kreaeatsEscape($date).' '.kreaeatsMoney($day['sales']).'"><title>'.kreaeatsEscape($date).' · '.kreaeatsMoney($day['sales']).' · '.(int)$day['invoices'].' '.kreaeatsText('KreaEatsNativeInvoices').'</title><rect x="'.(30+$i*$width+1).'" y="'.(135-$height).'" width="'.max(1,$width-3).'" height="'.$height.'" rx="3" fill="#477f9b"/></g>';
        }
        print '<text x="30" y="165" class="ke-axis">'.kreaeatsEscape($a['days'][0]['date']).'</text><text x="590" y="165" text-anchor="end" class="ke-axis">'.kreaeatsEscape($a['days'][$count-1]['date']).'</text></svg><details class="ke-data-note"><summary>'.kreaeatsText('KreaEatsChartValues').'</summary><div class="ke-scroll"><table><tr><th>'.kreaeatsText('Date').'</th><th>'.kreaeatsText('KreaEatsNativeInvoices').'</th><th>'.kreaeatsText('KreaEatsNativeSales').'</th></tr>';
        foreach($a['days'] as $day){print '<tr><td>'.kreaeatsEscape($day['date']).'</td><td>'.(int)$day['invoices'].'</td><td>'.kreaeatsMoney($day['sales']).'</td></tr>';}
        print '</table></div></details>';
    }
}
