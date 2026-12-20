<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
// Included by the guarded MariaDB fixture in run.php.
if (PHP_SAPI !== 'cli' || !defined('MAIN_DB_PREFIX') || !preg_match('/^ke_test_[0-9a-f]{8}_$/D', MAIN_DB_PREFIX)) { exit(1); }
// Simulate the populated five-table installation, then replay native activation SQL twice.
$original = $service->settlement($payoutId);
sql('DROP TABLE '.MAIN_DB_PREFIX.'kreaeats_dispute');
foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement) {
    $statement = str_replace('llx_', MAIN_DB_PREFIX, $statement);
    sql($statement);
    sql($statement);
}
check(KreaEatsUpgrade::run($db) === 1 && $service->settlement($payoutId) === $original, 'Add dispute storage without changing populated evidence');
$sourceEnabled = false;
require_once DOL_DOCUMENT_ROOT.'/api/class/api_access.class.php';
require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once dirname(__DIR__).'/class/api_kreaeats.class.php';
$sourceEnabled = true;
$restler = new Luracast\Restler\Restler();
$restler->addAPIClass(KreaEatsApi::class);
class KreaEatsApiTestUser extends TestUser { public $statut = 1; }
$apiUser = new KreaEatsApiTestUser();
$apiUser->admin = 0;
DolibarrApiAccess::$user = $apiUser;
$api = new KreaEatsApi();
$denied = static function ($code, $operation) {
    try { $operation(); }
    catch (Luracast\Restler\RestException $e) {
        check($code === $e->getCode(), 'Expected API '.$code.', got '.$e->getCode().' '.$e->getMessage());
        return;
    }
    throw new RuntimeException('API accepted invalid request');
};
$makeReport = static function ($name, $start, $end, $rows) use ($uuid) {
    return array('meta'=>array('id'=>$name,'store_id'=>$uuid,'report_type'=>'PAYMENT_DETAILS_REPORT','state'=>'complete',
        'entity'=>42,'start_date'=>$start,'end_date'=>$end), 'section'=>'payment', 'columns'=>array_keys($rows[0]),
        'rows'=>$rows, 'hash'=>hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)));
};
$sale = array_replace(paymentFixture($uuid), array('Order ID'=>'#API-1','Order Date'=>'2029-01-02','Workflow ID'=>'flow-api',
    'Payout Date'=>'2029-01-08','Payout reference ID'=>'PAY-API','Order Status'=>'Completed',
    'Other payments description'=>'','Merchant to Customer Invoice Link'=>'https://example.invalid/?access_token=PRIVATE-MARKER'));
$second = array_replace($sale, array('Order ID'=>'#API-2','Workflow ID'=>'flow-second'));
$third = array_replace($sale, array('Order ID'=>'#API-3','Workflow ID'=>'flow-third','Chargeback Amount (incl. VAT)'=>'-1.10'));
$service->import(1, $makeReport('sales-api','2029-01-01','2029-01-07',array($sale,$second,$third)), $profile);
$refund = array_replace($sale, array('Order ID'=>'', 'Payout reference ID'=>'LATE-API','Payout Date'=>'2029-02-08','Order Status'=>'Refund',
    'Total Order (incl VAT)'=>'-3.50','Chargeback Amount (incl. VAT)'=>'-3.50','Total payout'=>'-3.50'));
$fee = array_fill_keys(KreaEatsPayment::COLUMNS, '0');
$fee = array_replace($fee, array('Order ID'=>'','Workflow ID'=>'','Order Status'=>'','Store UUID'=>$uuid,'Currency Code'=>'EUR',
    'Order Date'=>'','Payout Date'=>'2029-02-08','Payout reference ID'=>'ANONYMOUS-API',
    'Other payments description'=>'Separate fee','Other payments (incl VAT)'=>'-2.00','Total payout'=>'-2.00'));
$report = $makeReport('refund-api','2029-02-01','2029-02-07',array($fee,$refund,$fee));
$refundBatch = $service->import(1, $report, $profile);
$first = $api->sales('2029-01-02','2029-01-02','uber_eats','1','none',0,1);
$next = $api->sales('2029-01-02','2029-01-02','uber_eats','1','none',1,1);
check($first['total'] === 2 && $first['has_more'] && !$next['has_more'] && $first['items'][0]['id'] !== $next['items'][0]['id'], 'Deterministic refund-filtered pages');
check($api->sales('2029-01-02','2029-01-02','uber_eats','0')['total'] === 1, 'Exclude refunds including embedded chargebacks');
check($api->sales('2029-01-02','2029-01-02','uber_eats','1','none',2,1)['items'] === array(), 'Empty page past total');
check($next['items'][0]['refund_amount'] === '-1.10', 'Embedded chargeback uses the adjustment amount');
$late = $api->refunds('2029-02-03','2029-02-03');
check($late['total'] === 3 && count(array_unique(array_column($late['items'],'id'))) === 3, 'Late refund and repeated anonymous adjustments survive');
$adjustments = array_values(array_filter($late['items'], static fn($r)=>$r['kind']==='adjustment'));
check(count($adjustments)===2 && !$adjustments[0]['has_refund'] && $adjustments[0]['adjustment_amount']==='-2.00', 'Fees are independent of refund detection');
$detail = $api->sale('', '#API-1')['sale'];
$refundId = $detail['refund_ids'][0];
$saleId = $detail['id'];
check($detail === $api->sale($saleId)['sale'] && $detail === $api->sale('', 'flow-api')['sale'], 'Both exact Uber identifiers and internal ID resolve');
check($detail['gross_amount']==='15.20' && $detail['net_amount']==='12.35' && $detail['refund_amount']==='-3.50'
    && str_ends_with($refundId, ':2') && $detail['refunds'][0]['report_from']==='2029-02-01', 'Original row number and signed chargeback counted once');
check(!str_contains(json_encode($detail), 'PRIVATE-MARKER') && $detail['refund_reason']===null && $detail['refunded_items']===null
    && $detail['dispute_deadline']===null && $detail['product_lines']===null, 'No signed URL or invented evidence');
$denied(400, fn()=>$api->sales('2029-02-30'));
$denied(400, fn()=>$api->sales('2029-02-02','2029-02-01'));
$denied(400, fn()=>$api->sales('', '', 'other'));
$denied(400, fn()=>$api->sales('', '', 'uber_eats','maybe'));
$denied(400, fn()=>$api->refunds('', '', 'uber_eats','',0,101));
$denied(400, fn()=>$api->sale($saleId,'#API-1'));
$denied(400, fn()=>$api->sale());
$denied(404, fn()=>$api->sale($oldId.':1'));
$denied(404, fn()=>$api->dispute($saleId));
$denied(404, fn()=>$api->dispute($adjustments[0]['id']));
$denied(409, fn()=>$api->sale('', 'ORDER-DEMO'));

sql("INSERT INTO ".MAIN_DB_PREFIX."facture VALUES (910,42,'API-SALE','#API-1','',15.20,'2029-01-02',8,1,0,'EUR')");
sql("INSERT INTO ".MAIN_DB_PREFIX."product VALUES (910,42,'P-910','Local product',0,0)");
sql("INSERT INTO ".MAIN_DB_PREFIX."facturedet VALUES (910,910,910,2,0,0,0,15.20)");
$service->allocate((int) $saleId,'sale',910,1520,'Exact API invoice',$hash('sale',910),1,bin2hex(random_bytes(16)));
$detail = $api->sale($saleId)['sale'];
check($detail['invoices'][0]['ref']==='API-SALE' && $detail['product_lines'][0]['ref']==='P-910'
    && $api->sale($refundId)['sale']['product_lines']===$detail['product_lines'], 'Matched invoice and lines via exact sale and refund');
$apiUser->denied = array('banque.lire');
check($api->sale($saleId)['sale'] === $detail && $api->sale($refundId)['sale']['product_lines'] === $detail['product_lines'], 'Sales and refunds require invoice rights independently of bank access');
$apiUser->denied = array('produit.lire');
check($api->sale($saleId)['sale']['product_lines']===null, 'Product permission required for lines');
$apiUser->denied = array('societe.client.voir');
check(!$api->sale($saleId)['sale']['invoices'], 'Respect native salesperson ownership');
$apiUser->denied = array('kreaeats.read');
$denied(403, fn()=>$api->sales());
$apiUser->denied = array('facture.lire');
$denied(403, fn()=>$api->refunds());
$apiUser->denied = array();
$apiUser->socid=13;
$denied(403, fn()=>$api->sales());
$apiUser->socid=0;
$body = array('entity_id'=>42, 'refund_id'=>$refundId, 'preview'=>true, 'confirm'=>false, 'dispute_status'=>'contested',
    'note'=>"Manager's confirmation", 'external_dispute_id'=>'EXAMPLE-910','contested_at'=>'2029-02-09T12:30:01+01:00');
$apiUser->denied = array('kreaeats.reconcile');
$denied(403, fn()=>$api->updateDispute($body));
$apiUser->denied = array();
$conf->entity=77;
check($api->sales()['total']===0, 'No cross-company sales');
$denied(404, fn()=>$api->sale($saleId));
$denied(404, fn()=>$api->dispute($refundId));
$denied(403, fn()=>$api->updateDispute($body));
$conf->entity=42;
$denied(400, fn()=>$api->updateDispute(array_replace($body,array('preview'=>'false'))));
$denied(400, fn()=>$api->updateDispute(array_replace($body,array('contested_at'=>'2029-02-30T12:00:00Z'))));
$denied(400, fn()=>$api->updateDispute(array_replace($body,array('preview'=>false))));
$denied(400, fn()=>$api->updateDispute($body + array('unknown'=>'value')));
$denied(400, fn()=>$api->updateDispute(array_replace($body,array('note'=>'Bearer example'))));
$preview = $api->updateDispute($body);
check($preview['before']['version']===0 && $api->dispute($refundId)===$preview['before'], 'Preview persists nothing');
$confirm = array_replace($body, array('confirm'=>true,'preview'=>false,'expected_hash'=>$preview['expected_hash']));
$denied(409, fn()=>$api->updateDispute(array_replace($confirm,array('note'=>'Changed request'))));
$denied(403, fn()=>$api->updateDispute(array_replace($confirm,array('entity_id'=>77))));
$applied = $api->updateDispute($confirm);
check($applied['after']===$api->dispute($refundId) && $applied['after']['contested_at']==='2029-02-09T11:30:01Z', 'Confirmed event reads back in UTC');
$denied(409, fn()=>$api->updateDispute($confirm));
$again = $api->updateDispute($body);
check($again['before']===$again['after'] && $again['after']['version']===1, 'No-op replay');
check($api->sales('2029-01-02','2029-01-02','uber_eats','1','contested')['total']===1
    && $api->refunds('2029-02-01','2029-02-07','uber_eats','contested')['total']===1, 'Status filter matches both original order and late refund');
$won = array('entity_id'=>42,'refund_id'=>$refundId,'dispute_status'=>'won','preview'=>true);
$plan = $api->updateDispute($won);
$api->updateDispute(array_replace($won,array('preview'=>false,'confirm'=>true,'expected_hash'=>$plan['expected_hash'])));
$history = $api->sale($saleId)['sale']['dispute_history'];
check(count($history)===2 && $history[1]['external_dispute_id']==='EXAMPLE-910' && $history[1]['dispute_status']==='won', 'Preserve prior state fields and append revisions');
$denied(409, fn()=>$api->updateDispute($body));
$report['meta']['id']='replacement-api';
rejects(fn()=>$service->import(1,$report,$profile), 'KreaEatsReviewedPeriod');
check((int) array_column($service->importCoverage(1),'protected','rowid')[$refundBatch]===1, 'Disputes protect original coverage');

$price = array_replace($fee, array('Order ID'=>'#API-1','Workflow ID'=>'flow-api','Payout reference ID'=>'PRICE-API',
    'Price Adjustments (incl. VAT)'=>'-0.30','Other payments (incl VAT)'=>'0','Other payments description'=>'','Total payout'=>'-0.30'));
$service->import(1,$makeReport('price-api','2029-03-01','2029-03-07',array($price)),$profile);
$priceItem = $api->refunds('2029-03-01','2029-03-07')['items'][0];
check($priceItem['price_adjustment_amount']==='-0.30' && $priceItem['adjustment_amount']==='0.00'
    && $api->sale($saleId)['sale']['adjustments'][0]['id']===$priceItem['id'], 'Linked price adjustments remain separate from marketing');
$duplicate = array_replace($sale,array('Order Date'=>'2029-04-04','Payout reference ID'=>'DUPLICATE-API'));
$service->import(1,$makeReport('duplicate-api','2029-04-01','2029-04-07',array($duplicate)),$profile);
$denied(409, fn()=>$api->sale('', 'flow-api'));
check(!$api->sales('2029-04-04','2029-04-04','uber_eats','1')['total'] && !$api->sale($saleId)['sale']['refund_ids']
    && !$api->sale($refundId)['sale']['invoices'], 'Ambiguous orders outside a page or date window cannot inherit refunds or invoices');
