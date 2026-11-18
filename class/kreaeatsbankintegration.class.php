<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
require_once __DIR__.'/kreaeatsservice.class.php';
require_once __DIR__.'/kreaeatspayment.class.php';

/** Reviewed bank integration; native financial execution remains with the caller. */
class KreaEatsBankIntegration
{
    private $db;
    private $user;
    private $entity;
    private $service;

    public function __construct($db, $user, $entity)
    {
        $this->db = $db;
        $this->user = $user;
        $this->entity = (int) $entity;
        $this->permit();
        $this->service = new KreaEatsService($db, $user, $this->entity);
    }

    private function permit($write = false)
    {
        global $conf;
        if ($this->entity < 1 || (int) $conf->entity !== $this->entity || $conf->currency !== 'EUR'
            || !isModEnabled('kreaeats') || !isModEnabled('banque') || empty($this->user->statut)
            || !empty($this->user->socid) || !$this->user->hasRight('kreaeats', 'read')
            || ($write && !$this->user->hasRight('kreaeats', 'reconcile'))
            || !$this->user->hasRight('banque', 'lire') || !$this->user->hasRight('facture', 'lire')
            || !$this->user->hasRight('fournisseur', 'facture', 'lire')) {
            throw new RuntimeException('KreaEatsForbidden');
        }
    }

    private function rows($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) { throw new RuntimeException('KreaEatsDatabaseError'); }
        $rows = array();
        while ($row = $this->db->fetch_array($result)) {
            $rows[] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
        }
        return $rows;
    }

    /** Current-company mappings only; there is no schema installation on reads. */
    public function stores()
    {
        $this->permit();
        return $this->service->stores();
    }

    /** Exact receiver/net/date advice; ambiguity is left for the caller's manual review. */
    public function findPayouts($receivingAccountId, $netCents, $bookingDate)
    {
        $this->permit();
        if (!is_int($netCents) || $netCents <= 0 || $netCents > 999999999999) {
            throw new RuntimeException('KreaEatsInvalidAmount');
        }
        KreaEatsReport::date($bookingDate);
        $this->service->receivingAccount($receivingAccountId);
        $p = MAIN_DB_PREFIX;
        $rows = $this->rows('SELECT s.rowid FROM '.$p.'kreaeats_settlement s'
            .' JOIN '.$p.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity AND b.fk_store=s.fk_store'
            .' JOIN '.$p.'kreaeats_store r ON r.rowid=s.fk_store AND r.entity=s.entity'
            .' WHERE s.entity='.$this->entity.' AND b.superseded_by=0 AND r.fk_account='.(int) $receivingAccountId
            ." AND r.currency_code='EUR' AND s.net=".$netCents.' ORDER BY s.rowid'.$this->db->plimit(101));
        if (count($rows) > 100) { throw new RuntimeException('KreaEatsBankCandidatesTruncated'); }
        $found = array();
        foreach ($rows as $row) {
            $payout = $this->payout((int) $row['rowid']);
            if ($payout['eligible'] && $bookingDate >= $payout['window']['start'] && $bookingDate <= $payout['window']['end']) {
                $found[] = $payout;
            }
        }
        return $found;
    }

    /** All retained links, source provenance and review facts participate in the hash. */
    public function payout($settlementId, $lock = false)
    {
        $this->permit();
        if ($lock) { $this->assertOuterTransaction(); }
        $initial = $this->service->settlement($settlementId);
        // Imports and KreaEats automatic associations take the store before the payout.
        $store = $this->service->store($initial['fk_store'], $lock);
        unset($initial);
        $this->service->receivingAccount($store['fk_account']);
        $settlement = $this->service->settlement($settlementId, $lock);
        if ((int) $settlement['fk_store'] !== (int) $store['rowid']) { throw new RuntimeException('KreaEatsTargetChanged'); }
        $suffix = $lock ? ' FOR UPDATE' : '';
        $p = MAIN_DB_PREFIX;
        // Third parties may be shared; neither invoices nor bank accounts inherit that sharing.
        $supplierEntities = $this->service->supplierEntities();
        if (!$supplierEntities) { throw new RuntimeException('KreaEatsInvalidStore'); }
        $suppliers = $this->rows('SELECT rowid,entity FROM '.$p.'societe WHERE rowid='.(int) $store['fk_supplier']
            .' AND fournisseur=1 AND entity IN ('.implode(',', $supplierEntities).')'.$suffix);
        if (!$suppliers) { throw new RuntimeException('KreaEatsInvalidStore'); }
        $batch = $this->rows('SELECT * FROM '.$p.'kreaeats_batch WHERE entity='.$this->entity
            .' AND rowid='.(int) $settlement['fk_batch'].' AND fk_store='.(int) $store['rowid'].$suffix);
        if (!$batch) { throw new RuntimeException('KreaEatsNotFound'); }
        $links = $this->rows('SELECT * FROM '.$p.'kreaeats_link WHERE entity='.$this->entity
            .' AND fk_settlement='.(int) $settlementId.' ORDER BY rowid'.$this->db->plimit(20001).$suffix);
        if (count($links) > 20000) { throw new RuntimeException('KreaEatsBankCandidatesTruncated'); }
        $reference = KreaEatsAutoBank::reference($settlement['payout_ref']);
        $sources = $this->rows('SELECT s.rowid,s.fk_store,s.fk_batch,b.source_hash FROM '.$p.'kreaeats_settlement s'
            .' JOIN '.$p.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity AND b.fk_store=s.fk_store'
            .' JOIN '.$p.'kreaeats_store r ON r.rowid=s.fk_store AND r.entity=s.entity'
            .' WHERE s.entity='.$this->entity.' AND b.superseded_by=0 AND r.fk_account='.(int) $store['fk_account']
            ." AND UPPER(TRIM(s.payout_ref))='".$this->db->escape($reference)."' ORDER BY s.rowid".$this->db->plimit(101).$suffix);
        $summary = $this->service->summary($settlement);
        $window = KreaEatsAutoBank::window($settlement);
        $reason = '';
        if ((int) $batch[0]['superseded_by']) { $reason = 'archived'; }
        elseif ($store['currency_code'] !== 'EUR' || !$this->sourceValid($settlement, $store, $batch[0])) { $reason = 'source'; }
        elseif ($reference === '' || (int) $settlement['net'] <= 0) { $reason = 'pending'; }
        elseif (!$window) { $reason = 'date'; }
        elseif (count($sources) !== 1 || (int) $sources[0]['rowid'] !== (int) $settlementId) { $reason = 'duplicate'; }
        elseif ($summary['state'] === 'stale') { $reason = 'stale'; }
        foreach ($links as $link) {
            if ($link['kind'] === 'bank') { $reason = 'bank_history'; break; }
        }
        // Reviews may be retained in a session. Keep the provider's large raw export
        // in storage and bind its exact bytes instead of copying it per candidate.
        $settlement = $this->digestFields($settlement, array('evidence_json'=>'evidence_hash'));
        $batch[0] = $this->digestFields($batch[0], array('mapping_json'=>'mapping_hash'));
        foreach ($links as &$link) {
            $link = $this->digestFields($link, array('snapshot_json'=>'snapshot_hash', 'reason'=>'reason_hash'));
        }
        unset($link);
        $snapshot = array('settlement'=>$settlement, 'store'=>$store, 'supplier'=>$suppliers[0], 'batch'=>$batch[0], 'links'=>$links,
            'summary'=>$summary, 'window'=>$window, 'sources'=>$sources, 'source_count'=>count($sources),
            'eligible'=>$reason === '', 'reason'=>$reason);
        $snapshot['snapshot_hash'] = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
        return $snapshot;
    }

    /** Required text columns retain byte-exact change detection without their payload. */
    private function digestFields(array $row, array $fields)
    {
        foreach ($fields as $field=>$digest) {
            if (!array_key_exists($field, $row)) { continue; }
            if (!is_string($row[$field])) { throw new RuntimeException('KreaEatsBankPayoutUnavailable'); }
            $row[$digest] = hash('sha256', $row[$field]);
            unset($row[$field]);
        }
        return $row;
    }

    private function sourceValid(array $settlement, array $store, array $batch)
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $batch['source_hash'])) { return false; }
        $mapping = json_decode($batch['mapping_json'], true, 32, JSON_THROW_ON_ERROR);
        if (($mapping['profile'] ?? '') !== KreaEatsPayment::PROFILE || ($mapping['store_uuid'] ?? '') !== $store['store_uuid']) { return false; }
        $evidence = json_decode($settlement['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
        if (!$evidence || count($evidence) > 10000) { return false; }
        $sums = array('gross'=>0, 'fees'=>0, 'adjustments'=>0, 'net'=>0);
        $positions = array();
        foreach ($evidence as $row) {
            if (($row['profile'] ?? '') !== KreaEatsPayment::PROFILE || !isset($row['raw']) || !is_array($row['raw'])
                || !is_int($row['source_row'] ?? null) || $row['source_row'] < 1 || $row['source_row'] > 10000
                || isset($positions[$row['source_row']])) { return false; }
            if (($row['raw']['Store UUID'] ?? '') !== $store['store_uuid']
                || trim($row['raw']['Payout reference ID'] ?? '') !== $settlement['payout_ref']) { return false; }
            $positions[$row['source_row']] = true;
            foreach ($sums as $field=>$unused) {
                if (!is_int($row[$field] ?? null) || abs($row[$field]) > 999999999999) { return false; }
                $sums[$field] += $row[$field];
            }
        }
        foreach ($sums as $field=>$sum) {
            if (!preg_match('/^-?[0-9]{1,12}$/D', (string) $settlement[$field]) || $sum !== (int) $settlement[$field]) { return false; }
        }
        return true;
    }

    /**
     * The caller authenticates the displayed native transfer/selection and owns rollback.
     * An exception MUST abort the outer transaction, including after a nested allocation failure.
     * Prior active or inactive bank history is deliberately never recreated on retry.
     */
    public function associate($settlementId, $nativeBankId, $expectedSnapshotHash)
    {
        $this->permit(true);
        if ((int) $nativeBankId < 1) { throw new RuntimeException('KreaEatsNotFound'); }
        $depth = $this->assertOuterTransaction();
        $payout = $this->payout($settlementId, true);
        if (!preg_match('/^[a-f0-9]{64}$/D', (string) $expectedSnapshotHash)
            || !hash_equals($payout['snapshot_hash'], $expectedSnapshotHash)) { throw new RuntimeException('KreaEatsTargetChanged'); }
        if (!$payout['eligible']) { throw new RuntimeException('KreaEatsBankPayoutUnavailable'); }
        $targets = $this->service->candidates('bank', $payout['store'], '', $nativeBankId, true);
        if (count($targets) !== 1) { throw new RuntimeException('KreaEatsNotFound'); }
        $target = $targets[0];
        $date = substr($target['document_date'], 0, 10);
        if ((int) $target['owner'] !== (int) $payout['store']['fk_account']
            || KreaEatsReport::nativeCents($target['amount']) !== (int) $payout['settlement']['net']
            || $date < $payout['window']['start'] || $date > $payout['window']['end']
            || $this->service->availableAmount('bank', $nativeBankId, $target['amount']) !== (int) $payout['settlement']['net']) {
            throw new RuntimeException('KreaEatsTargetChanged');
        }
        $key = substr(hash('sha256', 'kreabank-bank-v1|'.$this->entity.'|'.(int) $settlementId.'|'.(int) $nativeBankId), 0, 32);
        $reason = 'KreaBank reviewed payout '.$payout['settlement']['payout_ref'].'; snapshot '.$expectedSnapshotHash;
        $this->service->allocate($settlementId, 'bank', $nativeBankId, (int) $payout['settlement']['net'], $reason,
            hash('sha256', json_encode($target, JSON_THROW_ON_ERROR)), 0, $key);
        if ((int) $this->db->transaction_opened !== $depth) { throw new RuntimeException('KreaEatsBankTransactionRequired'); }
        foreach ($this->service->links($settlementId) as $link) {
            if ($link['request_key'] === $key) { return (int) $link['rowid']; }
        }
        throw new RuntimeException('KreaEatsDatabaseError');
    }

    private function assertOuterTransaction()
    {
        if (!($this->db instanceof DoliDB) || (int) $this->db->transaction_opened < 1) {
            throw new RuntimeException('KreaEatsBankTransactionRequired');
        }
        foreach (array('begin', 'commit', 'rollback') as $method) {
            if ((new ReflectionMethod($this->db, $method))->getDeclaringClass()->getName() !== 'DoliDB') {
                throw new RuntimeException('KreaEatsBankTransactionRequired');
            }
        }
        return (int) $this->db->transaction_opened;
    }
}
