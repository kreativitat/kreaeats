<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Shared display helpers for the native business workspace. */
class KreaEatsView
{
    private const STATES = array('pending', 'review', 'investigate', 'matched', 'explained', 'stale', 'archived');

    public static function period($start, $end)
    {
        return kreaeatsEscape(date('d/m/Y', strtotime($start)).' — '.date('d/m/Y', strtotime($end)));
    }

    public static function movementPeriod(array $period)
    {
        return self::period($period['date_start'], $period['date_end'])
            .($period['period_source'] === 'report' ? '<small class="ke-sub">'.kreaeatsText('KreaEatsReportPeriodFallback').'</small>' : '');
    }

    public static function status($state)
    {
        $state = in_array($state, self::STATES, true) ? $state : 'review';
        return '<span class="ke-status ke-'.$state.'">'.kreaeatsText('KreaEatsState'.ucfirst($state)).'</span>';
    }

    public static function statusHelp()
    {
        $html = '<details class="ke-panel ke-state-help"><summary>'.kreaeatsText('KreaEatsStateHelpTitle').'</summary><dl>';
        foreach (self::STATES as $state) {
            $html .= '<dt>'.self::status($state).'</dt><dd>'.kreaeatsText('KreaEatsStateHelp'.ucfirst($state)).'</dd>';
        }
        return $html.'</dl><p>'.kreaeatsText('KreaEatsProgressHelp').'</p><p class="ke-muted">'.kreaeatsText('KreaEatsStateHelpEvidenceOnly').'</p></details>';
    }
}
