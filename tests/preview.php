<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__).'/class/kreaeatsreport.class.php';
require_once dirname(__DIR__).'/class/kreaeatsview.class.php';
require_once dirname(__DIR__).'/lib/kreaeats.lib.php';
class PreviewTranslations {
    private $labels=array();
    public function __construct() {
        foreach (file(dirname(__DIR__).'/langs/en_US/kreaeats.lang') as $line) {
            if (strpos($line,'=')!==false) {list($key,$value)=explode('=',trim($line),2);$this->labels[$key]=$value;}
        }
    }
    public function transnoentities($key){return $this->labels[$key]??$key;}
}
$langs=new PreviewTranslations();
$examples=array(
    array('title'=>'Payout DEMO-SEP-14','label'=>'Example restaurant · 07–13 September','payout_ref'=>'DEMO-SEP-14','gross'=>126400,'fees'=>-30336,'adjustments'=>0,'net'=>96064,'allocated'=>array('sale'=>126400,'fee'=>30336,'bank'=>96064)),
    array('title'=>'Payout DEMO-SEP-21','label'=>'Example restaurant · 14–20 September','payout_ref'=>'DEMO-SEP-21','gross'=>148750,'fees'=>-35700,'adjustments'=>-500,'net'=>112450,'allocated'=>array('sale'=>136250,'fee'=>35700,'bank'=>112450)),
    array('title'=>'Orders awaiting settlement','label'=>'Example restaurant · 21–23 September','payout_ref'=>'','gross'=>41800,'fees'=>-10032,'adjustments'=>0,'net'=>31768,'allocated'=>array('sale'=>41800,'fee'=>0,'bank'=>0))
);
print '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>KreaEats — visual reconciliation preview</title><style>body{margin:0;background:#f4f6f5;font-family:Inter,Arial,sans-serif;padding:30px}.ke-app{max-width:1280px}button{font:inherit}.ke-preview-nav{border-bottom:1px solid #ccd8d1;margin:-30px -30px 30px;padding:17px 30px;background:white;color:#52675a;display:flex;gap:32px}.ke-preview-nav strong{color:#176147} [hidden]{display:none!important} .ke-demo-tabs{display:flex;gap:10px;flex-wrap:wrap}.ke-app .ke-demo-tabs button{background:white;color:#2f5140;border:1px solid #cedad2}.ke-app .ke-demo-tabs button[aria-pressed=true]{background:#176147;color:white} .ke-detail-grid{display:grid;grid-template-columns:1.4fr 1fr;gap:18px}@media(max-width:800px){.ke-detail-grid{grid-template-columns:1fr}body{padding:16px}.ke-preview-nav{margin:-16px -16px 20px;padding:16px}}</style><style>'.file_get_contents(dirname(__DIR__).'/css/kreaeats.css').'</style><body><nav class="ke-preview-nav"><span>Dolibarr</span><strong>Billing</strong><span>Settlement reconciliation</span></nav><main class="ke-app"><header class="ke-header"><div><span class="ke-eyebrow">Billing / KreaEats</span><h1>Settlement reconciliation</h1><p>Follow the money from sales to invoices and bank receipts.</p></div><span class="ke-status ke-pending">DESIGN PREVIEW · FICTIONAL DATA</span></header><div class="ke-demo-tabs" aria-label="Example settlements">';
foreach($examples as $i=>$example){print '<button data-panel="p'.$i.'" aria-pressed="'.($i===0?'true':'false').'">'.kreaeatsEscape($example['title']).'</button>';}
print '</div>';
foreach($examples as $i=>$example){
    $state=KreaEatsReport::status($example,$example['allocated']);
    print '<section id="p'.$i.'" class="ke-example"'.($i?' hidden':'').'><div class="ke-toolbar"><h2>'.kreaeatsEscape($example['title']).'</h2><span class="ke-sub">'.kreaeatsEscape($example['label']).'</span></div>';
    KreaEatsView::flow($example,array('allocated'=>$example['allocated'],'state'=>$state));
    print '<div class="ke-detail-grid"><section class="ke-panel"><h2>Linked evidence</h2><table><tr><th>Source</th><th>Reference</th><th class="ke-number">Allocated</th></tr>';
    foreach(array('sale'=>'Customer invoices','fee'=>'Uber supplier invoice','bank'=>'Bank receipt') as $kind=>$label){ print '<tr><td>'.$label.'</td><td>'.($example['allocated'][$kind]?'DEMO-'.strtoupper($kind).'-'.($i+1):'Evidence required').'<span class="ke-sub">'.($kind==='sale'?'Reviewed POS sales allocation':($kind==='fee'?'Existing commission invoice':'Receiving bank account')).'</span></td><td class="ke-number">'.KreaEatsReport::money($example['allocated'][$kind]).' EUR</td></tr>'; }
    print '</table><details><summary>What does this status mean?</summary><p>'.($state==='matched'?'The settlement totals are covered by reviewed sales, supplier-invoice and bank evidence. Individual order matches remain separately traceable.':($state==='pending'?'These orders have no payout reference yet. This is normal pending evidence, not proof of late payment.':'Sales evidence is incomplete, and the report arithmetic has a 1.00 EUR difference. Neither is hidden by a settlement status.')).'</p></details></section><section class="ke-panel"><h2>Order-code matching</h2><p>Choose the Uber property in KreaEats settings from the active DoliZSynch property list.</p><p>No fixed property number. If DoliZSynch is inactive, grouped reconciliation remains available.</p><details><summary>Review controls</summary><p>Allocations require a supporting reason. Duplicate submissions, over-allocation and changed documents are checked before saving.</p></details></section></div></section>';
}
print '<p class="ke-notice">Preview only: every reference and amount on this page is fictional. The production workspace requires authenticated Dolibarr access. Evidence allocations do not create payments or mark invoices paid.</p></main><script>document.querySelectorAll("[data-panel]").forEach(button=>button.addEventListener("click",()=>{document.querySelectorAll(".ke-example").forEach(panel=>panel.hidden=panel.id!==button.dataset.panel);document.querySelectorAll("[data-panel]").forEach(item=>item.setAttribute("aria-pressed",String(item===button)));}));</script></body></html>';
