<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require_once __DIR__.'/kreaeatsreport.class.php';
require_once __DIR__.'/kreaeatsautomatch.class.php';
require_once __DIR__.'/kreaeatsapproxmatch.class.php';
require_once __DIR__.'/kreaeatsautobank.class.php';
require_once __DIR__.'/kreaeatsprofitability.class.php';
require_once __DIR__.'/kreaeatssaleprofit.class.php';

/** Transactional evidence allocations. Never writes native accounting or bank records. */
class KreaEatsService
{
    private $db;
    private $user;
    private $entity;
    private $uberField = null;
    private $settlementIndex = null;
    private $saleTimeField = null;
    private $matchSourceIndex = null;

    public function __construct($db, $user, $entity)
    {
        $this->db = $db;
        $this->user = $user;
        $this->entity = (int) $entity;
        $this->permit('read');
        // Invoice dashboards require invoice access; bank access is checked per operation.
        foreach (array('sale', 'fee') as $kind) {
            $this->nativePermission($kind);
        }
    }

    private function permit($right)
    {
        if ($this->entity < 1 || !empty($this->user->socid) || !$this->user->hasRight('kreaeats', $right)) {
            throw new RuntimeException('KreaEatsForbidden');
        }
    }

    private function q($sql)
    {
        $result = $this->db->query($sql);
        if (!$result) {
            dol_syslog('KreaEats database operation failed', LOG_ERR);
            throw new RuntimeException('KreaEatsDatabaseError');
        }
        return $result;
    }

    private function str($value)
    {
        return "'".$this->db->escape((string) $value)."'";
    }

    private function rows($sql)
    {
        $result = $this->q($sql);
        $rows = array();
        while ($row = $this->db->fetch_array($result)) {
            $rows[] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
        }
        return $rows;
    }

    private function transaction($operation)
    {
        $this->db->begin();
        try {
            $result = $operation();
            if ($this->db->commit() < 0) {
                throw new RuntimeException('KreaEatsDatabaseError');
            }
            $this->settlementIndex = null;
            return $result;
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function propertyOptions()
    {
        global $conf;
        if (!isModEnabled('dolizsynch')) {
            return array();
        }
        $store = (int) ($conf->global->ZS_API_STORE ?? 0);
        if ($store <= 0) {
            return array();
        }
        require_once DOL_DOCUMENT_ROOT.'/custom/kreaflow/class/zsproductpropertyservice.class.php';
        $service = new ZSProductPropertyService($this->db);
        return array_filter($service->fetchDefinitionsForStore($store), static function ($property) {
            return !empty($property['ativo']) && ($property['tipo_dados'] ?? '') === 'string';
        });
    }

    public function saveUberProperty($id)
    {
        if (empty($this->user->admin) || $id < 0) {
            throw new RuntimeException('KreaEatsForbidden');
        }
        if ($id > 0 && !isset($this->propertyOptions()[$id])) {
            throw new RuntimeException('KreaEatsInvalidProperty');
        }
        require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
        if (dolibarr_set_const($this->db, 'KREAEATS_UBER_PROPERTY_ID', (string) (int) $id, 'chaine', 0, '', $this->entity) <= 0) {
            throw new RuntimeException('KreaEatsDatabaseError');
        }
    }

    /** Native payment methods are shared dictionary entries; the selection belongs to this entity. */
    public function saveUberPaymentMethod($id)
    {
        if (empty($this->user->admin) || $id < 0) { throw new RuntimeException('KreaEatsForbidden'); }
        if ($id > 0 && !$this->rows('SELECT id FROM '.MAIN_DB_PREFIX.'c_paiement WHERE id='.(int) $id.' AND active=1')) {
            throw new RuntimeException('KreaEatsInvalidPaymentMethod');
        }
        require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
        if (dolibarr_set_const($this->db, 'KREAEATS_UBER_PAYMENT_METHOD_ID', (string) (int) $id, 'chaine', 0, '', $this->entity) <= 0) {
            throw new RuntimeException('KreaEatsDatabaseError');
        }
    }

    /** No link means unassociated evidence, not proof that Uber omitted a transaction. */
    public function unmatchedUberSales($id)
    {
        $s = $this->settlement($id);
        $batch = $this->provenance($id);
        if ((int) $batch['superseded_by'] > 0) { return array('state'=>'archived', 'rows'=>array()); }
        if (getDolGlobalInt('KREAEATS_UBER_PAYMENT_METHOD_ID') <= 0) { return array('state'=>'unconfigured', 'rows'=>array()); }
        $period = KreaEatsReport::movementPeriod(json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR), $batch['date_start'], $batch['date_end']);
        $rows = array();
        $filters = array('start'=>$period['date_start'], 'end'=>$period['date_end'], 'unmatched_uber'=>true, 'sort'=>'date', 'direction'=>'asc');
        do {
            $filters['offset'] = count($rows);
            $page = $this->candidates('sale', $this->store($s['fk_store']), '', 0, false, $filters);
            $rows = array_merge($rows, array_slice($page, 0, 50));
        } while (count($page) > 50);
        return array('state'=>'available', 'rows'=>$rows);
    }

    public function stores()
    {
        return $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'kreaeats_store WHERE entity='.$this->entity.' ORDER BY label');
    }

    public function store($id, $lock = false)
    {
        $rows = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'kreaeats_store WHERE entity='.$this->entity.' AND rowid='.(int) $id.($lock ? ' FOR UPDATE' : ''));
        if (!$rows) {
            throw new RuntimeException('KreaEatsNotFound');
        }
        return $rows[0];
    }

    /** Suppliers follow native third-party sharing; invoices and bank entries remain current-entity. */
    public function supplierEntities()
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string) getEntity('societe'))), static function ($id) { return $id > 0; })));
    }

    /** Account::fetch() does not expose entity in Dolibarr 24; validate ownership explicitly. */
    public function receivingAccount($id)
    {
        $this->nativePermission('bank');
        $rows = $this->rows('SELECT rowid,entity,currency_code FROM '.MAIN_DB_PREFIX.'bank_account WHERE rowid='.(int) $id.' AND entity='.$this->entity." AND currency_code='EUR'");
        if (!$rows) {
            throw new RuntimeException('KreaEatsInvalidStore');
        }
        return $rows[0];
    }

    public function addStore($uuid, $label, $accountId, $supplierId)
    {
        global $conf;
        if (empty($this->user->admin) || $conf->currency !== 'EUR' || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $uuid) || !$label || strlen($label) > 128) {
            throw new RuntimeException('KreaEatsInvalidStore');
        }
        require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
        $this->receivingAccount($accountId);
        $supplier = new Societe($this->db);
        if ($supplier->fetch((int) $supplierId) <= 0 || !in_array((int) $supplier->entity, $this->supplierEntities(), true) || !$supplier->fournisseur) {
            throw new RuntimeException('KreaEatsInvalidStore');
        }
        $this->q('INSERT INTO '.MAIN_DB_PREFIX.'kreaeats_store (entity,store_uuid,label,fk_account,fk_supplier,currency_code) VALUES ('.$this->entity.','.$this->str($uuid).','.$this->str($label).','.(int) $accountId.','.(int) $supplierId.",'EUR')");
    }

    public function import($storeId, array $source, array $mapping)
    {
        $this->permit('import');
        $store = $this->store($storeId);
        $meta = $source['meta'];
        if ((int) $meta['entity'] !== $this->entity || $meta['store_id'] !== $store['store_uuid'] || $meta['report_type'] !== 'PAYMENT_DETAILS_REPORT' || $meta['state'] !== 'complete' || !preg_match('/^[a-f0-9]{64}$/D', $source['hash'])) {
            throw new RuntimeException('KreaEatsInvalidReport');
        }
        $start = KreaEatsReport::date($meta['start_date']);
        $end = KreaEatsReport::date($meta['end_date']);
        if ($start > $end) {
            throw new RuntimeException('KreaEatsInvalidDate');
        }
        if (isset($mapping['profile']) && ($mapping['store_uuid'] ?? '') !== $store['store_uuid']) { throw new RuntimeException('KreaEatsInvalidStore'); }
        $groups = KreaEatsReport::normalize($source['columns'], $source['rows'], $mapping);
        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                // Payment exports select financial activity, not original order dates.
                // Late completions and refunds can refer to an earlier order.
                if (!empty($row['order_date']) && ($row['order_date'] > $end || (!isset($mapping['profile']) && $row['order_date'] < $start))) {
                    throw new RuntimeException('KreaEatsReportDateOutsidePeriod');
                }
            }
        }
        if (strlen(json_encode($groups, JSON_THROW_ON_ERROR)) > 12000000) {
            throw new RuntimeException('KreaEatsInvalidReport');
        }
        return $this->transaction(function () use ($storeId, $source, $mapping, $meta, $start, $end, $groups) {
            $this->store($storeId, true); // Serializes overlap checks and imports for this restaurant.
            $existing = $this->rows('SELECT rowid,source_hash,mapping_json,superseded_by FROM '.MAIN_DB_PREFIX.'kreaeats_batch WHERE entity='.$this->entity.' AND report_id='.$this->str($meta['id']).' AND section_id='.$this->str($source['section']));
            if ($existing) {
                if ((int) $existing[0]['superseded_by']) { throw new RuntimeException('KreaEatsArchivedReport'); }
                if ($existing[0]['source_hash'] !== $source['hash'] || json_decode($existing[0]['mapping_json'], true) !== $mapping) {
                    throw new RuntimeException('KreaEatsReportChanged');
                }
                return (int) $existing[0]['rowid'];
            }
            $overlap = $this->rows('SELECT rowid,date_start,date_end FROM '.MAIN_DB_PREFIX.'kreaeats_batch WHERE superseded_by=0 AND entity='.$this->entity.' AND fk_store='.(int) $storeId.' AND date_start<='.$this->str($end).' AND date_end>='.$this->str($start).' FOR UPDATE');
            foreach ($overlap as $old) {
                // A newer complete export can replace an unreviewed, fully covered period.
                // Keep the previous evidence; never silently replace a user's matches.
                if (!isset($mapping['profile']) || $old['date_start'] < $start || $old['date_end'] > $end) {
                    throw new RuntimeException('KreaEatsOverlappingReport');
                }
                $links = $this->rows('SELECT l.rowid FROM '.MAIN_DB_PREFIX.'kreaeats_link l JOIN '.MAIN_DB_PREFIX.'kreaeats_settlement s ON s.rowid=l.fk_settlement AND s.entity=l.entity WHERE l.entity='.$this->entity.' AND s.fk_batch='.(int) $old['rowid'].' AND l.active=1 FOR UPDATE');
                $notes = $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaeats_settlement WHERE entity='.$this->entity.' AND fk_batch='.(int) $old['rowid']." AND COALESCE(review_note,'')<>'' FOR UPDATE");
                $disputes = $this->rows('SELECT d.rowid FROM '.MAIN_DB_PREFIX.'kreaeats_dispute d JOIN '.MAIN_DB_PREFIX.'kreaeats_settlement s ON s.rowid=d.fk_settlement AND s.entity=d.entity WHERE d.entity='.$this->entity.' AND s.fk_batch='.(int) $old['rowid'].' LIMIT 1 FOR UPDATE');
                if ($links || $notes || $disputes) { throw new RuntimeException('KreaEatsReviewedPeriod'); }
            }
            $oldIds = array_map('intval', array_column($overlap, 'rowid'));
            foreach ($groups as $group) {
                if ($group['payout_ref'] === '') { continue; }
                $fragments = $this->rows('SELECT s.rowid,s.evidence_json,s.review_note FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE b.superseded_by=0 AND s.entity='.$this->entity.' AND s.fk_store='.(int) $storeId.($oldIds ? ' AND s.fk_batch NOT IN ('.implode(',', $oldIds).')' : '').' AND s.payout_ref='.$this->str($group['payout_ref']).' FOR UPDATE');
                foreach ($fragments as $fragment) {
                    // Disjoint exports may split one payout. Keep both source batches
                    // and original sale links; never change a reviewed/settled payout.
                    if (!isset($mapping['profile']) || !empty($fragment['review_note'])
                        || $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaeats_dispute WHERE entity='.$this->entity.' AND fk_settlement='.(int) $fragment['rowid'].' LIMIT 1 FOR UPDATE')
                        || $this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND fk_settlement='.(int) $fragment['rowid']." AND kind IN ('fee','bank') FOR UPDATE")) {
                        throw new RuntimeException('KreaEatsPayoutAlreadyImported');
                    }
                    KreaEatsPayment::assertContinuation($group['rows'], json_decode($fragment['evidence_json'], true, 512, JSON_THROW_ON_ERROR));
                }
            }
            $table = MAIN_DB_PREFIX.'kreaeats_batch';
            $this->q('INSERT INTO '.$table.' (entity,fk_store,report_id,section_id,source_hash,date_start,date_end,mapping_json,fk_user_author,datec) VALUES ('.$this->entity.','.(int) $storeId.','.$this->str($meta['id']).','.$this->str($source['section']).','.$this->str($source['hash']).','.$this->str($start).','.$this->str($end).','.$this->str(json_encode($mapping, JSON_THROW_ON_ERROR)).','.(int) $this->user->id.',CURRENT_TIMESTAMP)');
            $batch = (int) $this->db->last_insert_id($table);
            foreach ($oldIds as $oldId) {
                $this->q('UPDATE '.MAIN_DB_PREFIX.'kreaeats_batch SET superseded_by='.$batch.' WHERE entity='.$this->entity.' AND rowid='.$oldId);
                foreach ($this->rows('SELECT rowid FROM '.MAIN_DB_PREFIX.'kreaeats_settlement WHERE entity='.$this->entity.' AND fk_batch='.$oldId) as $oldSettlement) {
                    $this->audit($oldSettlement['rowid'], 'superseded', 'Replaced by complete report batch '.$batch.'; original evidence retained.');
                }
            }
            foreach ($groups as $group) {
                $this->q('INSERT INTO '.MAIN_DB_PREFIX.'kreaeats_settlement (entity,fk_batch,fk_store,payout_ref,gross,fees,adjustments,net,evidence_json) VALUES ('.$this->entity.','.$batch.','.(int) $storeId.','.$this->str($group['payout_ref']).','.$group['gross'].','.$group['fees'].','.$group['adjustments'].','.$group['net'].','.$this->str(json_encode($group['rows'], JSON_THROW_ON_ERROR)).')');
            }
            return $batch;
        });
    }

    /** Imported coverage is scoped to the active company and verified restaurant. */
    public function importCoverage($storeId)
    {
        $this->permit('import');
        $this->store($storeId);
        return $this->rows('SELECT b.rowid,b.date_start,b.date_end,EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s WHERE s.entity=b.entity AND s.fk_batch=b.rowid AND (COALESCE(s.review_note,\'\')<>\'\' OR EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'kreaeats_link l WHERE l.entity=s.entity AND l.fk_settlement=s.rowid AND l.active=1)'
            .' OR EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'kreaeats_dispute d WHERE d.entity=s.entity AND d.fk_settlement=s.rowid))) as protected FROM '.MAIN_DB_PREFIX.'kreaeats_batch b WHERE b.entity='.$this->entity.' AND b.fk_store='.(int) $storeId.' AND b.superseded_by=0 ORDER BY b.date_start,b.rowid');
    }

    public function settlements($storeId = 0, $offset = 0, $start = '', $end = '', $sort = 'date', $direction = 'desc')
    {
        $rows = $this->periodSettlements($storeId, $start, $end);
        $sort = in_array($sort, array('date', 'amount', 'priority'), true) ? $sort : 'date';
        $sign = $direction === 'asc' ? 1 : -1;
        $priorities = array('stale'=>0, 'investigate'=>1, 'review'=>2, 'pending'=>3, 'explained'=>4, 'matched'=>5);
        if ($sort === 'priority') {
            foreach ($rows as &$row) {
                $row['_summary'] = $this->summary($this->settlement($row['rowid']));
                $row['_priority'] = $priorities[$row['_summary']['state']] ?? 2;
            }
            unset($row);
        }
        usort($rows, static function ($a, $b) use ($sort, $sign) {
            $result = $sort === 'amount' ? ((int) $a['net'] <=> (int) $b['net'])
                : ($sort === 'priority' ? ($a['_priority'] <=> $b['_priority']) : strcmp($a['date_end'], $b['date_end']));
            return $sign * $result ?: strcmp($b['date_end'], $a['date_end']) ?: ((int) $b['rowid'] <=> (int) $a['rowid']);
        });
        return array_slice($rows, max(0, (int) $offset), 51);
    }

    /** Share the same movement-period selection between totals and paginated rows. */
    private function periodSettlements($storeId, $start, $end)
    {
        if ($start !== '') { KreaEatsReport::date($start); }
        if ($end !== '') { KreaEatsReport::date($end); }
        if ($start !== '' && $end !== '' && $start > $end) { throw new RuntimeException('KreaEatsInvalidPeriod'); }
        if ($this->settlementIndex === null) {
            $index = array();
            $last = 0;
            while (true) {
                // Buffer one payout's raw evidence, even with a warm matching index.
                $result = $this->q('SELECT s.rowid,s.fk_store,s.payout_ref,s.gross,s.fees,s.adjustments,s.net,s.review_note,s.evidence_json,r.label,b.date_start,b.date_end, (SELECT COALESCE(SUM(l.amount),0) FROM '.MAIN_DB_PREFIX.'kreaeats_link l WHERE l.entity=s.entity AND l.fk_settlement=s.rowid AND l.kind=\'bank\' AND l.active=1) as bank FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_store r ON r.rowid=s.fk_store AND r.entity=s.entity JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE b.superseded_by=0 AND s.entity='.$this->entity.' AND s.rowid>'.$last.' ORDER BY s.rowid ASC LIMIT 1');
                $row = $this->db->fetch_array($result);
                $this->db->free($result);
                if (!$row) { break; }
                $row = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
                $last = (int) $row['rowid'];
                $evidence = json_decode($row['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
                $period = KreaEatsReport::movementPeriod($evidence, $row['date_start'], $row['date_end']);
                $row['_economics'] = KreaEatsProfitability::components($evidence);
                unset($row['evidence_json'], $evidence);
                $index[] = array_replace($row, $period);
            }
            usort($index, static function ($a, $b) {
                return strcmp($b['date_end'], $a['date_end']) ?: ((int) $b['rowid'] <=> (int) $a['rowid']);
            });
            $this->settlementIndex = $index;
        }
        return array_values(array_filter($this->settlementIndex, static function ($row) use ($storeId, $start, $end) {
            return (!$storeId || (int) $row['fk_store'] === (int) $storeId)
                && ($start === '' || $row['date_end'] >= $start) && ($end === '' || $row['date_start'] <= $end);
        }));
    }

    public function batches($storeId = 0)
    {
        return $this->rows('SELECT b.rowid,b.fk_store,b.report_id,b.section_id,b.source_hash,b.date_start,b.date_end,b.datec,b.superseded_by,COUNT(s.rowid) as payouts FROM '.MAIN_DB_PREFIX.'kreaeats_batch b LEFT JOIN '.MAIN_DB_PREFIX.'kreaeats_settlement s ON s.fk_batch=b.rowid AND s.entity=b.entity WHERE b.entity='.$this->entity.($storeId ? ' AND b.fk_store='.(int) $storeId : '').' GROUP BY b.rowid ORDER BY b.rowid DESC');
    }

    public function reportPeriod()
    {
        $rows = $this->rows('SELECT MIN(date_start) as date_start,MAX(date_end) as date_end FROM '.MAIN_DB_PREFIX.'kreaeats_batch WHERE entity='.$this->entity.' AND superseded_by=0');
        return array('date_start'=>$rows[0]['date_start'] ?: date('Y-m-01'), 'date_end'=>$rows[0]['date_end'] ?: date('Y-m-d'));
    }

    /** Native declared/associated Uber invoices, counted once regardless of payment/link count. */
    public function salesAnalytics($start, $end, $metric = 'amount')
    {
        global $conf;
        $this->nativePermission('sale');
        KreaEatsReport::date($start); KreaEatsReport::date($end);
        if ($start > $end) { throw new RuntimeException('KreaEatsInvalidPeriod'); }
        if ($conf->currency !== 'EUR') { throw new RuntimeException('KreaEatsInvalidStore'); }
        $method = getDolGlobalInt('KREAEATS_UBER_PAYMENT_METHOD_ID');
        $where = ' WHERE f.entity='.$this->entity.' AND f.fk_statut IN (1,2) AND f.type=0 AND f.total_ttc>0 AND (f.multicurrency_code IS NULL OR f.multicurrency_code=\'\' OR f.multicurrency_code=\'EUR\') AND f.datef>='.$this->str($start).' AND f.datef<='.$this->str($end);
        if (!$this->user->hasRight('societe','client','voir')) {
            $where .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_commerciaux sc WHERE sc.fk_soc=f.fk_soc AND sc.fk_user='.(int) $this->user->id.')';
        }
        $declared = $method > 0 ? 'f.fk_mode_reglement='.$method.' OR EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'paiement_facture pf JOIN '.MAIN_DB_PREFIX.'paiement p ON p.rowid=pf.fk_paiement WHERE pf.fk_facture=f.rowid AND p.entity=f.entity AND p.fk_paiement='.$method.' AND pf.amount>0) OR ' : '';
        $where .= ' AND ('.$declared."EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."kreaeats_link l JOIN ".MAIN_DB_PREFIX."kreaeats_settlement s ON s.rowid=l.fk_settlement AND s.entity=l.entity JOIN ".MAIN_DB_PREFIX."kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE l.entity=f.entity AND l.kind='sale' AND l.fk_target=f.rowid AND l.active=1 AND b.superseded_by=0))";
        $from = ' FROM '.MAIN_DB_PREFIX.'facture f';
        $totals = $this->rows('SELECT COUNT(*) as invoices,COALESCE(SUM(f.total_ttc),0) as sales'.$from.$where)[0];
        $monthly = strtotime($end) - strtotime($start) > 62 * 86400;
        $date = $monthly ? "DATE_FORMAT(f.datef,'%Y-%m')" : 'f.datef';
        $days = $this->rows('SELECT '.$date.' as date,COUNT(*) as invoices,SUM(f.total_ttc) as sales'.$from.$where.' GROUP BY '.$date.' ORDER BY '.$date);
        foreach ($days as &$day) { $day['sales'] = KreaEatsReport::nativeCents($day['sales']); }
        unset($day);
        $result = array('date_start'=>$start, 'date_end'=>$end, 'invoices'=>(int) $totals['invoices'], 'sales'=>KreaEatsReport::nativeCents($totals['sales']), 'monthly'=>$monthly, 'days'=>$days, 'products'=>array(), 'can_products'=>$this->user->hasRight('produit','lire'), 'metric'=>$metric === 'quantity' ? 'quantity' : 'amount');
        $result['average'] = $result['invoices'] ? (int) round($result['sales'] / $result['invoices']) : null;
        if ($result['can_products']) {
            $entities = array_filter(array_map('intval', explode(',', getEntity('product'))));
            $productFrom = $from.' JOIN '.MAIN_DB_PREFIX.'facturedet d ON d.fk_facture=f.rowid JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid=d.fk_product AND p.entity IN ('.($entities ? implode(',', $entities) : '0').')';
            // Paid lines avoid counting both a menu and its zero-price POS components.
            $products = $this->rows('SELECT p.rowid,p.ref,p.label,SUM(d.qty) as quantity,SUM(d.total_ttc) as amount,COUNT(DISTINCT f.rowid) as invoices'.$productFrom.$where.' AND d.qty>0 AND d.total_ttc>0 AND d.special_code=0 GROUP BY p.rowid,p.ref,p.label ORDER BY '.($result['metric'] === 'quantity' ? 'quantity' : 'amount').' DESC,p.rowid ASC'.$this->db->plimit(10));
            foreach ($products as &$product) { $product['amount'] = KreaEatsReport::nativeCents($product['amount']); }
            unset($product);
            $result['products'] = $products;
        }
        return $result;
    }

    public function dashboard($start, $end)
    {
        $totals = array('gross'=>0, 'fees'=>0, 'net'=>0, 'adjustments'=>0, 'bank'=>0);
        $rows = $this->periodSettlements(0, $start, $end);
        $components = array('marketplace'=>0, 'advertising'=>0, 'details_complete'=>true);
        foreach ($rows as $row) {
            foreach ($totals as $key=>$value) { $totals[$key] += (int) $row[$key]; }
            foreach (array('marketplace','advertising') as $key) { $components[$key] += $row['_economics'][$key]; }
            $components['details_complete'] = $components['details_complete'] && $row['_economics']['details_complete'];
        }
        $totals['payouts'] = count($rows);
        $totals['profitability'] = KreaEatsProfitability::calculate($totals, $components);
        $totals['profitability']['report_period'] = $rows ? array('date_start'=>min(array_column($rows,'date_start')), 'date_end'=>max(array_column($rows,'date_end'))) : null;
        $costs = array('state'=>'available', 'profit'=>0, 'known_cost'=>0, 'calculated'=>0, 'total'=>0, 'sales_ht'=>0, 'rate'=>null, 'missing_products'=>array(), 'partial'=>false, 'matched'=>0, 'payout'=>0);
        foreach ($rows as $row) {
            $s = $this->settlement($row['rowid']);
            $part = $this->saleProfitability($s, json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR), $this->summary($s));
            foreach (array('known_cost','calculated','total','sales_ht','matched','payout') as $key) { $costs[$key] += $part[$key]; }
            foreach ($part['missing_products'] as $key=>$product) {
                if (!isset($costs['missing_products'][$key])) { $costs['missing_products'][$key] = $product; }
                else { $costs['missing_products'][$key]['qty'] += $product['qty']; }
            }
            $costs['partial'] = $costs['partial'] || $part['partial'];
            if ($part['state'] !== 'available') { $costs['state'] = $part['state']; }
            $costs['profit'] = $costs['profit'] !== null && $part['profit'] !== null ? $costs['profit'] + $part['profit'] : null;
        }
        if (!$rows) { $costs['profit'] = null; }
        if ($costs['profit'] !== null && $costs['payout'] > 0) { $costs['rate'] = (int) round($costs['profit'] * 10000 / $costs['payout']); }
        $totals['profitability']['costs'] = $costs;
        return $totals;
    }

    /** Read-only native costs, only for fully matched, unchanged one-order invoices. */
    public function saleProfitability(array $settlement, array $sources, array $summary)
    {
        $result = array('state'=>'available', 'orders'=>array(), 'profit'=>null, 'known_cost'=>0, 'calculated'=>0, 'total'=>0, 'estimated'=>false, 'sales_ht'=>0, 'rate'=>null, 'missing_products'=>array(), 'partial'=>false, 'matched'=>0, 'payout'=>(int) $settlement['net']);
        if (!$this->user->hasRight('produit', 'lire') || !$this->user->hasRight('margins', 'liretous')) {
            $result['state'] = 'forbidden';
            return $result;
        }
        $this->settlement($settlement['rowid']);
        $store = $this->store($settlement['fk_store']);
        $links = array();
        foreach ($this->links($settlement['rowid']) as $link) {
            if ($link['kind'] === 'sale' && (int) $link['source_row'] > 0) { $links[(int) $link['source_row']][] = $link; }
        }
        $productEntities = array_filter(array_map('intval', explode(',', getEntity('product'))));
        $complete = (int) $settlement['gross'] + (int) $settlement['fees'] + (int) $settlement['adjustments'] === (int) $settlement['net'];
        foreach ($sources as $source) {
            $rowId = (int) $source['source_row'];
            if ((int) $source['gross'] === 0 && empty($source['order_ref'])) { continue; }
            $result['total']++;
            $order = array('state'=>'unmatched', 'profit'=>null, 'rate'=>null, 'missing'=>array());
            $group = $links[$rowId] ?? array();
            if ((int) $source['gross'] > 0 && empty($source['difference']) && count($group) === 1) {
                $link = $group[0];
                $status = $summary['link_status'][(int) $link['rowid']] ?? array();
                if (!empty($status['visible']) && empty($status['stale']) && (int) $link['amount'] === (int) $source['gross']) {
                    $invoice = $this->candidates('sale', $store, '', (int) $link['fk_target']);
                    if ($invoice && KreaEatsReport::nativeCents($invoice[0]['amount']) === (int) $source['gross']) {
                        $native = $this->rows('SELECT total_ht FROM '.MAIN_DB_PREFIX.'facture WHERE rowid='.(int) $link['fk_target'].' AND entity='.$this->entity)[0];
                        $lines = $this->rows('SELECT d.qty,d.total_ttc,d.buy_price_ht,d.special_code,d.fk_parent_line,p.rowid as product_id,p.ref as product_ref,p.label as product_label,p.cost_price,p.pmp FROM '.MAIN_DB_PREFIX.'facturedet d JOIN '.MAIN_DB_PREFIX.'facture f ON f.rowid=d.fk_facture LEFT JOIN '.MAIN_DB_PREFIX.'product p ON p.rowid=d.fk_product AND p.entity IN ('.($productEntities ? implode(',', $productEntities) : '0').') WHERE f.entity='.$this->entity.' AND f.rowid='.(int) $link['fk_target']);
                        $order = KreaEatsSaleProfit::order($source, $native, $lines);
                        $result['matched']++;
                        foreach ($order['missing'] as $product) {
                            $key = (int) $product['id'];
                            if (!isset($result['missing_products'][$key])) { $result['missing_products'][$key] = $product; }
                            else { $result['missing_products'][$key]['qty'] += $product['qty']; }
                        }
                        $result['known_cost'] += $order['known_cost'];
                        $result['estimated'] = $result['estimated'] || $order['estimated'];
                    }
                }
            }
            $result['orders'][$rowId] = $order;
            if ($order['profit'] === null || empty($order['complete'])) { $complete = false; }
            if (!empty($order['complete'])) { $result['calculated']++; }
            $result['sales_ht'] += $order['sales_ht'] ?? 0;
        }
        $result['partial'] = !$complete;
        $result['profit'] = $result['payout'] - $result['known_cost'];
        $result['rate'] = $result['payout'] > 0 ? (int) round($result['profit'] * 10000 / $result['payout']) : null;
        return $result;
    }

    public function availableAmount($kind, $targetId, $amount)
    {
        $this->nativePermission($kind);
        $rows = $this->rows('SELECT COALESCE(SUM(amount),0) as used FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND kind='.$this->str($kind).' AND fk_target='.(int) $targetId.' AND active=1');
        return max(0, KreaEatsReport::nativeCents($amount) - (int) $rows[0]['used']);
    }

    public function settlement($id, $lock = false)
    {
        $rows = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'kreaeats_settlement WHERE entity='.$this->entity.' AND rowid='.(int) $id.($lock ? ' FOR UPDATE' : ''));
        if (!$rows) {
            throw new RuntimeException('KreaEatsNotFound');
        }
        return $rows[0];
    }

    private function nativePermission($kind)
    {
        $allowed = ($kind === 'sale' && $this->user->hasRight('facture', 'lire')) || ($kind === 'fee' && $this->user->hasRight('fournisseur', 'facture', 'lire')) || ($kind === 'bank' && $this->user->hasRight('banque', 'lire'));
        if (!$allowed) {
            throw new RuntimeException('KreaEatsForbidden');
        }
    }

    public function usesUberCodes()
    {
        if (!isModEnabled('dolizsynch') || getDolGlobalInt('KREAEATS_UBER_PROPERTY_ID') <= 0) {
            return false;
        }
        if ($this->uberField === null) {
            require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
            $fields = new ExtraFields($this->db);
            if ($fields->fetch_name_optionals_label('facture') < 0) {
                throw new RuntimeException('KreaEatsDatabaseError');
            }
            $this->uberField = isset($fields->attributes['facture']['type']['zs_sale_properties']);
        }
        return $this->uberField;
    }

    public function candidates($kind, array $store, $search = '', $targetId = 0, $lock = false, array $filters = array())
    {
        return $this->findCandidates($kind, $store, $search, $targetId, $lock, $filters, false);
    }

    public function candidateCount($kind, array $store, $search = '', array $filters = array())
    {
        return $this->findCandidates($kind, $store, $search, 0, false, $filters, true);
    }

    private function findCandidates($kind, array $store, $search, $targetId, $lock, array $filters, $countOnly)
    {
        global $conf;
        $this->nativePermission($kind);
        if ((int) $store['entity'] !== $this->entity || $conf->currency !== 'EUR') {
            throw new RuntimeException('KreaEatsInvalidStore');
        }
        $where = '';
        if ($kind === 'bank') {
            $sql = 'SELECT t.rowid,t.label as ref,t.num_chq as external_ref,t.amount as amount,t.dateo as document_date,t.fk_account as owner FROM '.MAIN_DB_PREFIX.'bank t JOIN '.MAIN_DB_PREFIX.'bank_account a ON a.rowid=t.fk_account WHERE a.entity='.$this->entity.' AND a.currency_code='.$this->str($store['currency_code']).' AND a.rowid='.(int) $store['fk_account'].' AND t.amount>0';
            if ($search !== '') {
                $where = ' AND (t.label LIKE '.$this->str('%'.$search.'%').' OR t.num_chq LIKE '.$this->str('%'.$search.'%').')';
            }
        } else {
            $table = $kind === 'sale' ? 'facture' : 'facture_fourn';
            $external = $kind === 'sale' ? 'ref_client' : 'ref_supplier';
            $uberField = $kind === 'sale' && $this->usesUberCodes();
            $sql = 'SELECT t.rowid,t.ref,t.'.$external.' as external_ref,t.total_ttc as amount,t.datef as document_date,t.fk_soc as owner'.($uberField ? ',ef.zs_sale_properties as source_properties' : '').' FROM '.MAIN_DB_PREFIX.$table.' t'.($uberField ? ' LEFT JOIN '.MAIN_DB_PREFIX.'facture_extrafields ef ON ef.fk_object=t.rowid' : '').' WHERE t.entity='.$this->entity.' AND t.fk_statut IN (1,2) AND t.type=0 AND t.total_ttc>0 AND (t.multicurrency_code IS NULL OR t.multicurrency_code=\'\' OR t.multicurrency_code='.$this->str($store['currency_code']).')';
            if ($kind === 'fee') {
                $sql .= ' AND t.fk_soc='.(int) $store['fk_supplier'];
            }
            if ($search !== '') {
                $where = ' AND (t.ref LIKE '.$this->str('%'.$search.'%').' OR t.'.$external.' LIKE '.$this->str('%'.$search.'%').($uberField ? ' OR ef.zs_sale_properties LIKE '.$this->str('%'.$search.'%') : '').')';
            }
            // Respect Dolibarr's salesperson third-party visibility for customer invoices.
            if ($kind === 'sale' && !$this->user->hasRight('societe', 'client', 'voir')) {
                $sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_commerciaux sc WHERE sc.fk_soc=t.fk_soc AND sc.fk_user='.(int) $this->user->id.')';
            }
        }
        if ($kind === 'sale' && !empty($filters['coded_only'])) {
            if (!$uberField) { return $countOnly ? 0 : array(); }
            $where .= " AND ef.zs_sale_properties IS NOT NULL AND ef.zs_sale_properties<>''";
        }
        if ($kind === 'sale' && !empty($filters['unmatched_uber'])) {
            $method = getDolGlobalInt('KREAEATS_UBER_PAYMENT_METHOD_ID');
            if ($method <= 0) { return $countOnly ? 0 : array(); }
            // Payment links inherit invoice ownership; also require the payment's own entity.
            $where .= ' AND (t.fk_mode_reglement='.$method.' OR EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'paiement_facture pf JOIN '.MAIN_DB_PREFIX.'paiement p ON p.rowid=pf.fk_paiement WHERE pf.fk_facture=t.rowid AND p.entity=t.entity AND p.fk_paiement='.$method.' AND pf.amount>0))';
            // Any active association, including a partial/grouped one in another payout,
            // belongs to its existing reconciliation and must not be shown as unassociated.
            $where .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."kreaeats_link l JOIN ".MAIN_DB_PREFIX."kreaeats_settlement s ON s.rowid=l.fk_settlement AND s.entity=l.entity JOIN ".MAIN_DB_PREFIX."kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE l.entity=t.entity AND l.fk_target=t.rowid AND l.kind='sale' AND l.active=1 AND b.superseded_by=0)";
        }
        if ($targetId) {
            $where = ' AND t.rowid='.(int) $targetId;
        }
        $order = 't.rowid DESC';
        $offset = 0;
        if (!$targetId && $filters) {
            $dateColumn = $kind === 'bank' ? 't.dateo' : 't.datef';
            foreach (array('start'=>'>=', 'end'=>'<=') as $key=>$operator) {
                if (!empty($filters[$key])) { $where .= ' AND '.$dateColumn.$operator.$this->str(KreaEatsReport::date($filters[$key])); }
            }
            if (isset($filters['amount'])) {
                $amountColumn = $kind === 'bank' ? 't.amount' : 't.total_ttc';
                $order = 'CASE WHEN '.$amountColumn.'='.$this->str(KreaEatsReport::money((int) $filters['amount'])).' THEN 0 ELSE 1 END,'.$order;
            }
            if ($kind === 'bank' && isset($filters['exact_amount'])) { $where .= ' AND t.amount='.$this->str(KreaEatsReport::money((int) $filters['exact_amount'])); }
            // Only whitelisted expressions enter ORDER BY; sorting precedes pagination.
            $sortColumns = array('ref'=>'t.'.($kind === 'bank' ? 'label' : 'ref'), 'date'=>$dateColumn, 'amount'=>($kind === 'bank' ? 't.amount' : 't.total_ttc'));
            if (isset($sortColumns[$filters['sort'] ?? ''])) {
                $order = $sortColumns[$filters['sort']].(($filters['direction'] ?? '') === 'asc' ? ' ASC' : ' DESC').',t.rowid DESC';
            }
            $offset = max(0, (int) ($filters['offset'] ?? 0));
        }
        if ($countOnly) { return (int) $this->rows('SELECT COUNT(*) as total FROM ('.$sql.$where.') eligible')[0]['total']; }
        // Discovery must not lock invoice ranges or gaps used by other importers.
        // Execution rechecks and locks only its selected target in allocateLocked().
        $rows = $this->rows($sql.$where.' ORDER BY '.$order.$this->db->plimit($filters ? 51 : 50, $offset).($lock && $targetId > 0 ? ' FOR UPDATE' : ''));
        foreach ($rows as &$row) {
            if (array_key_exists('source_properties', $row)) {
                $row['uber_codes'] = KreaEatsReport::selectedCodes($row['source_properties'], getDolGlobalInt('KREAEATS_UBER_PROPERTY_ID'), (int) ($conf->global->ZS_API_STORE ?? 0));
                unset($row['source_properties']);
            }
        }
        unset($row);
        return $rows;
    }

    public function links($id)
    {
        return $this->activeLinks($id, $this->user->hasRight('banque', 'lire'));
    }

    private function activeLinks($id, $includeBank)
    {
        $this->settlement($id);
        return $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND fk_settlement='.(int) $id.' AND active=1'
            .($includeBank ? '' : " AND kind IN ('sale','fee')").' ORDER BY rowid');
    }

    private function linkStatus(array $link, array $store)
    {
        $linkStale = false;
        $visible = false;
        try {
            $current = $this->candidates($link['kind'], $store, '', $link['fk_target']);
            $visible = !empty($current);
            $snapshot = json_decode($link['snapshot_json'], true);
            $matching = $snapshot['_matching'] ?? null;
            unset($snapshot['_matching']);
            if ($matching !== null && ($this->saleTimes(array((int) $link['fk_target']))[$link['fk_target']] ?? '') !== $matching['sale_time']) { $linkStale = true; }
            if (!$current || $snapshot !== $current[0]) {
                $linkStale = true;
            }
        } catch (RuntimeException $e) {
            $linkStale = true;
        }
        return array('visible'=>$visible, 'stale'=>$linkStale);
    }

    /** Recheck just this order's native invoice snapshots, independent of other payout allocations. */
    public function orderSaleLinks(int $settlementId, int $sourceRow): array
    {
        if ($sourceRow < 1) { throw new RuntimeException('KreaEatsNotFound'); }
        $this->nativePermission('sale');
        $store = $this->store($this->settlement($settlementId)['fk_store']);
        $links = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity
            .' AND fk_settlement='.$settlementId.' AND source_row='.$sourceRow." AND kind='sale' AND active=1 ORDER BY rowid");
        foreach ($links as &$link) { $link['_status'] = $this->linkStatus($link, $store); }
        unset($link);
        return $links;
    }

    public function summary(array $settlement)
    {
        $store = $this->store($settlement['fk_store']);
        $allocated = array('sale' => 0, 'fee' => 0, 'bank' => 0);
        $stale = false;
        $linkStatus = array();
        // Keep the stale-evidence guard even when a receipt is hidden from the operator.
        foreach ($this->activeLinks($settlement['rowid'], true) as $link) {
            $allocated[$link['kind']] += (int) $link['amount'];
            $status = $this->linkStatus($link, $store);
            $stale = $stale || $status['stale'];
            $linkStatus[(int) $link['rowid']] = $status;
        }
        return array('allocated' => $allocated, 'state' => KreaEatsReport::status($settlement, $allocated, $stale), 'link_status'=>$linkStatus);
    }

    public function allocate($id, $kind, $targetId, $amount, $reason, $expectedHash, $sourceRow = 0, $requestKey = '')
    {
        $this->permit('reconcile');
        $this->nativePermission($kind);
        if (!preg_match('/^[a-f0-9]{32}$/D', $requestKey) || !in_array($kind, array('sale', 'fee', 'bank'), true) || $amount <= 0 || strlen(trim($reason)) < 5 || strlen($reason) > 1000) {
            throw new RuntimeException('KreaEatsInvalidAllocation');
        }
        return $this->transaction(function () use ($id, $kind, $targetId, $amount, $reason, $expectedHash, $sourceRow, $requestKey) {
            return $this->allocateLocked($id, $kind, $targetId, $amount, $reason, $expectedHash, $sourceRow, $requestKey);
        });
    }

    private function allocateLocked($id, $kind, $targetId, $amount, $reason, $expectedHash, $sourceRow, $requestKey, $matching = null)
    {
        $s = $this->settlement($id, true);
        $batch = $this->rows('SELECT superseded_by FROM '.MAIN_DB_PREFIX.'kreaeats_batch WHERE entity='.$this->entity.' AND rowid='.(int) $s['fk_batch'].' FOR UPDATE');
        if (!$batch || (int) $batch[0]['superseded_by'] > 0) { throw new RuntimeException('KreaEatsArchivedReport'); }
        $existing = $this->rows('SELECT * FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND request_key='.$this->str($requestKey).' FOR UPDATE');
        if ($existing) {
            $old = $existing[0];
            if ((int) $old['fk_settlement'] !== (int) $id || $old['kind'] !== $kind || (int) $old['fk_target'] !== (int) $targetId || (int) $old['amount'] !== (int) $amount || (int) $old['source_row'] !== (int) $sourceRow || $old['reason'] !== $reason || (int) $old['fk_user_author'] !== (int) $this->user->id) {
                throw new RuntimeException('KreaEatsInvalidAllocation');
            }
            return; // Repeated submission never allocates again, even after an unlink.
        }
        $store = $this->store($s['fk_store']);
        $targets = $this->candidates($kind, $store, '', $targetId, true);
        if (!$targets) {
            throw new RuntimeException('KreaEatsNotFound');
        }
        $target = $targets[0];
        if (!hash_equals(hash('sha256', json_encode($target, JSON_THROW_ON_ERROR)), (string) $expectedHash)) {
            throw new RuntimeException('KreaEatsTargetChanged');
        }
        if ($sourceRow) {
            $evidence = json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
            $source = null;
            foreach ($evidence as $row) {
                if ((int) $row['source_row'] === (int) $sourceRow) {
                    $source = $row;
                }
            }
            if ($kind !== 'sale' || !$source || $source['gross'] <= 0 || (!empty($target['uber_codes']) && (KreaEatsAutoMatch::code($source['order_ref']) === '' || !in_array(KreaEatsAutoMatch::code($source['order_ref']), array_map(array('KreaEatsAutoMatch', 'code'), $target['uber_codes']), true)))) {
                throw new RuntimeException('KreaEatsOrderMismatch');
            }
            $rowUsed = $this->rows('SELECT COALESCE(SUM(amount),0) as amount FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND fk_settlement='.(int) $id.' AND source_row='.(int) $sourceRow.' AND active=1 FOR UPDATE');
            if ((int) $rowUsed[0]['amount'] + $amount > $source['gross']) {
                throw new RuntimeException('KreaEatsOverAllocated');
            }
        }
        if ($matching !== null) {
            $currentTime = $this->saleTimes(array((int) $targetId), true)[$targetId] ?? '';
            if ($kind !== 'sale' || $currentTime === '' || $currentTime !== $matching['sale_time']) { throw new RuntimeException('KreaEatsTargetChanged'); }
            $target['_matching'] = $matching;
        }
        $capacity = KreaEatsReport::nativeCents($target['amount']);
        $used = $this->rows('SELECT COALESCE(SUM(amount),0) as amount FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND kind='.$this->str($kind).' AND fk_target='.(int) $targetId.' AND active=1 FOR UPDATE');
        $allocated = $this->rows('SELECT COALESCE(SUM(amount),0) as amount FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND kind='.$this->str($kind).' AND fk_settlement='.(int) $id.' AND active=1 FOR UPDATE');
        $expected = $kind === 'sale' ? (int) $s['gross'] : ($kind === 'fee' ? -(int) $s['fees'] : (int) $s['net']);
        if ($amount + (int) $used[0]['amount'] > $capacity || $amount + (int) $allocated[0]['amount'] > $expected) {
            throw new RuntimeException('KreaEatsOverAllocated');
        }
        $this->q('INSERT INTO '.MAIN_DB_PREFIX.'kreaeats_link (entity,fk_settlement,kind,source_row,request_key,fk_target,amount,snapshot_json,reason,fk_user_author,datec) VALUES ('.$this->entity.','.(int) $id.','.$this->str($kind).','.(int) $sourceRow.','.$this->str($requestKey).','.(int) $targetId.','.(int) $amount.','.$this->str(json_encode($target, JSON_THROW_ON_ERROR)).','.$this->str($reason).','.(int) $this->user->id.',CURRENT_TIMESTAMP)');
        $this->audit($id, 'allocate', $kind.' #'.(int) $targetId.' source row '.(int) $sourceRow.' '.KreaEatsReport::money($amount).' EUR: '.$reason);
    }

    /** Read-only plan; callers may show why a sale still needs review. */
    public function automaticSalesPlan($id, $lock = false)
    {
        $s = $this->settlement($id, $lock);
        $store = $this->store($s['fk_store']);
        $batch = $this->provenance($id);
        if ((int) $batch['superseded_by']) { throw new RuntimeException('KreaEatsArchivedReport'); }
        $evidence = json_decode($s['evidence_json'], true, 32, JSON_THROW_ON_ERROR);
        $period = KreaEatsReport::movementPeriod($evidence, $batch['date_start'], $batch['date_end']);
        $candidates = array();
        $enabled = $this->usesUberCodes();
        $start = date('Y-m-d', strtotime($period['date_start'].' -1 day'));
        $end = date('Y-m-d', strtotime($period['date_end'].' +1 day'));
        for ($offset = 0; ; $offset += 50) {
            $page = $this->candidates('sale', $store, '', 0, false, array('start'=>$start, 'end'=>$end, 'offset'=>$offset));
            $times = $this->saleTimes(array_column(array_slice($page, 0, 50), 'rowid'), false);
            foreach (array_slice($page, 0, 50) as $candidate) {
                $candidate['available'] = $this->availableAmount('sale', $candidate['rowid'], $candidate['amount']);
                $candidate['sale_time'] = $times[$candidate['rowid']] ?? '';
                $candidates[] = $candidate;
            }
            if (count($page) < 51) { break; }
        }
        // Competing Uber orders in any active payout of this company can claim the same native sale.
        require_once __DIR__.'/kreaeatsmatchsources.class.php';
        $this->matchSourceIndex = KreaEatsMatchSources::index($this->db, $this->entity, $this->matchSourceIndex);
        $sourceCounts = $this->matchSourceIndex['counts'][(int) $store['rowid']] ?? array();
        // A 90-minute clock match can cross midnight, but cannot reach an order
        // more than one day outside the invoice candidate date range.
        $competitionStart = date('Y-m-d', strtotime($start.' -1 day'));
        $competitionEnd = date('Y-m-d', strtotime($end.' +1 day'));
        $allRows = array_values(array_filter($this->matchSourceIndex['rows'], static function ($row) use ($competitionStart, $competitionEnd) {
            return $row['order_date'] >= $competitionStart && $row['order_date'] <= $competitionEnd;
        }));
        foreach ($evidence as &$row) { $row['_uid'] = $id.':'.$row['source_row']; }
        unset($row);
        $links = $this->rows('SELECT kind,source_row,amount,active FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND fk_settlement='.(int) $id);
        $strict = KreaEatsAutoMatch::plan($evidence, $candidates, $links, $sourceCounts, $enabled);
        $plan = KreaEatsApproxMatch::plan($evidence, $candidates, $strict, $allRows, $enabled);
        $allocated = 0; $ready = 0;
        foreach ($links as $link) { if ($link['kind'] === 'sale' && (int) $link['active']) { $allocated += (int) $link['amount']; } }
        foreach ($plan as $item) { if ($item['state'] === 'ready') { $ready += $item['amount']; } }
        if ($allocated + $ready > (int) $s['gross']) {
            // Refunds can make individually valid sales exceed the payout cap.
            // Do not choose an arbitrary subset or weaken allocation limits.
            foreach ($plan as &$item) { if ($item['state'] === 'ready') { $item['state'] = 'capacity'; } }
            unset($item);
        }
        return $plan;
    }

    /** Optional original POS clock, never the invoice import/creation timestamp. */
    private function saleTimes(array $ids, $lock = false)
    {
        if (!$ids) { return array(); }
        if ($this->saleTimeField === null) {
            require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
            $fields = new ExtraFields($this->db);
            if ($fields->fetch_name_optionals_label('facture') < 0) { throw new RuntimeException('KreaEatsDatabaseError'); }
            $this->saleTimeField = ($fields->attributes['facture']['type']['invoice_date_time'] ?? '') === 'datetime';
        }
        if (!$this->saleTimeField) { return array(); }
        $rows = $this->rows('SELECT f.rowid,ef.invoice_date_time FROM '.MAIN_DB_PREFIX.'facture f JOIN '.MAIN_DB_PREFIX.'facture_extrafields ef ON ef.fk_object=f.rowid WHERE f.entity='.$this->entity.' AND f.rowid IN ('.implode(',', array_map('intval', $ids)).')'.($lock ? ' FOR UPDATE' : ''));
        return array_column($rows, 'invoice_date_time', 'rowid');
    }

    public function automaticSales($id)
    {
        $this->permit('reconcile');
        return $this->transaction(function () use ($id) {
            $initial = $this->settlement($id);
            $this->store($initial['fk_store'], true);
            $s = $this->settlement($id, true);
            if ($this->summary($s)['state'] === 'stale') { throw new RuntimeException('KreaEatsAutoStale'); }
            $plan = $this->automaticSalesPlan($id, true);
            $matched = 0;
            foreach ($plan as $item) {
                if ($item['state'] !== 'ready') { continue; }
                $target = $item['target'];
                $matching = ($item['method'] ?? '') === 'approximate' ? array('method'=>'date_time_amount_v1', 'sale_time'=>$target['sale_time'], 'score'=>$item['score'], 'seconds'=>$item['seconds']) : null;
                unset($target['available'], $target['sale_time']);
                $reason = $matching ? 'Automatic approximate sale match: exact amount, original POS time within 15 minutes, mutual best match with score lead >=10; score '.$item['score'].', time difference '.$item['seconds'].' seconds.' : 'Automatic sale match: unique configured Uber code, invoice date and exact total.';
                $key = substr(hash('sha256', 'auto-sale-v1|'.$this->entity.'|'.$id.'|'.$item['source_row'].'|'.$target['rowid']), 0, 32);
                $this->allocateLocked($id, 'sale', $target['rowid'], $item['amount'], $reason, hash('sha256', json_encode($target, JSON_THROW_ON_ERROR)), $item['source_row'], $key, $matching);
                $matched++;
            }
            return $matched;
        });
    }

    public function automaticSalesPeriod($start, $end)
    {
        $this->permit('reconcile');
        KreaEatsReport::date($start); KreaEatsReport::date($end);
        $rows = $this->periodSettlements(0, $start, $end);
        return $this->runAutomaticSales($rows);
    }

    /** Called after an import; source import remains valid if automatic matching fails. */
    public function automaticSalesBatch($batchId)
    {
        $result = array('matched'=>0, 'failed'=>0, 'skipped'=>false);
        if (!$this->user->hasRight('kreaeats', 'reconcile')) { $result['skipped'] = true; return $result; }
        $rows = $this->rows('SELECT s.rowid FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE s.entity='.$this->entity.' AND s.fk_batch='.(int) $batchId.' AND b.superseded_by=0 ORDER BY s.rowid');
        return $this->runAutomaticSales($rows);
    }

    private function runAutomaticSales(array $rows)
    {
        $result = array('matched'=>0, 'failed'=>0, 'skipped'=>false);
        foreach ($rows as $row) {
            try { $result['matched'] += $this->automaticSales($row['rowid']); }
            catch (Throwable $e) { $result['failed']++; dol_syslog('KreaEats automatic sales failed for settlement '.(int) $row['rowid'], LOG_WARNING); }
        }
        return $result;
    }

    /** Read-only plan, independent of DoliZSynch sales properties. */
    public function automaticBankPlan($id, $lock = false)
    {
        $this->nativePermission('bank');
        $s = $this->settlement($id, $lock);
        $store = $this->store($s['fk_store']);
        if ((int) $this->provenance($id)['superseded_by']) { throw new RuntimeException('KreaEatsArchivedReport'); }
        $links = $this->rows('SELECT kind,amount,active FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE entity='.$this->entity.' AND fk_settlement='.(int) $id);
        $reference = KreaEatsAutoBank::reference($s['payout_ref']);
        $candidates = array(); $count = 0;
        if ($reference !== '' && KreaEatsAutoBank::window($s)) {
            // Search every occurrence of the full reference, including other dates, to reject duplicates.
            for ($offset = 0; ; $offset += 50) {
                $page = $this->candidates('bank', $store, $reference, 0, $lock, array('offset'=>$offset));
                foreach (array_slice($page, 0, 50) as $candidate) {
                    $candidate['available'] = $this->availableAmount('bank', $candidate['rowid'], $candidate['amount']);
                    $candidates[] = $candidate;
                }
                if (count($page) < 51) { break; }
            }
            // A receiving account may be shared by multiple restaurants in this entity.
            $sources = $this->rows('SELECT s.payout_ref FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity JOIN '.MAIN_DB_PREFIX.'kreaeats_store r ON r.rowid=s.fk_store AND r.entity=s.entity WHERE s.entity='.$this->entity.' AND r.fk_account='.(int) $store['fk_account'].' AND b.superseded_by=0');
            foreach ($sources as $source) { if (KreaEatsAutoBank::reference($source['payout_ref']) === $reference) { $count++; } }
        }
        $plan = KreaEatsAutoBank::plan($s, $candidates, $links, $count);
        if ($this->summary($s)['state'] === 'stale') { $plan = array('state'=>'stale', 'amount'=>(int) $s['net']); }
        return $plan;
    }

    public function automaticBank($id)
    {
        $this->permit('reconcile');
        return $this->transaction(function () use ($id) {
            $initial = $this->settlement($id);
            $this->store($initial['fk_store'], true);
            $plan = $this->automaticBankPlan($id, true);
            if ($plan['state'] === 'stale') { throw new RuntimeException('KreaEatsAutoStale'); }
            if ($plan['state'] !== 'ready') { return 0; }
            $target = $plan['target']; unset($target['available']);
            $reason = 'Automatic bank match: unique full payout reference, exact amount and receipt within seven days of payout.';
            $key = substr(hash('sha256', 'auto-bank-v1|'.$this->entity.'|'.$id.'|'.$target['rowid']), 0, 32);
            $this->allocateLocked($id, 'bank', $target['rowid'], $plan['amount'], $reason, hash('sha256', json_encode($target, JSON_THROW_ON_ERROR)), 0, $key);
            return 1;
        });
    }

    public function automaticBankPeriod($start, $end)
    {
        $this->nativePermission('bank');
        $this->permit('reconcile');
        KreaEatsReport::date($start); KreaEatsReport::date($end);
        return $this->runAutomaticBank($this->periodSettlements(0, $start, $end));
    }

    public function automaticBankBatch($batchId)
    {
        if (!$this->user->hasRight('kreaeats', 'reconcile') || !$this->user->hasRight('banque', 'lire')) {
            return array('matched'=>0, 'failed'=>0, 'skipped'=>true);
        }
        $rows = $this->rows('SELECT s.rowid FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity WHERE s.entity='.$this->entity.' AND s.fk_batch='.(int) $batchId.' AND b.superseded_by=0 ORDER BY s.rowid');
        return $this->runAutomaticBank($rows);
    }

    private function runAutomaticBank(array $rows)
    {
        $result = array('matched'=>0, 'failed'=>0, 'skipped'=>false);
        foreach ($rows as $row) {
            try { $result['matched'] += $this->automaticBank($row['rowid']); }
            catch (Throwable $e) { $result['failed']++; dol_syslog('KreaEats automatic bank matching failed for settlement '.(int) $row['rowid'], LOG_WARNING); }
        }
        return $result;
    }

    /** Supplier invoice association requires full payout identity, exact fee and unique ownership. */
    public function automaticFees($id)
    {
        $this->permit('reconcile');
        return $this->transaction(function () use ($id) {
            $initial = $this->settlement($id);
            $store = $this->store($initial['fk_store'], true);
            $s = $this->settlement($id, true);
            if ((int) $this->provenance($id)['superseded_by']) { throw new RuntimeException('KreaEatsArchivedReport'); }
            if ($this->summary($s)['state'] === 'stale') { throw new RuntimeException('KreaEatsAutoStale'); }
            $amount = -(int) $s['fees'];
            $reference = KreaEatsAutoBank::reference($s['payout_ref']);
            if ($amount <= 0 || $reference === '') { return 0; }
            // Respect removed, partial and existing associations; do not recreate an operator's unlink.
            if ($this->rows("SELECT rowid FROM ".MAIN_DB_PREFIX."kreaeats_link WHERE entity=".$this->entity." AND fk_settlement=".(int) $id." AND kind='fee'")) { return 0; }
            $sources = $this->rows('SELECT s.payout_ref FROM '.MAIN_DB_PREFIX.'kreaeats_settlement s JOIN '.MAIN_DB_PREFIX.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity JOIN '.MAIN_DB_PREFIX.'kreaeats_store r ON r.rowid=s.fk_store AND r.entity=s.entity WHERE s.entity='.$this->entity.' AND r.fk_supplier='.(int) $store['fk_supplier'].' AND b.superseded_by=0');
            $count = 0;
            foreach ($sources as $source) { if (KreaEatsAutoBank::reference($source['payout_ref']) === $reference) { $count++; } }
            if ($count !== 1) { return 0; }
            $matches = array();
            $pattern = '/(?<![A-Z0-9])'.preg_quote($reference, '/').'(?![A-Z0-9])/i';
            for ($offset = 0; ; $offset += 50) {
                $page = $this->candidates('fee', $store, $reference, 0, true, array('offset'=>$offset));
                foreach (array_slice($page, 0, 50) as $candidate) {
                    if (preg_match($pattern, $candidate['ref']) || preg_match($pattern, (string) $candidate['external_ref'])) { $matches[] = $candidate; }
                }
                if (count($page) < 51) { break; }
            }
            if (count($matches) !== 1) { return 0; }
            $target = $matches[0];
            if (KreaEatsReport::nativeCents($target['amount']) !== $amount || $this->availableAmount('fee', $target['rowid'], $target['amount']) !== $amount) { return 0; }
            $reason = 'Automatic supplier invoice match: unique full payout reference and exact fee total including VAT.';
            $key = substr(hash('sha256', 'auto-fee-v1|'.$this->entity.'|'.$id.'|'.$target['rowid']), 0, 32);
            $this->allocateLocked($id, 'fee', $target['rowid'], $amount, $reason, hash('sha256', json_encode($target, JSON_THROW_ON_ERROR)), 0, $key);
            return 1;
        });
    }

    public function automaticFeesPeriod($start, $end)
    {
        $this->permit('reconcile');
        KreaEatsReport::date($start); KreaEatsReport::date($end);
        $result = array('matched'=>0, 'failed'=>0, 'skipped'=>false);
        foreach ($this->periodSettlements(0, $start, $end) as $row) {
            try { $result['matched'] += $this->automaticFees($row['rowid']); }
            catch (Throwable $e) { $result['failed']++; dol_syslog('KreaEats automatic fee matching failed for settlement '.(int) $row['rowid'], LOG_WARNING); }
        }
        return $result;
    }

    private function audit($id, $event, $detail)
    {
        $this->q('INSERT INTO '.MAIN_DB_PREFIX.'kreaeats_audit (entity,fk_settlement,fk_user_author,event,detail,datec) VALUES ('.$this->entity.','.(int) $id.','.(int) $this->user->id.','.$this->str($event).','.$this->str($detail).',CURRENT_TIMESTAMP)');
    }

    public function review($id, $note)
    {
        $this->permit('reconcile');
        if (strlen(trim($note)) < 5 || strlen($note) > 2000) {
            throw new RuntimeException('KreaEatsInvalidAllocation');
        }
        $this->transaction(function () use ($id, $note) {
            $this->settlement($id, true);
            $this->q('UPDATE '.MAIN_DB_PREFIX.'kreaeats_settlement SET review_note='.$this->str($note).' WHERE rowid='.(int) $id.' AND entity='.$this->entity);
            $this->audit($id, 'explanation', $note);
        });
    }

    public function unlink($id, $linkId, $reason)
    {
        $this->permit('reconcile');
        if (strlen(trim($reason)) < 5 || strlen($reason) > 1000) {
            throw new RuntimeException('KreaEatsInvalidAllocation');
        }
        $this->transaction(function () use ($id, $linkId, $reason) {
            $this->settlement($id, true);
            $links = $this->rows('SELECT kind FROM '.MAIN_DB_PREFIX.'kreaeats_link WHERE rowid='.(int) $linkId.' AND fk_settlement='.(int) $id.' AND entity='.$this->entity.' AND active=1 FOR UPDATE');
            if (!$links) { throw new RuntimeException('KreaEatsNotFound'); }
            $this->nativePermission($links[0]['kind']);
            $this->q('UPDATE '.MAIN_DB_PREFIX.'kreaeats_link SET active=0 WHERE rowid='.(int) $linkId.' AND fk_settlement='.(int) $id.' AND entity='.$this->entity.' AND active=1');
            $this->audit($id, 'unlink', '#'.(int) $linkId.': '.$reason);
        });
    }

    public function history($id)
    {
        $this->settlement($id);
        $sql = 'SELECT a.event,a.detail,a.datec,a.fk_user_author FROM '.MAIN_DB_PREFIX.'kreaeats_audit a'
            .' WHERE a.entity='.$this->entity.' AND a.fk_settlement='.(int) $id;
        if (!$this->user->hasRight('banque', 'lire')) {
            // Legacy allocation events start with the kind. Unlinks reference the retained link ID.
            $sql .= " AND (a.event<>'allocate' OR a.detail LIKE 'sale #%' OR a.detail LIKE 'fee #%')"
                ." AND (a.event<>'unlink' OR EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."kreaeats_link l"
                ." WHERE l.entity=a.entity AND l.fk_settlement=a.fk_settlement AND l.kind IN ('sale','fee')"
                ." AND a.detail LIKE CONCAT('#',l.rowid,':%')))";
        }
        return $this->rows($sql.' ORDER BY a.rowid DESC'.$this->db->plimit(100));
    }

    public function provenance($id)
    {
        $s = $this->settlement($id);
        $rows = $this->rows('SELECT report_id,section_id,source_hash,date_start,date_end,mapping_json,fk_user_author,datec,superseded_by FROM '.MAIN_DB_PREFIX.'kreaeats_batch WHERE entity='.$this->entity.' AND rowid='.(int) $s['fk_batch']);
        if (!$rows) {
            throw new RuntimeException('KreaEatsNotFound');
        }
        return $rows[0];
    }
}
