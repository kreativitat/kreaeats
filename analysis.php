<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
define('NOTOKENRENEWAL', 1);
require __DIR__.'/lib/bootstrap.php';
require_once __DIR__.'/class/kreaeatsanalysis.class.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    print json_encode(array('error'=>'Method not allowed'));
    exit;
}
try {
    $result = KreaEatsAnalysis::analyse($db, $user, $service, GETPOSTINT('entity'), GETPOST('week', 'alphanohtml'));
    print json_encode(array('result'=>$result), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $code = in_array($e->getCode(), array(400,403,409,502,503), true) ? $e->getCode() : 503;
    http_response_code($code);
    $key = array(400=>'KreaEatsInvalidPeriod',403=>'KreaEatsAnalysisDisabled',409=>'KreaEatsAnalysisPending',502=>'KreaEatsAnalysisFailed',503=>'KreaEatsAnalysisUnavailable')[$code];
    if ($e->getMessage() === 'KreaEatsAnalysisEmpty') { $key = 'KreaEatsAnalysisEmpty'; }
    dol_syslog('KreaEats weekly analysis: HTTP '.$code, LOG_WARNING);
    print json_encode(array('error'=>$langs->transnoentities($key)), JSON_UNESCAPED_UNICODE);
}
