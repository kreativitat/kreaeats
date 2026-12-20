<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Verify the additive tables loaded by native activation and upgrade older report batches. */
class KreaEatsUpgrade
{
    public static function run($db)
    {
        $table = MAIN_DB_PREFIX.'kreaeats_batch';
        $columns = $db->query('SHOW COLUMNS FROM '.$table.' LIKE \'superseded_by\'');
        if (!$columns) { return -1; }
        if (!$db->num_rows($columns) && !$db->query('ALTER TABLE '.$table.' ADD COLUMN superseded_by integer NOT NULL DEFAULT 0')) { return -1; }
        $disputes = $db->query('SELECT rowid,entity,fk_settlement,source_row,revision,dispute_status,note,contested_at,'
            .'external_dispute_id,fk_user_author,recorded_utc FROM '.MAIN_DB_PREFIX.'kreaeats_dispute WHERE 1=0');
        return $disputes ? 1 : -1;
    }
}
