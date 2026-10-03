<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Navigation over available current-entity settlement periods, newest first. */
class KreaEatsNavigation
{
    public static function periods($service, $id = 0)
    {
        $newer = null;
        $latest = null;
        for ($offset = 0; ; $offset += 50) {
            $page = $service->settlements(0, $offset, '', '', 'date', 'desc');
            if ($latest === null && $page) { $latest = $page[0]; }
            foreach (array_slice($page, 0, 50) as $index => $row) {
                if (!$id || (int) $row['rowid'] === (int) $id) {
                    return array('current'=>$row, 'newer'=>$newer, 'older'=>$page[$index + 1] ?? null, 'latest'=>$latest);
                }
                $newer = $row;
            }
            if (count($page) < 51) { break; }
        }
        // Archived links remain readable but never acquire unrelated neighbours.
        return array('current'=>null, 'newer'=>null, 'older'=>null, 'latest'=>$latest);
    }

    public static function render($service, $id)
    {
        $navigation = self::periods($service, $id);
        print '<nav class="ke-week-nav" aria-label="'.kreaeatsText('KreaEatsWeekNavigation').'">';
        foreach (array('older'=>'KreaEatsPreviousWeek','newer'=>'KreaEatsNextWeek') as $direction=>$label) {
            $row = $navigation[$direction];
            $arrow = $direction === 'older' ? '← ' : ' →';
            $text = ($direction === 'older' ? $arrow : '').kreaeatsText($label).($direction === 'newer' ? $arrow : '');
            if ($row) {
                print '<a class="ke-button" rel="'.($direction === 'older' ? 'prev' : 'next').'" href="'.kreaeatsUrl(array('id'=>$row['rowid'])).'">'.$text.'<small>'.kreaeatsEscape(date('d/m/Y',strtotime($row['date_start'])).' — '.date('d/m/Y',strtotime($row['date_end']))).'</small></a>';
            } else {
                print '<span class="ke-button ke-week-disabled" aria-disabled="true">'.$text.'</span>';
            }
        }
        if ($navigation['latest'] && (int) $navigation['latest']['rowid'] !== (int) $id) {
            print '<a class="ke-week-latest" href="'.kreaeatsUrl(array('view'=>'weeks')).'">'.kreaeatsText('KreaEatsLatestWeek').'</a>';
        }
        print '</nav><p class="ke-muted">'.kreaeatsText('KreaEatsWeekNavigationHelp').'</p>';
    }
}
