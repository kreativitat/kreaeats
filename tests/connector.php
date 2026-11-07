<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('DOL_DOCUMENT_ROOT', dirname(__DIR__));
require_once dirname(__DIR__).'/class/kreaeatsconnector.class.php';

/** Contract fixtures replace transport only; ownership and pagination use the real client. */
class FixtureConnector extends KreaEatsConnector
{
    public $queue = array();
    public function get($path)
    {
        $expected = array_shift($this->queue);
        if (!$expected || $expected[0] !== $path) {
            throw new LogicException('Unexpected contract request');
        }
        return $expected[1];
    }
}
$checks = 0;
function verify($value) {
    global $checks;
    if (!$value) { throw new LogicException('Contract assertion failed'); }
    $checks++;
}
function fails($call, $key) {
    try { $call(); } catch (RuntimeException $e) { verify($e->getMessage() === $key); return; }
    throw new LogicException('Expected contract rejection');
}
$oldConfig = getenv('KREAEATS_CONFIG_FILE');
$path = tempnam(sys_get_temp_dir(), 'kreaeats-fixture-');
chmod($path, 0600);
file_put_contents($path, json_encode(array('42'=>array('url'=>'https://fixture.invalid','token'=>str_repeat('x', 40)))));
putenv('KREAEATS_CONFIG_FILE='.$path);
try {
    $base = array('url'=>'https://fixture.invalid','token'=>str_repeat('x', 40));
    foreach (array(0, 1023, 65536, '18008') as $badPort) {
        file_put_contents($path, json_encode(array('42'=>$base + array('loopback_port'=>$badPort))));
        fails(fn()=>new FixtureConnector(42), 'KreaEatsConnectorNotConfigured');
    }
    file_put_contents($path, json_encode(array('42'=>$base + array('loopback_port'=>18008))));
    $client = new FixtureConnector(42);
    $store = array('id'=>'fixture-store', 'entity'=>42, 'currency'=>'EUR');
    // The actual list contract deliberately has no entity field.
    $report = array('id'=>'report-one', 'store_id'=>'fixture-store', 'state'=>'complete');
    $client->queue = array(array('/stores', array($store)), array('/reports?store_id=fixture-store', array($report)), array('/stores', array($store)));
    verify($client->reports('fixture-store') === array($report) && !$client->queue);
    $foreign = $store; $foreign['entity'] = 43;
    $client->queue = array(array('/stores', array($foreign)));
    fails(fn()=>$client->reports('fixture-store'), 'KreaEatsForbidden');
    $client->queue = array(array('/stores', array($store)), array('/reports?store_id=fixture-store', array($report)), array('/stores', array($foreign)));
    fails(fn()=>$client->reports('fixture-store'), 'KreaEatsForbidden');
    $hash = str_repeat('a', 64);
    $meta = $report + array('entity'=>42, 'report_type'=>'PAYMENT_DETAILS_REPORT', 'sections'=>array(array('section_id'=>'section-one','state'=>'complete','sha256'=>$hash)));
    $page = array('sha256'=>$hash,'offset'=>0,'total_rows'=>201,'columns'=>array('original'),'rows'=>array_fill(0,200,array('original'=>'001.00')));
    $last = $page; $last['offset']=200; $last['rows']=array(array('original'=>'-1,20'));
    $queue = array(array('/reports/report-one',$meta),array('/reports/report-one/sections/section-one/rows?offset=0&limit=200',$page),array('/reports/report-one/sections/section-one/rows?offset=200&limit=200',$last),array('/reports/report-one',$meta));
    $client->queue=$queue;
    $result=$client->section('report-one','section-one','fixture-store');
    verify(count($result['rows'])===201 && $result['rows'][200]['original']==='-1,20' && !$client->queue);
    $client->queue=$queue; $client->queue[2][1]['sha256']=str_repeat('b',64);
    fails(fn()=>$client->section('report-one','section-one','fixture-store'), 'KreaEatsReportChanged');
    $client->queue=$queue; $client->queue[2][1]['offset']=0;
    fails(fn()=>$client->section('report-one','section-one','fixture-store'), 'KreaEatsReportChanged');
    $client->queue=$queue; $client->queue[1][1]['total_rows']=10001;
    fails(fn()=>$client->section('report-one','section-one','fixture-store'), 'KreaEatsReportRowLimit');
    $client->queue=$queue; $client->queue[2][1]['rows']=array();
    fails(fn()=>$client->section('report-one','section-one','fixture-store'), 'KreaEatsInvalidReport');
    $client->queue=$queue; $client->queue[3][1]['entity']=43;
    fails(fn()=>$client->section('report-one','section-one','fixture-store'), 'KreaEatsReportChanged');
    $client->queue=$queue; $client->queue[0][1]['entity']=43;
    fails(fn()=>$client->section('report-one','section-one','fixture-store'), 'KreaEatsReportNotReady');
    $empty=$page; $empty['total_rows']=0; $empty['rows']=array();
    $client->queue=array(array('/reports/report-one',$meta),array('/reports/report-one/sections/section-one/rows?offset=0&limit=200',$empty),array('/reports/report-one',$meta));
    verify($client->section('report-one','section-one','fixture-store')['rows']===array());
    echo "$checks connector contract checks passed; no network calls.\n";
} finally {
    unlink($path);
    putenv($oldConfig === false ? 'KREAEATS_CONFIG_FILE' : 'KREAEATS_CONFIG_FILE='.$oldConfig);
}
