<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Bounded read-only source scan, preserving every active company competitor. */
class KreaEatsMatchSources
{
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
