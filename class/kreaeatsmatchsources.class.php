<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

require_once __DIR__.'/kreaeatsautomatch.class.php';

/** Bounded read-only source scan, preserving every active company competitor. */
class KreaEatsMatchSources
{
    /** Reuse only compact immutable source facts; check active source identity each time. */
    public static function index($db, $entity, $previous = null)
    {
        $context = array(spl_object_id($db), (int) $entity);
        $version = self::version($db, $entity);
        if ($previous !== null && $previous['context'] === $context && $previous['version'] === $version) {
            return $previous;
        }
        $index = array('context'=>$context, 'version'=>$version, 'counts'=>array(), 'rows'=>array());
        foreach (self::read($db, $entity) as $source) {
            $row = $source['row']; $key = KreaEatsAutoMatch::sourceKey($row); $store = $source['store'];
            if ($key !== '' && (int) $row['gross'] !== 0) {
                $index['counts'][$store][$key] = ($index['counts'][$store][$key] ?? 0) + 1;
            }
            if ((int) $row['gross'] > 0 && empty($row['difference'])) { $index['rows'][] = $row; }
        }
        // Outside a transaction, fail visibly if an import changed during the scan.
        if (self::version($db, $entity) !== $version) { throw new RuntimeException('KreaEatsReportChanged'); }
        return $index;
    }

    private static function version($db, $entity)
    {
        if ((int) $entity < 1) { throw new RuntimeException('KreaEatsForbidden'); }
        $result = $db->query('SELECT s.rowid,s.fk_store,b.source_hash FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE s.entity='.(int) $entity.' AND b.superseded_by=0 ORDER BY s.rowid');
        if (!$result) { throw new RuntimeException('KreaEatsDatabaseError'); }
        $version = array();
        while ($row = $db->fetch_object($result)) { $version[] = array((int) $row->rowid, (int) $row->fk_store, $row->source_hash); }
        $db->free($result);
        return $version;
    }

    public static function read($db, $entity)
    {
        if ((int) $entity < 1) { throw new RuntimeException('KreaEatsForbidden'); }
        $last = 0;
        while (true) {
            // Keyset pagination bounds the buffered SQL result and decoded evidence to one payout.
            $result = $db->query('SELECT s.rowid,s.fk_store,s.evidence_json FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE s.entity='.(int) $entity.' AND b.superseded_by=0 AND s.rowid>'.$last.' ORDER BY s.rowid ASC LIMIT 1');
            if (!$result) { throw new RuntimeException('KreaEatsDatabaseError'); }
            $source = $db->fetch_object($result);
            $db->free($result);
            if (!$source) { return; }
            $last = (int) $source->rowid;
            $rows = json_decode($source->evidence_json, true, 32, JSON_THROW_ON_ERROR);
            $store = (int) $source->fk_store;
            unset($source);
            foreach ($rows as $row) {
                $raw = array();
                foreach (($row['raw'] ?? array()) as $name=>$value) {
                    if (trim($name) === 'Order Accept Time') { $raw['Order Accept Time'] = $value; }
                }
                // Matchers need identity, date, amount, residual and acceptance time, not the full CSV.
                yield array('store'=>$store, 'row'=>array(
                    '_uid'=>$last.':'.$row['source_row'], 'source_row'=>$row['source_row'],
                    'order_ref'=>$row['order_ref'] ?? '', 'order_date'=>$row['order_date'] ?? '',
                    'gross'=>$row['gross'], 'difference'=>$row['difference'] ?? 0, 'raw'=>$raw
                ));
            }
            unset($rows, $row);
        }
    }
}
