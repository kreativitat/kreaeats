<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/class/kreaeatsautomatch.class.php';
$checks = 0;
function autoCheck($value, $expected) { global $checks; if ($value !== $expected) { throw new RuntimeException('Automatic matching check '.($checks+1).' failed'); } $checks++; }
$row = array('source_row'=>1,'order_ref'=>'#AB123','order_date'=>'2026-09-01','gross'=>1520,'difference'=>0);
$target = array('rowid'=>1,'uber_codes'=>array(' ab123 '),'document_date'=>'2026-09-01','amount'=>'15.20000000','available'=>1520);
$count = array('2026-09-01|AB123'=>1);
$state = static function ($rows, $targets, $links=array(), $counts=null, $enabled=true) use ($count) { return KreaEatsAutoMatch::plan($rows, $targets, $links, $counts ?? $count, $enabled)[1]['state']; };
autoCheck($state(array($row),array($target)), 'ready');
autoCheck($state(array($row),array($target),array(),null,false), 'disabled');
autoCheck($state(array($row),array($target,$target)), 'duplicate');
autoCheck($state(array($row),array($target),array(),array('2026-09-01|AB123'=>2)), 'duplicate');
autoCheck($state(array($row),array()), 'notfound');
autoCheck($state(array($row),array(array_replace($target,array('document_date'=>'2026-09-02')))), 'notfound');
autoCheck($state(array($row),array(array_replace($target,array('amount'=>'15.21')))), 'amount');
autoCheck($state(array($row),array(array_replace($target,array('available'=>1000)))), 'used');
autoCheck($state(array($row),array(array_replace($target,array('uber_codes'=>array('AB123','OTHER'))))), 'manual');
autoCheck($state(array(array_replace($row,array('difference'=>1))),array($target)), 'difference');
autoCheck($state(array(array_replace($row,array('order_date'=>''))),array($target)), 'missing');
autoCheck($state(array(array_replace($row,array('order_date'=>'2026-02-30'))),array($target)), 'missing');
autoCheck($state(array(array_replace($row,array('order_ref'=>''))),array($target)), 'missing');
autoCheck($state(array(array_replace($row,array('gross'=>-1520))),array($target)), 'refund');
autoCheck($state(array(array_replace($row,array('gross'=>0))),array($target)), 'adjustment');
$link=array('kind'=>'sale','source_row'=>1,'active'=>1,'amount'=>1520);
autoCheck($state(array($row),array($target),array($link)), 'matched');
autoCheck($state(array($row),array($target),array(array_replace($link,array('amount'=>500)))), 'manual');
autoCheck($state(array($row),array($target),array(array_replace($link,array('source_row'=>0)))), 'manual');
autoCheck($state(array($row),array($target),array(array_replace($link,array('active'=>0)))), 'manual');
autoCheck(KreaEatsAutoMatch::code('A%123'), '');
echo "$checks automatic matching checks passed.\n";
