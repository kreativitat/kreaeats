<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/class/kreaeatsprofitability.class.php';
$checks=0;
function verifyProfit($condition,$message) { global $checks; if (!$condition) { throw new RuntimeException($message); } $checks++; }
$rows=array(
 array('components'=>array('Marketplace Fee after discount (incl VAT)'=>-2000,'Other payments (incl VAT)'=>0),'raw'=>array()),
 array('components'=>array('Marketplace Fee after discount (incl VAT)'=>-500,'Other payments (incl VAT)'=>-1200),'raw'=>array('Other payments description '=>'Ad Spend')),
 array('components'=>array('Marketplace Fee after discount (incl VAT)'=>0,'Other payments (incl VAT)'=>400),'raw'=>array('Other payments description'=>'Ad Credits'))
);
$c=KreaEatsProfitability::components($rows);
verifyProfit($c['marketplace']===2500 && $c['advertising']===800,'Commission and net advertising use signed integer report components');
$t=array('payouts'=>2,'gross'=>20000,'fees'=>-3000,'net'=>16500,'adjustments'=>-500);
$r=KreaEatsProfitability::calculate($t,$c);
verifyProfit($r['commission_rate']===1250 && $r['fee_rate']===1500,'Commission and total fee rates have distinct numerators');
verifyProfit($r['retained_rate']===8250 && $r['net']===16500,'Remaining value includes all fees and adjustments exactly once');
verifyProfit($r['other_adjustments']===300 && $r['sales']-$r['fees']-$r['advertising']+$r['other_adjustments']===$r['net'],'Advertising breakdown reconciles without double deduction');
verifyProfit($r['profit']===null,'Payout cannot become business profit without cost evidence');
$t['gross']=0;$r=KreaEatsProfitability::calculate($t,$c);
verifyProfit($r['commission_rate']===null && $r['fee_rate']===null && $r['retained_rate']===null,'Zero sales never divide by zero');
$t['gross']=-100;$r=KreaEatsProfitability::calculate($t,$c);
verifyProfit($r['retained_rate']===null,'Refund-only periods have no misleading margin percentage');
$t['gross']=20000;$t['net']=-100;$r=KreaEatsProfitability::calculate($t,$c);
verifyProfit($r['net']===-100 && $r['retained_rate']===-50,'Negative retained value is not clamped to zero');
$t['net']=21000;$r=KreaEatsProfitability::calculate($t,$c);
verifyProfit($r['retained_rate']===10500 && $r['difference']!==0,'Above-100 percent returns remain visible alongside discrepancies');
$c=KreaEatsProfitability::components(array(array('raw'=>array())));$r=KreaEatsProfitability::calculate($t,$c);
verifyProfit($r['commission_rate']===null && $r['advertising']===null && $r['fee_rate']===1500,'Legacy reports do not invent a commission or advertising breakdown');
$t['payouts']=0;$r=KreaEatsProfitability::calculate($t,$c);
verifyProfit(!$r['has_data'] && $r['fee_rate']===null,'No imported payouts means unavailable percentages');
echo "$checks profitability checks passed.\n";
