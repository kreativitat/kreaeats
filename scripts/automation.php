<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

// This entry point is only reachable through a restricted SSH key or an explicit CLI run.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
$command = getenv('SSH_ORIGINAL_COMMAND') ?: implode(' ', array_slice($argv, 1));
if (!preg_match('/^run ([1-9][0-9]*)$/D', $command, $match)) { fwrite(STDERR, "Invalid operation\n"); exit(64); }
$entity = (int) $match[1];
$root = dirname(__DIR__, 3);
$private = dirname($root).'/private/kreaeats';
$configPath = $private.'/automation.json';
if (!is_file($configPath) || (fileperms($configPath) & 0077)) { fwrite(STDERR, "Private configuration required\n"); exit(78); }
$config = json_decode(file_get_contents($configPath), true, 16, JSON_THROW_ON_ERROR);
if (!isset($config['entities'][(string) $entity])) { fwrite(STDERR, "Entity not enabled\n"); exit(77); }
$lock = fopen($private.'/automation-'.$entity.'.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo json_encode(array('entity'=>$entity, 'state'=>'busy'))."\n"; exit(75); }
try {
    chdir($root);
    require $root.'/master.inc.php';
    require_once $root.'/custom/multicompany/class/actions_multicompany.class.php';
    require_once dirname(__DIR__).'/class/kreaeatsservice.class.php';
    require_once dirname(__DIR__).'/class/kreaeatsconnector.class.php';
    require_once dirname(__DIR__).'/class/kreaeatsautomation.class.php';
    $conf = new Conf(); $conf->entity = $entity; $conf->setValues($db); $conf->setEntityValues($db, $entity);
    $mc = new ActionsMulticompany($db); $mc->setValues($conf);
    $user = new User($db);
    if ($user->fetch((int) $config['entities'][(string) $entity]['user_id']) <= 0 || empty($user->statut) || (int) $user->entity !== $entity || !empty($user->admin)) { throw new RuntimeException('KreaEatsForbidden'); }
    $user->getrights();
    if (!isModEnabled('kreaeats') || !$user->hasRight('kreaeats', 'import') || !$user->hasRight('kreaeats', 'reconcile')) { throw new RuntimeException('KreaEatsForbidden'); }
    date_default_timezone_set('Europe/Lisbon');
    // Only request closed weeks after a three-day grace period for payout finalization.
    $cutoff = new DateTimeImmutable('today -3 days');
    $end = $cutoff->modify('-'.((int) $cutoff->format('N') % 7).' days')->format('Y-m-d');
    $start = max($config['start_date'], KreaEatsSync::shiftMonths($end, -6));
    $service = new KreaEatsService($db, $user, $entity);
    $automation = new KreaEatsAutomation($service, new KreaEatsConnector($entity));
    $result = $automation->run($start, $end);
    $failed = count($result['errors']);
    foreach ($result['matching'] as $part) { $failed += $part['failed'] + (int) $part['skipped']; }
    $result = array('entity'=>$entity, 'state'=>($failed || $result['reviews']) ? 'attention' : 'ok', 'operational_ok'=>$failed === 0, 'date_start'=>$start, 'date_end'=>$end, 'finished_at'=>date(DATE_ATOM)) + $result;
    $json = json_encode($result, JSON_THROW_ON_ERROR)."\n";
    $status = $private.'/automation-'.$entity.'.json';
    file_put_contents($status.'.tmp', $json, LOCK_EX); rename($status.'.tmp', $status);
    echo $json;
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    $code = preg_match('/^KreaEats[A-Za-z]+$/D', $e->getMessage()) ? $e->getMessage() : 'KreaEatsAutomationError';
    echo json_encode(array('entity'=>$entity, 'state'=>'error', 'code'=>$code))."\n";
    exit(1);
}
