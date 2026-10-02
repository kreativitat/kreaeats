<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

require_once dirname(__DIR__).'/class/kreaeatspayment.class.php';
/** Synthetic values, with the observed provider schema; no customer or production data. */
function paymentFixture($uuid = '11111111-1111-4111-8111-111111111111')
{
    $row = array_fill_keys(KreaEatsPayment::COLUMNS, '0');
    return array_replace($row, array('Order ID'=>'ORDER-DEMO', 'Workflow ID'=>'workflow-demo', 'Store UUID'=>$uuid, 'Currency Code'=>'EUR', 'Order Date'=>'9/1/26', 'Payout Date'=>'9/8/26', 'Payout reference ID'=>'PAY-DEMO', 'Sales (incl. VAT)'=>'20.00', 'Offers on items (incl. VAT)'=>'-5.00', 'Bag Fee'=>'0.20', 'Total Order (incl VAT)'=>'15.20', 'Marketplace Fee after discount (incl VAT)'=>'-3.00', 'Offer Redemption Fee'=>'-0.50', 'VAT On Offer Redemption Fee'=>'-0.10', 'Marketing Adjustment (incl. VAT)'=>'1.00', 'Other payments (incl VAT)'=>'-0.25', 'Total payout'=>'12.35'));
}
