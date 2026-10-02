<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/class/kreaeatsautobank.class.php';
$checks = 0;
function bankCheck($ok) { global $checks; if (!$ok) { throw new RuntimeException('Bank check failed: '.($checks + 1)); } $checks++; }
$s = array('payout_ref'=>'PAYOUT-12345', 'net'=>1235, 'evidence_json'=>json_encode(array(array('payout_date'=>'2027-03-08'))));
$t = array('rowid'=>1, 'ref'=>'UBER PAYOUT-12345 EUR', 'external_ref'=>'', 'amount'=>'12.35', 'available'=>1235, 'document_date'=>'2027-03-09');
function bankState($s, $targets, $links=array(), $count=1) { return KreaEatsAutoBank::plan($s, $targets, $links, $count)['state']; }
bankCheck(bankState($s, array($t))==='ready');
foreach (array('OTHER', 'XPAYOUT-12345', 'PAYOUT-123456') as $ref) { bankCheck(bankState($s, array(array_replace($t, array('ref'=>$ref))))==='notfound'); }
bankCheck(bankState($s, array(array_replace($t, array('ref'=>'', 'external_ref'=>'payout-12345'))))==='ready');
bankCheck(bankState($s, array($t, $t))==='duplicate');
bankCheck(bankState($s, array($t), array(), 2)==='duplicate');
bankCheck(bankState($s, array(array_replace($t, array('amount'=>'12.34'))))==='amount');
bankCheck(bankState($s, array(array_replace($t, array('available'=>1000))))==='used');
foreach (array('2027-03-07', '2027-03-16') as $date) { bankCheck(bankState($s, array(array_replace($t, array('document_date'=>$date))))==='date'); }
bankCheck(bankState($s, array(array_replace($t, array('document_date'=>'2027-03-15'))))==='ready');
bankCheck(bankState(array_replace($s, array('payout_ref'=>'')), array($t))==='pending');
bankCheck(bankState(array_replace($s, array('net'=>-1235)), array($t))==='manual');
foreach (array(array(), array(array('payout_date'=>'')), array(array('payout_date'=>'2027-02-30')), array(array('payout_date'=>'2027-03-08'), array('payout_date'=>'2027-03-09'))) as $rows) {
    bankCheck(bankState(array_replace($s, array('evidence_json'=>json_encode($rows))), array($t))==='date');
}
$link = array('kind'=>'bank', 'amount'=>1235, 'active'=>1);
bankCheck(bankState($s, array($t), array($link))==='matched');
bankCheck(bankState($s, array($t), array(array_replace($link, array('amount'=>1000))))==='manual');
bankCheck(bankState($s, array($t), array(array_replace($link, array('active'=>0))))==='manual');
echo "$checks automatic bank checks passed.\n";
