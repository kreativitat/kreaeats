<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Idempotent additive upgrade for installations predating report revisions. */
class KreaEatsUpgrade
{
    public static function run($db)
    {
        $table = MAIN_DB_PREFIX.'kreaeats_batch';
        $columns = $db->query('SHOW COLUMNS FROM '.$table.' LIKE \'superseded_by\'');
        if (!$columns) { return -1; }
        if (!$db->num_rows($columns) && !$db->query('ALTER TABLE '.$table.' ADD COLUMN superseded_by integer NOT NULL DEFAULT 0')) { return -1; }
        return 1;
    }
}
