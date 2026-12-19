<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__).'/class/kreaeatsreport.class.php';
require __DIR__.'/payment-fixture.php';
$checks=0;
function testPayment($ok) { global $checks; if (!$ok) { throw new RuntimeException('Payment assertion failed #'.($checks + 1)); } $checks++; }
function failPayment($call, $key) { try {$call();} catch (RuntimeException $e) {testPayment($e->getMessage()===$key);return;} throw new RuntimeException('Expected '.$key); }
$row=paymentFixture();$map=KreaEatsPayment::mapping($row['Store UUID']);$cols=KreaEatsPayment::COLUMNS;
$normalize=fn($r)=>KreaEatsReport::normalize($cols,$r,$map);
$g=$normalize(array($row))[0];
testPayment($g['gross']===1520 && $g['fees']===-360 && $g['adjustments']===75 && $g['net']===1235);
testPayment($g['rows'][0]['difference']===0 && $g['rows'][0]['order_date']==='2026-09-01');
testPayment($normalize(array())===array());
failPayment(fn()=>$normalize(array($row,$row)), 'KreaEatsDuplicateRow');
$bad=$row;$bad['Currency Code']='USD';failPayment(fn()=>$normalize(array($bad)), 'KreaEatsInvalidStore');
$bad=$row;$bad['Store UUID']='foreign';failPayment(fn()=>$normalize(array($bad)), 'KreaEatsInvalidStore');
$bad=$row;$bad['Offer Redemption Fee']='';failPayment(fn()=>$normalize(array($bad)), 'KreaEatsInvalidAmount');
$bad=$row;$bad['Total payout']='12.34';testPayment($normalize(array($bad))[0]['rows'][0]['difference']===1);
$bad=$row;$bad['Order Date']='2/30/26';failPayment(fn()=>$normalize(array($bad)), 'KreaEatsInvalidDate');
$bad=$row;$bad['Payout reference ID']='';$bad['Payout Date']='';$pending=$normalize(array($bad))[0];
testPayment(KreaEatsReport::status($pending,array('sale'=>0,'fee'=>0,'bank'=>0))==='pending');
$badcols=$cols;$badcols[0]='Renamed order';failPayment(fn()=>KreaEatsReport::normalize($badcols,array(),$map),'KreaEatsUnknownSchema');
$reversed=array_reverse($row,true);testPayment(KreaEatsReport::normalize(array_keys($reversed),array($reversed),$map)[0]['net']===1235);
$renamed = array();
foreach ($row as $name=>$value) { $renamed[$name === 'Offers on items (excl. VAT)' ? 'Offers on items (excl. tax)' : $name] = $value; }
$current = KreaEatsReport::normalize(array_keys($renamed), array($renamed), $map)[0];
foreach (array('gross', 'fees', 'adjustments', 'net') as $field) { testPayment($current[$field] === $g[$field]); }
testPayment($current['rows'][0]['raw'] === $renamed);
// The optional financing column must be an explicit zero on every movement.
$financed = array();
foreach ($renamed as $name=>$value) {
    $financed[$name] = $value;
    if ($name === 'Container Deposit Fee') { $financed['Financing Payments'] = '0.00'; }
}
$withFinancing = fn($rows)=>KreaEatsReport::normalize(array_keys($financed), $rows, $map);
$expected = $g;
$expected['rows'][0]['raw'] = $financed;
testPayment($withFinancing(array($financed)) === array($expected));
testPayment($withFinancing(array()) === array());
$zero = array_replace($financed, array('Financing Payments'=>'0'));
failPayment(fn()=>$withFinancing(array($financed, $zero)), 'KreaEatsDuplicateRow');
foreach (array('0.01', '-0.01', '', '0.001', '0x00') as $value) {
    $second = array_replace($financed, array('Order ID'=>'SECOND', 'Workflow ID'=>'workflow-2', 'Financing Payments'=>$value));
    $error = in_array($value, array('0.01', '-0.01'), true) ? 'KreaEatsUnknownSchema' : 'KreaEatsInvalidAmount';
    failPayment(fn()=>$withFinancing(array($financed, $second)), $error);
}
$foreign = array_replace($financed, array('Store UUID'=>'foreign'));
failPayment(fn()=>$withFinancing(array($foreign)), 'KreaEatsInvalidStore');
$missing = $financed;
unset($missing['Total payout']);
foreach (array($missing, $financed + array(' Financing Payments '=>'0'), $financed + array('Unknown'=>'0')) as $bad) {
    failPayment(fn()=>KreaEatsReport::normalize(array_keys($bad), array($bad), $map), 'KreaEatsUnknownSchema');
}
$duplicate = $renamed; $duplicate['Offers on items (excl. VAT)'] = '0';
failPayment(fn()=>KreaEatsReport::normalize(array_keys($duplicate), array($duplicate), $map), 'KreaEatsUnknownSchema');
$unknown = $cols; $unknown[array_search('Offers on items (incl. VAT)', $unknown, true)] = 'Offers on items (incl. tax)';
failPayment(fn()=>KreaEatsReport::normalize($unknown, array(), $map), 'KreaEatsUnknownSchema');
$bad=$row;$bad['Total Order (incl VAT)']='-1.00';testPayment($normalize(array($bad))[0]['gross']===-100);
$s=$g+array('evidence_json'=>json_encode($g['rows']),'review_note'=>'');$covered=array('sale'=>1520,'fee'=>360,'bank'=>1235);
testPayment(KreaEatsReport::status($s,$covered)==='investigate');
$s['review_note']='Reviewed other adjustment';testPayment(KreaEatsReport::status($s,$covered)==='explained');
$row['Other payments (incl VAT)']='0';$row['Total payout']='12.60';$g=$normalize(array($row))[0];$s=$g+array('evidence_json'=>json_encode($g['rows']),'review_note'=>'');
testPayment(KreaEatsReport::status($s,array('sale'=>1520,'fee'=>360,'bank'=>1260))==='matched');
$period = KreaEatsReport::movementPeriod(array(array('order_date'=>'2026-09-21'), array('order_date'=>'2026-09-27', 'order_ref'=>'')), '2026-09-01', '2026-09-30');
testPayment($period === array('date_start'=>'2026-09-21', 'date_end'=>'2026-09-27', 'period_source'=>'movements'));
foreach (array(array(), array(array('payout_date'=>'2026-09-28')), array(array('order_date'=>'2026-09-31')), array(array('order_date'=>'2026-09-21'), array('order_date'=>''))) as $evidence) {
    $fallback = KreaEatsReport::movementPeriod($evidence, '2026-09-01', '2026-09-30');
    testPayment($fallback === array('date_start'=>'2026-09-01', 'date_end'=>'2026-09-30', 'period_source'=>'report'));
}
$outside = KreaEatsReport::movementPeriod(array(array('order_date'=>'2026-08-31'), array()), '2026-09-01', '2026-09-30');
testPayment($outside['date_start'] === '2026-08-31' && $outside['period_source'] === 'report');
$legacy = array_fill_keys($cols, '0');
$legacy = array_replace($legacy, array('Order ID'=>'', 'Workflow ID'=>'', 'Store UUID'=>$map['store_uuid'], 'Currency Code'=>'', 'Order Date'=>'9/1/26', 'Payout Date'=>'9/8/26', 'Other payments description'=>'Ad Spend', 'Other payments (incl VAT)'=>'-5.00', 'Total payout'=>'-5.00', 'Payout reference ID'=>'PAY-DEMO'));
$g = $normalize(array($row, $legacy))[0];
testPayment($g['adjustments'] === -400 && $g['rows'][1]['raw']['Currency Code'] === '');
failPayment(fn()=>$normalize(array($legacy)), 'KreaEatsInvalidStore');
$missingCurrency = $row; $missingCurrency['Currency Code'] = '';
failPayment(fn()=>$normalize(array($row, $missingCurrency)), 'KreaEatsInvalidStore');
$wrongCurrency = $legacy; $wrongCurrency['Currency Code'] = 'USD';
failPayment(fn()=>$normalize(array($row, $wrongCurrency)), 'KreaEatsInvalidStore');
$g = $normalize(array($row, $legacy, $legacy))[0];
testPayment(count($g['rows']) === 3 && $g['adjustments'] === -900 && $g['rows'][2]['source_row'] === 3);
$extended = $legacy + array('Financing Payments'=>'0.00');
$extendedRows = array($row + array('Financing Payments'=>'0'), $extended, $extended);
$repeated = KreaEatsReport::normalize(array_keys($extended), $extendedRows, $map)[0];
testPayment(count($repeated['rows']) === 3 && $repeated['adjustments'] === -900 && $repeated['rows'][2]['source_row'] === 3);
failPayment(fn()=>KreaEatsPayment::assertContinuation(array($repeated['rows'][1]), array($g['rows'][1])), 'KreaEatsPayoutAlreadyImported');
$unexplained = $legacy; $unexplained['Other payments (incl VAT)'] = '0'; $unexplained['Total payout'] = '-0.01';
testPayment($normalize(array($row, $unexplained))[0]['rows'][1]['difference'] === 1);
$refund = array_replace($legacy, array('Order ID'=>'REFUND-DEMO', 'Workflow ID'=>'refund-workflow', 'Currency Code'=>'EUR', 'Order Status'=>'Refund', 'Marketing Adjustment (incl. VAT)'=>'', 'Other payments (incl VAT)'=>'0', 'Total Order (incl VAT)'=>'-5.00', 'Chargeback Amount (incl. VAT)'=>'-5.00', 'Total payout'=>'-5.00'));
$g = $normalize(array($refund))[0];
testPayment($g['gross'] === -500 && $g['rows'][0]['difference'] === 0 && $g['rows'][0]['raw']['Marketing Adjustment (incl. VAT)'] === '');
$badRefund = $refund; $badRefund['Total payout'] = '-4.99';
failPayment(fn()=>$normalize(array($badRefund)), 'KreaEatsInvalidAmount');
$badRefund = $refund; $badRefund['Order Status'] = 'Completed';
failPayment(fn()=>$normalize(array($badRefund)), 'KreaEatsInvalidAmount');
$first = $normalize(array($row))[0]['rows'];
$next = $row; $next['Order ID'] = 'NEXT-ORDER'; $next['Workflow ID'] = 'next-workflow';
KreaEatsPayment::assertContinuation($normalize(array($next))[0]['rows'], $first);
testPayment(true);
$changed = $row; $changed['Order Date'] = '9/2/26'; $changed['Total payout'] = '999.00';
failPayment(fn()=>KreaEatsPayment::assertContinuation($normalize(array($changed))[0]['rows'], $first), 'KreaEatsPayoutAlreadyImported');
failPayment(fn()=>KreaEatsPayment::assertContinuation($first, array(array('raw'=>array()))), 'KreaEatsPayoutAlreadyImported');
failPayment(fn()=>$normalize(array_fill(0, 10001, $row)), 'KreaEatsReportRowLimit');
echo "$checks payment profile checks passed.\n";
