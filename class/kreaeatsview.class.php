<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Shared rendering for the native workspace and the explicitly labelled design preview. */
class KreaEatsView
{
    public static function status($state)
    {
        $allowed = array('pending', 'review', 'investigate', 'matched', 'explained', 'stale');
        $state = in_array($state, $allowed, true) ? $state : 'review';
        return '<span class="ke-status ke-'.$state.'">'.kreaeatsText('KreaEatsState'.ucfirst($state)).'</span>';
    }

    public static function flow(array $s, array $summary)
    {
        print '<section class="ke-flow" aria-label="'.kreaeatsText('KreaEatsReconciliation').'">';
        $panels = array(
            array('01', 'KreaEatsSales', (int) $s['gross'], 'sale', 'KreaEatsSalesEvidence'),
            array('02', 'KreaEatsFees', -(int) $s['fees'], 'fee', 'KreaEatsSupplierEvidence'),
            array('03', 'KreaEatsPayout', (int) $s['net'], 'bank', 'KreaEatsBankEvidence')
        );
        foreach ($panels as $panel) {
            $allocated = $summary['allocated'][$panel[3]];
            $difference = $panel[2] - $allocated;
            print '<article class="ke-stage"><span class="ke-step">'.$panel[0].'</span><h3>'.kreaeatsText($panel[1]).'</h3><div class="ke-amount">'.KreaEatsReport::money($panel[2]).' <small>EUR</small></div><p>'.kreaeatsText($panel[4]).'</p><div class="ke-meter"><span style="width:'.($panel[2] > 0 ? min(100, max(0, (int) ($allocated * 100 / $panel[2]))) : 0).'%"></span></div><div class="ke-stage-bottom"><span>'.kreaeatsText('KreaEatsAllocated').'<strong>'.KreaEatsReport::money($allocated).'</strong></span><span>'.kreaeatsText('KreaEatsRemaining').'<strong class="'.($difference ? 'ke-warning' : 'ke-good').'">'.KreaEatsReport::money($difference).'</strong></span></div></article>';
        }
        print '</section>';
        $difference = (int) $s['gross'] + (int) $s['fees'] + (int) $s['adjustments'] - (int) $s['net'];
        print '<section class="ke-equation"><span>'.kreaeatsText('KreaEatsAdjustments').': <strong>'.KreaEatsReport::money((int) $s['adjustments']).' EUR</strong></span><span>'.kreaeatsText('KreaEatsArithmeticDifference').': <strong class="'.($difference ? 'ke-warning' : 'ke-good').'">'.KreaEatsReport::money($difference).' EUR</strong></span>'.self::status($summary['state']).'</section>';
    }
}
