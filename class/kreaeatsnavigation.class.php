<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Calendar-week navigation independent of source export and payout boundaries. */
class KreaEatsNavigation
{
    public static function monday($date)
    {
        KreaEatsReport::date($date);
        return date('Y-m-d', strtotime($date.' -'.((int) date('N', strtotime($date)) - 1).' days'));
    }

    /** Calendar bounds from active current-company evidence, independent of export boundaries. */
    public static function weeks($service, $date = '')
    {
        $first = null; $latest = null;
        for ($offset = 0; ; $offset += 50) {
            $page = $service->settlements(0, $offset, '', '', 'date', 'desc');
            foreach (array_slice($page, 0, 50) as $row) {
                $start = self::monday($row['date_start']);
                $end = self::monday(min(date('Y-m-d'), $row['date_end']));
                if ($start > $end) { continue; }
                $first = $first === null ? $start : min($first, $start);
                $latest = $latest === null ? $end : max($latest, $end);
            }
            if (count($page) < 51) { break; }
        }
        if ($date !== '') { $date = self::monday($date); }
        if ($date > self::monday(date('Y-m-d'))) { throw new RuntimeException('KreaEatsInvalidPeriod'); }
        $current = $date ?: $latest;
        return array('current'=>$current, 'latest'=>$latest,
            'older'=>$current && $first && $current > $first ? date('Y-m-d',strtotime($current.' -7 days')) : null,
            'newer'=>$current && $latest && $current < $latest ? date('Y-m-d',strtotime($current.' +7 days')) : null);
    }

    public static function renderWeek(array $navigation)
    {
        print '<nav class="ke-week-nav" aria-label="'.kreaeatsText('KreaEatsWeekNavigation').'">';
        foreach (array('older'=>'KreaEatsPreviousWeek','newer'=>'KreaEatsNextWeek') as $direction=>$label) {
            $date = $navigation[$direction];
            $text = ($direction === 'older' ? '← ' : '').kreaeatsText($label).($direction === 'newer' ? ' →' : '');
            if ($date) {
                print '<a class="ke-button" rel="'.($direction === 'older' ? 'prev' : 'next').'" href="'.kreaeatsUrl(array('view'=>'weeks','week'=>$date)).'">'.$text.'<small>'.kreaeatsEscape(date('d/m/Y',strtotime($date)).' — '.date('d/m/Y',strtotime($date.' +6 days'))).'</small></a>';
            } else { print '<span class="ke-button ke-week-disabled" aria-disabled="true">'.$text.'</span>'; }
        }
        if ($navigation['latest'] && $navigation['latest'] !== $navigation['current']) {
            print '<a class="ke-week-latest" href="'.kreaeatsUrl(array('view'=>'weeks')).'">'.kreaeatsText('KreaEatsLatestWeek').'</a>';
        }
        print '</nav><p class="ke-muted">'.kreaeatsText('KreaEatsCalendarWeekHelp').'</p>';
    }
}
