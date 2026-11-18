<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('DOL_DOCUMENT_ROOT', getenv('KREAEATS_DOLIBARR_ROOT') ?: dirname(__DIR__, 3));
define('MAIN_DB_PREFIX', 'fixture_');
function dol_syslog(...$unused) {}
$disabledIntegrationModule = '';
function isModEnabled($module) { global $disabledIntegrationModule; return $module !== $disabledIntegrationModule; }
function getEntity($unused) { return '42,77'; }
require_once DOL_DOCUMENT_ROOT.'/core/db/mysqli.class.php';
require_once dirname(__DIR__).'/class/kreaeatsbankintegration.class.php';
require __DIR__.'/payment-fixture.php';

class IntegrationResult
{
    public $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
}

/** Synthetic rows only; inherits the installed driver's real nested transaction methods. */
class IntegrationDb extends DoliDBMysqli
{
    public $store;
    public $batch;
    public $settlement;
    public $target;
    public $links = array();
    public $sources = array();
    public $candidateCount = 1;
    public $supplierEntity = 77;
    public $auditFailure = false;
    public $commands = array();
    private $savedLinks = array();

    public function __construct()
    {
        $this->transaction_opened = 0;
        $raw = paymentFixture();
        $mapping = KreaEatsPayment::mapping($raw['Store UUID']);
        $group = KreaEatsPayment::normalize(KreaEatsPayment::COLUMNS, array($raw), $mapping)[0];
        $this->store = array('rowid'=>'7', 'entity'=>'42', 'store_uuid'=>$raw['Store UUID'], 'label'=>'Synthetic store',
            'fk_account'=>'101', 'fk_supplier'=>'9', 'currency_code'=>'EUR');
        $this->batch = array('rowid'=>'10', 'entity'=>'42', 'fk_store'=>'7', 'report_id'=>'synthetic-report',
            'section_id'=>'synthetic-section', 'source_hash'=>str_repeat('a', 64), 'mapping_json'=>json_encode($mapping),
            'date_start'=>'2026-09-01', 'date_end'=>'2026-09-07', 'superseded_by'=>'0');
        $this->settlement = array('rowid'=>'20', 'entity'=>'42', 'fk_store'=>'7', 'fk_batch'=>'10',
            'payout_ref'=>$group['payout_ref'], 'review_note'=>'', 'evidence_json'=>json_encode($group['rows']));
        foreach (array('gross','fees','adjustments','net') as $key) { $this->settlement[$key] = (string) $group[$key]; }
        $this->sources = array(array('rowid'=>'20', 'fk_store'=>'7', 'fk_batch'=>'10', 'source_hash'=>str_repeat('a', 64)));
        $this->target = array('rowid'=>'30', 'ref'=>'Existing reviewed transfer', 'external_ref'=>'',
            'amount'=>'12.35000000', 'document_date'=>'2026-09-09', 'owner'=>'101');
    }

    public function escape($value) { return addslashes($value); }
    public function fetch_array($result) { return array_shift($result->rows); }
    public function query($sql, $usesavepoint = 0, $type = 'auto', $result_mode = 0)
    {
        $this->commands[] = $sql;
        if ($sql === 'BEGIN') { $this->savedLinks = $this->links; return true; }
        if ($sql === 'COMMIT') { return true; }
        if ($sql === 'ROLLBACK') { $this->links = $this->savedLinks; return true; }
        if (str_starts_with($sql, 'INSERT INTO fixture_kreaeats_audit')) { return !$this->auditFailure; }
        if (str_starts_with($sql, 'INSERT INTO fixture_kreaeats_link')) {
            preg_match('/\(([^)]+)\) VALUES \((.*)\)$/D', $sql, $match);
            $columns = explode(',', $match[1]);
            $values = array_map('stripslashes', str_getcsv($match[2], ',', "'", '\\'));
            $row = array_combine($columns, $values);
            $row['rowid'] = (string) (count($this->links) + 1); $row['active'] = '1';
            $this->links[] = $row;
            return true;
        }
        if (str_starts_with($sql, 'SELECT rowid,entity,currency_code FROM fixture_bank_account')) {
            return new IntegrationResult(str_contains($sql, 'rowid=101 ') ? array(array('rowid'=>'101','entity'=>'42','currency_code'=>'EUR')) : array());
        }
        if (str_starts_with($sql, 'SELECT rowid,entity FROM fixture_societe')) {
            if (!str_contains($sql, 'rowid=9 AND fournisseur=1 AND entity IN (42,77)')) { throw new RuntimeException('Unscoped supplier'); }
            return new IntegrationResult(in_array($this->supplierEntity, array(42,77), true) ? array(array('rowid'=>'9','entity'=>(string) $this->supplierEntity)) : array());
        }
        if (str_starts_with($sql, 'SELECT * FROM fixture_kreaeats_store')) {
            return new IntegrationResult(array($this->store));
        }
        if (str_starts_with($sql, 'SELECT * FROM fixture_kreaeats_settlement')) {
            return new IntegrationResult(str_contains($sql, 'rowid=20') ? array($this->settlement) : array());
        }
        if (str_starts_with($sql, 'SELECT * FROM fixture_kreaeats_batch')) { return new IntegrationResult(array($this->batch)); }
        if (str_starts_with($sql, 'SELECT superseded_by FROM fixture_kreaeats_batch')) { return new IntegrationResult(array($this->batch)); }
        if (str_starts_with($sql, 'SELECT s.rowid,s.fk_store,s.fk_batch,b.source_hash')) { return new IntegrationResult($this->sources); }
        if (str_starts_with($sql, 'SELECT s.rowid FROM fixture_kreaeats_settlement')) {
            if (!str_contains($sql, 's.entity=42') || !str_contains($sql, 'r.fk_account=101')
                || !str_contains($sql, 's.net=1235') || !str_contains($sql, 'b.superseded_by=0')) { throw new RuntimeException('Unscoped advice'); }
            return new IntegrationResult(array_fill(0, $this->candidateCount, array('rowid'=>'20')));
        }
        if (str_starts_with($sql, 'SELECT * FROM fixture_kreaeats_link')) {
            $rows = $this->links;
            if (str_contains($sql, 'request_key=')) {
                preg_match("/request_key='([^']+)'/", $sql, $m);
                $rows = array_filter($rows, static function ($row) use ($m) { return $row['request_key'] === $m[1]; });
            }
            if (str_contains($sql, 'active=1')) { $rows = array_filter($rows, static function ($row) { return (int) $row['active'] === 1; }); }
            return new IntegrationResult(array_values($rows));
        }
        if (str_starts_with($sql, 'SELECT t.rowid,t.label as ref')) {
            if (!str_contains($sql, 'a.entity=42') || !str_contains($sql, 'a.rowid=101')) { throw new RuntimeException('Unscoped target'); }
            return new IntegrationResult($this->target && str_contains($sql, 't.rowid=30') ? array($this->target) : array());
        }
        if (str_starts_with($sql, 'SELECT COALESCE(SUM(amount),0) as ')) {
            $used = 0;
            foreach ($this->links as $link) { if ((int) $link['active'] && $link['kind'] === 'bank') { $used += (int) $link['amount']; } }
            return new IntegrationResult(array(array(str_contains($sql, ' as used ') ? 'used' : 'amount'=>(string) $used)));
        }
        throw new RuntimeException('Unexpected fixture query: '.$sql);
    }
}

class IntegrationUser
{
    public $id = 8;
    public $statut = 1;
    public $socid = 0;
    public $deny = '';
    public function hasRight(...$parts) { return implode('.', $parts) !== $this->deny; }
}

class UnsafeIntegrationDb extends IntegrationDb
{
    public function commit($log = '') { return parent::commit($log); }
}

$conf = (object) array('entity'=>42, 'currency'=>'EUR');
$checks = 0;
function integrationCheck($ok, $label) { global $checks; if (!$ok) { throw new RuntimeException($label); } $checks++; }
function integrationReject($call, $expected) {
    try { $call(); } catch (RuntimeException $error) { integrationCheck($error->getMessage() === $expected, 'Expected '.$expected.', got '.$error->getMessage()); return; }
    throw new RuntimeException('Expected '.$expected);
}
$db = new IntegrationDb(); $user = new IntegrationUser(); $bridge = new KreaEatsBankIntegration($db, $user, 42);
$payout = $bridge->payout(20);
integrationCheck($payout['eligible'] && $payout['source_count'] === 1 && $payout['window'] === array('start'=>'2026-09-08','end'=>'2026-09-15'), 'Complete payout retains date and provenance');
integrationCheck($payout['supplier']['entity'] === '77', 'Explicit native third-party sharing permits the configured supplier');
integrationCheck(!isset($payout['settlement']['evidence_json'])
    && $payout['settlement']['evidence_hash'] === hash('sha256', $db->settlement['evidence_json']), 'Review retains an exact evidence digest instead of raw provider rows');
integrationCheck(!isset($payout['batch']['mapping_json'])
    && $payout['batch']['mapping_hash'] === hash('sha256', $db->batch['mapping_json']), 'Mapping payload is replaced by its exact digest');
$originalEvidence = $db->settlement['evidence_json'];
$db->settlement['evidence_json'] .= ' ';
integrationCheck($bridge->payout(20)['snapshot_hash'] !== $payout['snapshot_hash'], 'An evidence byte change invalidates approval even when all totals and decoded facts are unchanged');
$largeEvidence = json_decode($originalEvidence, true);
$largeEvidence[0]['raw']['Other payments description'] = str_repeat('x', 1024 * 1024);
$db->settlement['evidence_json'] = json_encode($largeEvidence);
$largePayout = $bridge->payout(20);
integrationCheck($largePayout['eligible'] && strlen(json_encode($largePayout)) < 8000
    && $largePayout['settlement']['evidence_hash'] === hash('sha256', $db->settlement['evidence_json']), 'A large source export produces a compact review while retaining exact source identity');
$db->candidateCount = 2;
integrationCheck(strlen(json_encode($bridge->findPayouts(101, 1235, '2026-09-09'))) < 16000, 'Advice buffers compact facts across payout candidates');
$db->candidateCount = 1; $db->settlement['evidence_json'] = $originalEvidence; unset($largeEvidence, $largePayout);
$originalMapping = $db->batch['mapping_json']; $db->batch['mapping_json'] .= ' ';
integrationCheck($bridge->payout(20)['snapshot_hash'] !== $payout['snapshot_hash'], 'Every mapping byte remains bound after compaction');
$db->batch['mapping_json'] = $originalMapping;
$db->supplierEntity = 88; integrationReject(fn()=>$bridge->payout(20), 'KreaEatsInvalidStore'); $db->supplierEntity = 77;
integrationCheck(count($bridge->findPayouts(101, 1235, '2026-09-09')) === 1, 'Exact net advice accepts generic native labels');
integrationCheck(!$bridge->findPayouts(101, 1235, '2026-09-16'), 'Advice rejects dates outside provider window');
integrationReject(fn()=>$bridge->findPayouts(101, 12.35, '2026-09-09'), 'KreaEatsInvalidAmount');
$db->candidateCount = 101; integrationReject(fn()=>$bridge->findPayouts(101, 1235, '2026-09-09'), 'KreaEatsBankCandidatesTruncated'); $db->candidateCount = 1;
$db->sources[] = $db->sources[0]; integrationCheck(!$bridge->payout(20)['eligible'], 'Fragmented source is unavailable'); array_pop($db->sources);
$db->batch['superseded_by'] = '11'; integrationCheck($bridge->payout(20)['reason'] === 'archived', 'Archived export cannot be selected'); $db->batch['superseded_by'] = '0';
$db->settlement['net'] = '1234'; integrationCheck($bridge->payout(20)['reason'] === 'source', 'Stored totals must equal immutable source rows'); $db->settlement['net'] = '1235';
$db->settlement['review_note'] = 'New reviewed facts'; integrationCheck($bridge->payout(20)['snapshot_hash'] !== $payout['snapshot_hash'], 'Review note changes fingerprint'); $db->settlement['review_note'] = '';
$db->links[] = array('rowid'=>'91','kind'=>'fee','active'=>'0','snapshot_json'=>'{}','reason'=>str_repeat('Historical review ', 1000));
$withHistory = $bridge->payout(20);
integrationCheck($withHistory['snapshot_hash'] !== $payout['snapshot_hash'], 'Inactive fee history participates in fingerprint');
integrationCheck(!array_key_exists('snapshot_json', $withHistory['links'][0]) && !array_key_exists('reason', $withHistory['links'][0])
    && $withHistory['links'][0]['snapshot_hash'] === hash('sha256', '{}')
    && $withHistory['links'][0]['reason_hash'] === hash('sha256', $db->links[0]['reason']), 'Retained link payloads use exact digests without duplicating historical text');
$db->links[0]['snapshot_json'] = '{} ';
integrationCheck($bridge->payout(20)['snapshot_hash'] !== $withHistory['snapshot_hash'], 'A removed link snapshot change still invalidates approval');
$db->links[0]['snapshot_json'] = '{}'; $db->links[0]['reason'] .= 'changed';
integrationCheck($bridge->payout(20)['snapshot_hash'] !== $withHistory['snapshot_hash'], 'A removed link reason change still invalidates approval'); $db->links = array();
$db->links[] = array('rowid'=>'92','kind'=>'bank','active'=>'0','snapshot_json'=>'{}');
$removed = $bridge->payout(20);
integrationCheck($removed['reason'] === 'bank_history', 'Removed association cannot be recreated');
$db->begin(); integrationReject(fn()=>$bridge->associate(20, 30, $removed['snapshot_hash']), 'KreaEatsBankPayoutUnavailable'); $db->rollback(); $db->links = array();
foreach (array('kreaeats.read','banque.lire','facture.lire','fournisseur.facture.lire') as $right) {
    $user->deny = $right; integrationReject(fn()=>$bridge->payout(20), 'KreaEatsForbidden');
}
$user->deny = ''; $conf->entity = 43; integrationReject(fn()=>$bridge->payout(20), 'KreaEatsForbidden'); $conf->entity = 42;
$user->socid = 1; integrationReject(fn()=>$bridge->payout(20), 'KreaEatsForbidden'); $user->socid = 0;
foreach (array('kreaeats','banque') as $module) { $disabledIntegrationModule = $module; integrationReject(fn()=>$bridge->payout(20), 'KreaEatsForbidden'); }
$disabledIntegrationModule = ''; $user->statut = 0; integrationReject(fn()=>$bridge->payout(20), 'KreaEatsForbidden'); $user->statut = 1;
integrationReject(fn()=>$bridge->associate(20, 30, $payout['snapshot_hash']), 'KreaEatsBankTransactionRequired');
$unsafe = new UnsafeIntegrationDb(); $unsafe->begin(); $unsafeBridge = new KreaEatsBankIntegration($unsafe, $user, 42);
integrationReject(fn()=>$unsafeBridge->payout(20, true), 'KreaEatsBankTransactionRequired'); $unsafe->rollback();
$db->begin(); $user->deny = 'kreaeats.reconcile'; integrationReject(fn()=>$bridge->associate(20, 30, $payout['snapshot_hash']), 'KreaEatsForbidden'); $user->deny = '';
integrationReject(fn()=>$bridge->associate(20, 30, str_repeat('0', 64)), 'KreaEatsTargetChanged');
$db->target['owner'] = '999'; integrationReject(fn()=>$bridge->associate(20, 30, $payout['snapshot_hash']), 'KreaEatsTargetChanged'); $db->target['owner'] = '101';
$db->target['amount'] = '12.36'; integrationReject(fn()=>$bridge->associate(20, 30, $payout['snapshot_hash']), 'KreaEatsTargetChanged'); $db->target['amount'] = '12.35000000';
integrationCheck($bridge->associate(20, 30, $payout['snapshot_hash']) === 1, 'Reviewed association uses existing service');
integrationCheck($db->transaction_opened === 1 && !in_array('COMMIT', $db->commands, true), 'Nested allocate never commits caller transaction');
integrationCheck(count($db->links) === 1 && $db->links[0]['kind'] === 'bank' && $db->links[0]['amount'] === '1235', 'Only one exact native bank association is created');
integrationReject(fn()=>$bridge->associate(20, 30, $payout['snapshot_hash']), 'KreaEatsTargetChanged');
$db->rollback(); integrationCheck(!$db->links && $db->transaction_opened === 0, 'Outer rollback removes allocation');
$db->auditFailure = true; $db->begin();
integrationReject(fn()=>$bridge->associate(20, 30, $payout['snapshot_hash']), 'KreaEatsDatabaseError');
integrationCheck($db->transaction_opened === 1, 'Failed nested allocation preserves outer ownership');
$db->rollback(); integrationCheck(!$db->links, 'Caller rollback removes allocation after audit failure');
echo "$checks bank integration checks passed.\n";
