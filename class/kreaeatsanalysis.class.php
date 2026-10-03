<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Native dashboard adapter for the optional shared KreaFlow weekly analysis. */
class KreaEatsAnalysis
{
    public static function available($user)
    {
        if (!isModEnabled('kreaeats') || !isModEnabled('kreaflow') || !empty($user->socid)
            || !$user->hasRight('kreaeats', 'read') || !$user->hasRight('facture', 'lire')
            || !$user->hasRight('fournisseur', 'facture', 'lire') || !$user->hasRight('banque', 'lire')) {
            return false;
        }
        $path = __DIR__.'/../../kreaflow/class/KreaFlowEatsAnalysisRunner.class.php';
        if (!is_file($path)) { return false; }
        require_once $path;
        return KreaFlowEatsAnalysis::available();
    }

    public static function week($service, $date)
    {
        try { KreaEatsReport::date($date); } catch (Throwable $e) { throw new RuntimeException('KreaEatsInvalidPeriod', 400); }
        if ($date > date('Y-m-d')) { throw new RuntimeException('KreaEatsInvalidPeriod', 400); }
        $start = date('Y-m-d', strtotime($date.' -'.((int) date('N', strtotime($date)) - 1).' days'));
        $sunday = date('Y-m-d', strtotime($start.' +6 days'));
        $end = min($sunday, date('Y-m-d'));
        require_once __DIR__.'/../../kreaflow/class/KreaFlowEatsDashboard.class.php';
        $week = (new KreaFlowEatsDashboard($service))->week($start, $end, 'amount');
        $week['period']['limited'] = $end !== $sunday;
        return $week;
    }

    public static function analyse($db, $user, $service, $entity, $date)
    {
        global $conf;
        // Revalidate before reference queries, cache reads or provider calls.
        if ((int) $entity !== (int) $conf->entity || !self::available($user)) {
            throw new RuntimeException('KreaEatsAnalysisDisabled', 403);
        }
        $week = self::week($service, $date);
        if (!$week['economics']['has_data']) { throw new RuntimeException('KreaEatsAnalysisEmpty', 409); }
        $previous = null;
        if (!$week['period']['limited']) {
            $previous = KreaFlowEatsAnalysis::facts(self::week($service, date('Y-m-d', strtotime($week['period']['start'].' -7 days'))));
        }
        // Entity is shared metadata; look up only the explicitly validated active entity.
        $res = $db->query('SELECT label FROM '.MAIN_DB_PREFIX.'entity WHERE rowid = '.(int) $entity);
        if (!$res) { throw new RuntimeException('KreaEatsAnalysisUnavailable', 503); }
        $row = $db->fetch_object($res);
        $db->free($res);
        return KreaFlowEatsAnalysisRunner::run($db, (int) $entity, (int) $user->id, $row ? $row->label : '', $week, $previous);
    }

    public static function render($start, $end)
    {
        global $user, $conf;
        if (!self::available($user)) { return; }
        $date = max($start, min($end, date('Y-m-d', strtotime('last sunday'))));
        $date = min($date, date('Y-m-d'));
        print '<section class="ke-panel ke-analysis" id="weekly-analysis" data-endpoint="'.kreaeatsEscape(dol_buildpath('/kreaeats/analysis.php', 1)).'" data-entity="'.(int) $conf->entity.'" data-token="'.kreaeatsEscape(newToken()).'">';
        print '<h2>'.kreaeatsText('KreaEatsAnalysisHeading').'</h2><p class="ke-muted">'.kreaeatsText('KreaEatsAnalysisScope').'</p>';
        print '<form class="ke-toolbar"><label>'.kreaeatsText('KreaEatsAnalysisWeek').'<input type="date" name="week" value="'.kreaeatsEscape($date).'" max="'.date('Y-m-d').'" required></label><button type="submit">'.kreaeatsText('KreaEatsAnalysisShow').'</button></form>';
        print '<p class="ke-analysis-status" role="status" aria-live="polite" data-loading="'.kreaeatsText('KreaEatsAnalysisLoading').'" data-error="'.kreaeatsText('KreaEatsAnalysisUnavailable').'"></p><div class="ke-analysis-result" hidden><h3 class="ke-analysis-period"></h3><div class="ke-analysis-grid">';
        foreach (array('summary','performance','products','weather','reconciliation','actions') as $section) {
            print '<article><h3>'.kreaeatsText('KreaEatsAnalysis'.ucfirst($section)).'</h3><p data-section="'.$section.'"></p></article>';
        }
        print '</div><p class="ke-muted ke-analysis-saved" data-label="'.kreaeatsText('KreaEatsAnalysisSaved').'"></p></div><p class="ke-muted">'.kreaeatsText('KreaEatsAnalysisReuse').'</p><noscript>'.kreaeatsText('KreaEatsAnalysisJavascript').'</noscript></section>';
        print '<script src="'.kreaeatsEscape(dol_buildpath('/kreaeats/js/analysis.js', 1).'?v='.filemtime(__DIR__.'/../js/analysis.js')).'" defer></script>';
    }
}
