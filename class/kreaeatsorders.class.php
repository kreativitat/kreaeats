<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
require_once __DIR__.'/kreaeatsservice.class.php';
require_once __DIR__.'/kreaeatspayment.class.php';
require_once __DIR__.'/kreaeatsdispute.class.php';

/** Owned payment movements. Raw report rows and connector configuration never leave this boundary. */
final class KreaEatsOrders
{
    private KreaEatsService $service;

    public function __construct(private $db, private $user, private int $entity)
    {
        global $conf;
        if ($entity <= 0 || (int) $conf->entity !== $entity || $conf->currency !== 'EUR'
            || !isModEnabled('kreaeats') || empty($user->statut) || empty($user->id) || !empty($user->socid)) {
            throw new RuntimeException('KreaEatsForbidden');
        }
        $this->service = new KreaEatsService($db, $user, $entity);
    }

    private function query(string $sql)
    {
        $result = $this->db->query($sql);
        if (!$result) { throw new RuntimeException('KreaEatsDatabaseError'); }
        return $result;
    }

    private function quote(?string $value): string
    {
        return $value === null ? 'NULL' : "'".$this->db->escape($value)."'";
    }

    private function transaction(callable $operation): array
    {
        if ($this->db->begin() <= 0) { throw new RuntimeException('KreaEatsDatabaseError'); }
        try {
            $result = $operation();
            if ($this->db->commit() <= 0) { throw new RuntimeException('KreaEatsDatabaseError'); }
            return $result;
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private static function identity(string $id): array
    {
        if (!preg_match('/^([1-9][0-9]{0,9}):([1-9][0-9]{0,4})$/D', $id, $parts)
            || $parts[1] > 2147483647 || $parts[2] > 10000) {
            throw new InvalidArgumentException();
        }
        return array((int) $parts[1], (int) $parts[2]);
    }

    /** Fetch only one settlement's JSON at a time, even for an unbounded history. */
    private function movements(string $where = '', bool $lock = false): Generator
    {
        $p = MAIN_DB_PREFIX;
        $sql = 'SELECT s.rowid,s.evidence_json,s.fk_store,r.store_uuid,r.label,b.date_start,b.date_end,b.source_hash'
            .' FROM '.$p.'kreaeats_settlement s JOIN '.$p.'kreaeats_batch b ON b.rowid=s.fk_batch AND b.entity=s.entity AND b.fk_store=s.fk_store'
            .' JOIN '.$p.'kreaeats_store r ON r.rowid=s.fk_store AND r.entity=s.entity'
            ." WHERE s.entity=".$this->entity." AND r.currency_code='EUR' AND b.superseded_by=0".$where;
        $cursor = '';
        while (true) {
            $result = $this->query($sql.$cursor.' ORDER BY s.rowid DESC LIMIT 1'.($lock ? ' FOR UPDATE' : ''));
            $s = $this->db->fetch_object($result);
            $this->db->free($result);
            if (!$s) { break; }
            $cursor = ' AND s.rowid<'.(int) $s->rowid;
            $rows = json_decode($s->evidence_json, true, 32, JSON_THROW_ON_ERROR);
            unset($s->evidence_json);
            $seen = array();
            foreach ($rows as $row) {
                $source = $row['source_row'];
                if (!is_int($source) || $source < 1 || $source > 10000 || isset($seen[$source])) {
                    throw new RuntimeException('KreaEatsInvalidReport');
                }
                $seen[$source] = true;
                $raw = array();
                if (($row['profile'] ?? '') === KreaEatsPayment::PROFILE) {
                    foreach ($row['raw'] as $name=>$value) { $raw[trim($name)] = trim($value); }
                    if (($raw['Store UUID'] ?? '') !== $s->store_uuid) { throw new RuntimeException('KreaEatsInvalidStore'); }
                }
                unset($row['raw']);
                $status = $raw['Order Status'] ?? '';
                $chargeback = $row['components']['Chargeback Amount (incl. VAT)'] ?? 0;
                $refund = $row['gross'] < 0 || $chargeback !== 0 || strcasecmp($status, 'Refund') === 0;
                $order = $row['order_ref'];
                $workflow = $row['workflow_id'] ?? '';
                $date = $row['order_date'] ?? '';
                $sale = ($order !== '' || $workflow !== '') && strcasecmp($status, 'Refund') !== 0
                    && ($row['gross'] > 0 || (!$refund && $row['gross'] === 0 && !$row['adjustments'] && empty($row['components']['Price Adjustments (incl. VAT)'])));
                // A short display code alone can be reused. Require a workflow or an exact order date.
                $key = ($workflow !== '' || ($order !== '' && $date !== ''))
                    ? json_encode(array($s->fk_store, $workflow, $workflow === '' ? array($order, $date) : null), JSON_THROW_ON_ERROR) : null;
                $id = $s->rowid.':'.$source;
                yield $id => array(
                    'id'=>$id, 'batch'=>$s, 'row'=>$row, 'key'=>$key, 'sale'=>$sale, 'refund'=>$refund,
                    'amount'=>$chargeback ?: ($row['gross'] < 0 ? $row['gross'] : 0),
                    'status'=>$status, 'description'=>$raw['Other payments description'] ?? '',
                );
            }
            unset($rows);
        }
    }

    private function movement(string $id, bool $lock = false): array
    {
        [$settlement] = self::identity($id);
        if ($lock) {
            // Same lock order as report replacement. Recheck active ownership after obtaining the lock.
            $initial = $this->service->settlement($settlement);
            $this->service->store($initial['fk_store'], true);
            unset($initial);
        }
        foreach ($this->movements(' AND s.rowid='.$settlement, $lock) as $key=>$event) {
            if ($id === $key) { return $event; }
        }
        throw new RuntimeException('KreaEatsNotFound');
    }

    /** Short status index only. Operator notes and provider IDs are read on exact detail requests. */
    private function statuses(): array
    {
        $result = $this->query('SELECT fk_settlement,source_row,dispute_status FROM '.MAIN_DB_PREFIX
            .'kreaeats_dispute WHERE entity='.$this->entity.' ORDER BY rowid');
        $statuses = array();
        while ($row = $this->db->fetch_object($result)) {
            $statuses[$row->fk_settlement.':'.$row->source_row] = $row->dispute_status;
        }
        return $statuses;
    }

    private static function priority(array $refunds, array $statuses): string
    {
        $values = array();
        foreach ($refunds as $id=>$amount) { $values[] = $statuses[$id] ?? 'none'; }
        foreach (KreaEatsDispute::STATES as $status) {
            if (in_array($status, $values, true)) { return $status; }
        }
        return 'none';
    }

    private function project(array $event, string $kind, array $refunds, array $statuses, bool $detail = false): array
    {
        $s = $event['batch'];
        $row = $event['row'];
        $item = array(
            'id'=>$event['id'], 'entity_id'=>$this->entity, 'store_id'=>(int) $s->fk_store, 'store_name'=>$s->label,
            'store_uuid'=>$s->store_uuid, 'platform'=>'uber_eats', 'kind'=>$kind, 'order_id'=>$event['id'],
            'external_order_id'=>$row['order_ref'] === '' ? null : $row['order_ref'],
            'workflow_id'=>($row['workflow_id'] ?? '') === '' ? null : $row['workflow_id'],
            'order_date'=>($row['order_date'] ?? '') ?: null, 'payout_date'=>($row['payout_date'] ?? '') ?: null,
            'report_from'=>$s->date_start, 'report_to'=>$s->date_end, 'currency'=>'EUR',
            'gross_amount'=>KreaEatsReport::money($row['gross']), 'net_amount'=>KreaEatsReport::money($row['net']),
            'adjustment_amount'=>KreaEatsReport::money($row['adjustments']),
            'price_adjustment_amount'=>KreaEatsReport::money($row['components']['Price Adjustments (incl. VAT)'] ?? 0),
            'order_status'=>$event['status'] === '' ? null : $event['status'],
            'adjustment_description'=>$event['description'] === '' ? null : $event['description'],
            'has_refund'=>(bool) $refunds, 'refund_ids'=>array_keys($refunds),
            'refund_amount'=>KreaEatsReport::money(array_sum($refunds)),
            'dispute_status'=>self::priority($refunds, $statuses),
            'refund_reason'=>null, 'refunded_items'=>null, 'dispute_deadline'=>null,
        );
        if ($detail) {
            $item['fees_amount'] = KreaEatsReport::money($row['fees']);
            $item['components'] = array_map(array(KreaEatsReport::class, 'money'), $row['components'] ?? array());
        }
        return $item;
    }

    public function page(bool $sales, string $from, string $to, ?bool $hasRefund, string $status, int $page, int $limit): array
    {
        if ($from !== '') { KreaEatsReport::date($from); }
        if ($to !== '') { KreaEatsReport::date($to); }
        if (($to !== '' && $from > $to) || ($status !== '' && !in_array($status, KreaEatsDispute::STATES, true))
            || $page < 0 || $page > 2147483647 || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException();
        }
        return $this->transaction(function () use ($sales, $from, $to, $hasRefund, $status, $page, $limit) {
            $statuses = $this->statuses();
            // Do not hide competing orders outside the requested window when linking later refunds.
            $where = !$sales && $from !== '' ? ' AND b.date_end>='.$this->quote($from) : '';
            if (!$sales && $to !== '') { $where .= ' AND b.date_start<='.$this->quote($to); }
            $items = $orders = $duplicates = $seen = $refunds = $embedded = array();
            $total = 0;
            $offset = $page * $limit;
            foreach ($this->movements($where) as $id=>$event) {
                $row = $event['row'];
                if (!$sales) {
                    if ($event['sale'] && !$event['refund'] && empty($row['components']['Price Adjustments (incl. VAT)'])) { continue; }
                    if ($status !== '' && ($statuses[$id] ?? 'none') !== $status) { continue; }
                    if ($total++ >= $offset && count($items) < $limit) {
                        $items[] = $this->project($event, $event['refund'] ? 'refund' : 'adjustment',
                            $event['refund'] ? array($id=>$event['amount']) : array(), $statuses);
                    }
                    continue;
                }
                $key = $event['key'];
                if (!$event['sale']) {
                    if ($event['refund'] && $key !== null) { $refunds[$key][$id] = array($row['order_ref'], $event['amount']); }
                    continue;
                }
                if ($key !== null) {
                    if (isset($seen[$key])) { $duplicates[$key] = true; }
                    $seen[$key] = $row['order_ref'];
                }
                $date = $row['order_date'] ?? '';
                if ($date !== '' ? ($date < $from || ($to !== '' && $date > $to)) : ($event['batch']->date_end < $from || ($to !== '' && $event['batch']->date_start > $to))) {
                    continue;
                }
                $orders[$id] = $key;
                if ($event['refund']) { $embedded[$id] = $event['amount']; }
            }
            // Refunds may arrive in a later report. Retain compact identities, re-read only the requested page.
            $selected = array();
            foreach ($orders as $id=>$key) {
                $linked = array();
                if ($key !== null && !isset($duplicates[$key])) {
                    foreach ($refunds[$key] ?? array() as $refundId=>[$code, $amount]) {
                        if (self::compatible($seen[$key], $code)) { $linked[$refundId] = $amount; }
                    }
                }
                if (isset($embedded[$id])) { $linked[$id] = $embedded[$id]; }
                if (($hasRefund !== null && $hasRefund !== (bool) $linked)
                    || ($status !== '' && self::priority($linked, $statuses) !== $status)) { continue; }
                if ($total++ >= $offset && count($selected) < $limit) { $selected[$id] = $linked; }
            }
            if ($selected) {
                $ids = array_unique(array_map('intval', array_keys($selected)));
                foreach ($this->movements(' AND s.rowid IN ('.implode(',', $ids).')') as $id=>$event) {
                    if (isset($selected[$id])) { $items[] = $this->project($event, 'sale', $selected[$id], $statuses); }
                }
                if (count($items) !== count($selected)) { throw new RuntimeException('KreaEatsTargetChanged'); }
            }
            return array('entity_id'=>$this->entity, 'items'=>$items, 'page'=>$page, 'limit'=>$limit,
                'total'=>$total, 'has_more'=>$offset + count($items) < $total);
        });
    }

    private static function compatible(string $left, string $right): bool
    {
        return $left === '' || $right === '' || $left === $right;
    }

    private function resolve(string $external): array
    {
        $matches = array();
        $sale = null;
        foreach ($this->movements() as $event) {
            if ($external !== $event['row']['order_ref'] && $external !== ($event['row']['workflow_id'] ?? '')) { continue; }
            if ($event['sale']) {
                if ($sale) { throw new RuntimeException('KreaEatsAmbiguous'); }
                $sale = $event;
            }
            $matches[] = $event;
        }
        if (!$matches) { throw new RuntimeException('KreaEatsNotFound'); }
        if (count($matches) === 1) { return $matches[0]; }
        foreach ($matches as $match) {
            if (!$sale || $sale['key'] === null || $sale['key'] !== $match['key']
                || !self::compatible($sale['row']['order_ref'], $match['row']['order_ref'])) {
                throw new RuntimeException('KreaEatsAmbiguous');
            }
        }
        return $sale;
    }

    public function detail(string $id, string $external): array
    {
        if (($id === '') === ($external === '') || ($external !== '' && (trim($external) === ''
            || strlen($external) > 190 || preg_match('/[\x00-\x1f\x7f]/', $external)))) {
            throw new InvalidArgumentException();
        }
        return $this->transaction(function () use ($id, $external) {
            $chosen = $id !== '' ? $this->movement($id) : $this->resolve($external);
            $sales = $others = array();
            if ($chosen['key'] !== null) {
                foreach ($this->movements(' AND s.fk_store='.(int) $chosen['batch']->fk_store) as $key=>$event) {
                    if ($event['key'] !== $chosen['key']) { continue; }
                    if ($event['sale']) { $sales[$key] = $event; }
                    elseif (self::compatible($chosen['row']['order_ref'], $event['row']['order_ref'])) { $others[$key] = $event; }
                }
            }
            $linked = array();
            if ($chosen['sale'] && count($sales) === 1) {
                foreach ($others as $other) {
                    if ($other['refund']) { $linked[$other['id']] = $other; }
                }
            }
            if ($chosen['refund']) { $linked[$chosen['id']] = $chosen; }
            $statuses = $this->statuses();
            $kind = $chosen['sale'] ? 'sale' : ($chosen['refund'] ? 'refund' : 'adjustment');
            $item = $this->project($chosen, $kind, array_column($linked, 'amount', 'id'), $statuses, true);
            $item['refunds'] = $item['adjustments'] = $item['dispute_history'] = array();
            if ($chosen['sale'] && count($sales) === 1) {
                foreach ($others as $other) {
                    if (!$other['refund']) {
                        $item['adjustments'][] = $this->project($other, 'adjustment', array(), $statuses, true);
                    }
                }
            }
            foreach ($linked as $key=>$event) {
                $part = $this->project($event, 'refund', array($key=>$event['amount']), $statuses, true);
                $part['dispute_history'] = $this->history($key);
                $item['refunds'][] = $part;
                array_push($item['dispute_history'], ...$part['dispute_history']);
            }
            usort($item['dispute_history'], static fn($a, $b) => $a['recorded_at'] <=> $b['recorded_at']);
            $invoiceSource = $chosen['sale'] ? $chosen : null;
            if (!$invoiceSource && count($sales) === 1 && self::compatible($chosen['row']['order_ref'], reset($sales)['row']['order_ref'])) {
                $invoiceSource = reset($sales);
            }
            [$item['invoices'], $item['product_lines']] = $this->documents($invoiceSource);
            return array('entity_id'=>$this->entity, 'sale'=>$item);
        });
    }

    /** Grouped payout links cannot identify an order. Only an unchanged full invoice can supply product lines. */
    private function documents(?array $event): array
    {
        if (!$event) { return array(array(), null); }
        $id = (int) $event['batch']->rowid;
        $links = $this->service->orderSaleLinks($id, $event['row']['source_row']);
        $invoices = array();
        $lines = null;
        foreach ($links as $link) {
            $status = $link['_status'];
            if (!$status['visible'] || $status['stale']) { continue; }
            $snapshot = json_decode($link['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
            $target = (int) $link['fk_target'];
            $invoices[] = array('id'=>$target, 'entity_id'=>$this->entity, 'ref'=>$snapshot['ref']);
            if (count($links) !== 1 || !$this->user->hasRight('produit', 'lire') || !empty($event['row']['difference'])
                || (int) $link['amount'] !== $event['row']['gross'] || KreaEatsReport::nativeCents($snapshot['amount']) !== $event['row']['gross']) {
                continue;
            }
            $entities = array_filter(array_map('intval', explode(',', getEntity('product'))));
            $p = MAIN_DB_PREFIX;
            $result = $this->query('SELECT d.qty,d.total_ttc,p.rowid,p.ref,p.label FROM '.$p.'facturedet d'
                .' JOIN '.$p.'facture f ON f.rowid=d.fk_facture LEFT JOIN '.$p.'product p ON p.rowid=d.fk_product'
                .' AND p.entity IN ('.($entities ? implode(',', $entities) : '0').')'
                .' WHERE f.entity='.$this->entity.' AND f.rowid='.$target.' ORDER BY d.rowid');
            $lines = array();
            while ($line = $this->db->fetch_object($result)) {
                $lines[] = array('invoice_id'=>$target, 'product_id'=>$line->rowid ? (int) $line->rowid : null,
                    'ref'=>$line->ref, 'label'=>$line->label, 'quantity'=>(string) $line->qty,
                    'total_amount'=>KreaEatsReport::money(KreaEatsReport::nativeCents($line->total_ttc)));
            }
        }
        return array($invoices, $lines);
    }

    private function disputeSql(string $id): string
    {
        [$settlement, $source] = self::identity($id);
        return 'SELECT * FROM '.MAIN_DB_PREFIX.'kreaeats_dispute WHERE entity='.$this->entity
            .' AND fk_settlement='.$settlement.' AND source_row='.$source;
    }

    private function history(string $id): array
    {
        $result = $this->query($this->disputeSql($id).' ORDER BY revision');
        $history = array();
        while ($row = $this->db->fetch_array($result)) {
            $history[] = KreaEatsDispute::state($this->entity, $id, $row)
                + array('user_id'=>(int) $row['fk_user_author'], 'recorded_at'=>str_replace(' ', 'T', $row['recorded_utc']).'Z');
        }
        return $history;
    }

    private function current(string $id, bool $lock): array
    {
        $result = $this->query($this->disputeSql($id).' ORDER BY revision DESC LIMIT 1'.($lock ? ' FOR UPDATE' : ''));
        return KreaEatsDispute::state($this->entity, $id, $this->db->fetch_array($result) ?: array());
    }

    public function dispute(string $id): array
    {
        return $this->transaction(function () use ($id) {
            if (!$this->movement($id)['refund']) { throw new RuntimeException('KreaEatsNotFound'); }
            return $this->current($id, false);
        });
    }

    public function update(array $body): array
    {
        if (!$this->user->hasRight('kreaeats', 'reconcile')) { throw new RuntimeException('KreaEatsForbidden'); }
        KreaEatsDispute::validate($body, $this->entity);
        return $this->transaction(function () use ($body) {
            $id = $body['refund_id'];
            $write = !$body['preview'];
            $event = $this->movement($id, $write);
            if (!$event['refund']) { throw new RuntimeException('KreaEatsNotFound'); }
            $before = $this->current($id, $write);
            $after = KreaEatsDispute::plan($before, $body);
            $hash = hash('sha256', json_encode(array((int) $this->user->id, $event, $before, $after), JSON_THROW_ON_ERROR));
            if ($write && !hash_equals($hash, $body['expected_hash'])) { throw new RuntimeException('KreaEatsTargetChanged'); }
            if ($write && $before !== $after) {
                [$settlement, $source] = self::identity($id);
                $time = $after['contested_at'] ? str_replace(array('T','Z'), array(' ',''), $after['contested_at']) : null;
                $this->query('INSERT INTO '.MAIN_DB_PREFIX.'kreaeats_dispute'
                    .' (entity,fk_settlement,source_row,revision,dispute_status,note,contested_at,external_dispute_id,fk_user_author,recorded_utc)'
                    .' VALUES ('.$this->entity.','.$settlement.','.$source.','.$after['version'].','.$this->quote($after['dispute_status'])
                    .','.$this->quote($after['note']).','.$this->quote($time).','.$this->quote($after['external_dispute_id'])
                    .','.(int) $this->user->id.',UTC_TIMESTAMP())');
                if ($this->current($id, true) !== $after) { throw new RuntimeException('KreaEatsDatabaseError'); }
            }
            return array('entity_id'=>$this->entity, 'refund_id'=>$id, 'preview'=>!$write, 'expected_hash'=>$hash,
                'before'=>$before, 'after'=>$after);
        });
    }
}
