<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__).'/class/kreaeatsreport.class.php';
require dirname(__DIR__).'/class/kreaeatssaleprofit.class.php';
$checks=0;
function verifyCost($ok,$message) { global $checks; if (!$ok) { throw new RuntimeException($message); } $checks++; }
$source=array('fees'=>-300,'adjustments'=>20,'net'=>2000);
$invoice=array('total_ht'=>'20.000000');
$line=array('qty'=>'2','buy_price_ht'=>'1.23456','cost_price'=>'4','pmp'=>'8','product_id'=>7,'product_ref'=>'PRODUCT','product_label'=>'Example');
$profit=KreaEatsSaleProfit::order($source,$invoice,array($line));
verifyCost($profit['known_cost']===247 && $profit['profit']===1753 && $profit['rate']===8765,'Profit deducts only product costs from payout without repeating fees or VAT');
verifyCost(!$profit['estimated'],'Invoice cost takes precedence over current costs');
$line['buy_price_ht']=0;
$profit=KreaEatsSaleProfit::order($source,$invoice,array($line));
verifyCost($profit['known_cost']===800 && $profit['estimated'],'Current catalogue cost is an explicitly estimated fallback');
$line['cost_price']=0;
verifyCost(KreaEatsSaleProfit::costs(array($line))['known_cost']===1600,'PMP is the last available native cost fallback');
$line['pmp']=0;
$profit=KreaEatsSaleProfit::order($source,$invoice,array($line));
verifyCost($profit['profit']===2000 && $profit['partial'] && count($profit['missing'])===1,'Missing costs retain a visible, explicitly incomplete estimate');
verifyCost(!KreaEatsSaleProfit::costs(array())['complete'],'No invoice lines means unknown costs');
$line['cost_price']=2;$line['qty']=-1;
verifyCost(!KreaEatsSaleProfit::costs(array($line))['complete'],'Negative quantities require review');
$line['qty']=1;$line['fk_parent_line']=9;
verifyCost(!KreaEatsSaleProfit::costs(array($line))['complete'],'Nested line cost is not silently double counted');
$line['fk_parent_line']=0;$line['cost_price']=25;
verifyCost(KreaEatsSaleProfit::order($source,$invoice,array($line))['profit']===-500,'Losses remain negative');
$line['qty']=0;
verifyCost(!KreaEatsSaleProfit::costs(array($line))['complete'],'Zero-quantity-only invoice cannot produce a profit');
$menu=array('qty'=>1,'buy_price_ht'=>2,'total_ttc'=>10);
$component=array('qty'=>1,'buy_price_ht'=>3,'total_ttc'=>0);
verifyCost(KreaEatsSaleProfit::costs(array($menu,$component))['known_cost']===200,'Zero-price POS component cannot double count billed menu cost');
verifyCost(KreaEatsSaleProfit::order(array('net'=>-100,'fees'=>0,'adjustments'=>0),$invoice,array($menu))['profit']===-300,'Negative payout remains a loss');
echo "$checks product-cost checks passed.\n";
