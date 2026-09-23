<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
$loaded = false;
foreach (array(__DIR__.'/../../../main.inc.php', __DIR__.'/../../../../main.inc.php') as $entry) {
    if (is_file($entry)) {
        require_once $entry;
        $loaded = true;
        break;
    }
}
if (!$loaded) {
    http_response_code(500);
    exit('Dolibarr bootstrap unavailable');
}
$langs->load('kreaeats@kreaeats');
if (!isModEnabled('kreaeats') || !empty($user->socid) || !$user->hasRight('kreaeats', 'read')) {
    accessforbidden();
}
require_once __DIR__.'/../class/kreaeatsservice.class.php';
require_once __DIR__.'/../class/kreaeatsconnector.class.php';
require_once __DIR__.'/kreaeats.lib.php';
try {
    $service = new KreaEatsService($db, $user, $conf->entity);
} catch (Throwable $e) {
    accessforbidden();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = GETPOST('token', 'alphanohtml');
    if (!$submitted || !currentToken() || !hash_equals(currentToken(), $submitted)) {
        accessforbidden();
    }
}
