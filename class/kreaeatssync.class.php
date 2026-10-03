<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

require_once __DIR__.'/kreaeatspayment.class.php';

/** Bounded, user-requested collection. No payment or restaurant operations. */
class KreaEatsSync
{
    private $service;
    private $client;

    public function __construct($service, $client)
    {
        $this->service = $service;
        $this->client = $client;
    }

    /** Clamp calendar-month arithmetic instead of overflowing dates such as August 31. */
    public static function shiftMonths($date, $months)
    {
        KreaEatsReport::date($date);
        $day = (int) substr($date, 8, 2);
        $month = (new DateTimeImmutable(substr($date, 0, 7).'-01'))->modify(sprintf('%+d months', $months));
        return $month->format('Y-m-').sprintf('%02d', min($day, (int) $month->format('t')));
    }

    /** Keep existing coverage and divide only missing dates into provider-sized requests. */
    public function plan($storeId, $start, $end, $refresh = false)
    {
        $this->service->store($storeId);
        KreaEatsReport::date($start);
        KreaEatsReport::date($end);
        if ($start > $end || $end > date('Y-m-d') || $start < self::shiftMonths($end, -6)) {
            throw new RuntimeException('KreaEatsInvalidPeriod');
        }
        $coverage = $this->service->importCoverage($storeId);
        $plan = array();
        $cursor = $start;
        foreach ($coverage as $batch) {
            if ($batch['date_end'] < $cursor || $batch['date_start'] > $end) { continue; }
            if ($batch['date_start'] > $cursor) {
                $plan = array_merge($plan, $this->gaps($cursor, (new DateTimeImmutable($batch['date_start']))->modify('-1 day')->format('Y-m-d')));
            }
            $from = max($cursor, $batch['date_start']);
            $to = min($end, $batch['date_end']);
            // Partial or protected exports cannot be replaced. The import transaction checks again.
            $replace = $refresh && empty($batch['protected']) && $from === $batch['date_start'] && $to === $batch['date_end']
                && (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days < 30;
            $plan[] = array('start'=>$from, 'end'=>$to, 'state'=>$replace ? 'request' : 'preserved', 'refresh'=>$replace);
            $cursor = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
        }
        if ($cursor <= $end) { $plan = array_merge($plan, $this->gaps($cursor, $end)); }
        return $plan;
    }

    private function gaps($start, $end)
    {
        $items = array();
        while ($start <= $end) {
            // End on Sunday when possible: avoid cutting the same payout between exports.
            $last = (new DateTimeImmutable($start))->modify('+29 days');
            if ($last->format('Y-m-d') < $end) { $last = $last->modify('-'.((int) $last->format('N') % 7).' days'); }
            $to = min($end, $last->format('Y-m-d'));
            $items[] = array('start'=>$start, 'end'=>$to, 'state'=>'request', 'refresh'=>false);
            $start = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
        }
        return $items;
    }

    public function request($storeId, $start, $end, $refresh = false)
    {
        $plan = $this->plan($storeId, $start, $end, $refresh);
        $results = array();
        foreach ($plan as $item) {
            $result = $item['state'] === 'preserved'
                ? array('state'=>'preserved', 'rows'=>0, 'batches'=>array())
                : $this->requestPart($storeId, $item['start'], $item['end'], $item['refresh']);
            $results[] = array('start'=>$item['start'], 'end'=>$item['end']) + $result;
        }
        return count($results) === 1 ? $results[0] : array('state'=>'range', 'rows'=>0, 'batches'=>array(), 'results'=>$results);
    }

    private function requestPart($storeId, $start, $end, $refresh)
    {
        $store = $this->service->store($storeId);
        $reports = $this->client->reports($store['store_uuid']);
        foreach ($reports as $report) {
            if ($report['report_type'] === 'PAYMENT_DETAILS_REPORT' && $report['start_date'] === $start && $report['end_date'] === $end && (!$refresh || $report['state'] !== 'complete')) {
                return $this->collect($storeId, $report['id'], false);
            }
        }
        // Refreshes within a day reuse the same request, including uncertain responses.
        $key = hash('sha256', 'kreaeats-v1|'.$store['store_uuid'].'|'.$start.'|'.$end.'|'.($refresh ? date('Y-m-d') : 'initial'));
        $report = $this->client->requestReport($store['store_uuid'], $start, $end, $key);
        return $this->collect($storeId, $report['id'], false);
    }

    public function collect($storeId, $reportId, $recoverOverlap = true)
    {
        $store = $this->service->store($storeId);
        $meta = $this->client->get('/reports/'.rawurlencode($reportId));
        if ((int) ($meta['entity'] ?? 0) !== (int) $store['entity'] || ($meta['store_id'] ?? '') !== $store['store_uuid'] || ($meta['report_type'] ?? '') !== 'PAYMENT_DETAILS_REPORT') { throw new RuntimeException('KreaEatsForbidden'); }
        if ($meta['state'] !== 'complete') { $meta = $this->client->collect($reportId, $store['store_uuid']); }
        if ($meta['state'] !== 'complete') { return array('state'=>$meta['state'], 'rows'=>0, 'batches'=>array()); }
        // One verified store, one payment section. Do not partially import a multipart export.
        if (count($meta['sections'] ?? array()) !== 1) { throw new RuntimeException('KreaEatsUnknownSchema'); }
        $source = $this->client->section($reportId, $meta['sections'][0]['section_id'], $store['store_uuid']);
        try {
            $batch = $this->service->import($storeId, $source, KreaEatsPayment::mapping($store['store_uuid']));
        } catch (RuntimeException $e) {
            if (in_array($e->getMessage(), array('KreaEatsReviewedPeriod', 'KreaEatsOverlappingReport'), true)) {
                // A previously requested broad export can recover by requesting only missing dates.
                if ($recoverOverlap) { return $this->request($storeId, $meta['start_date'], $meta['end_date']); }
                // A concurrent import can change coverage again. Preserve it and allow a later retry.
                return array('state'=>'preserved', 'rows'=>0, 'batches'=>array(), 'start'=>$meta['start_date'], 'end'=>$meta['end_date']);
            }
            throw $e;
        }
        return array('state'=>'imported', 'rows'=>count($source['rows']), 'batches'=>array($batch), 'automatic_sales'=>$this->service->automaticSalesBatch($batch), 'automatic_bank'=>$this->service->automaticBankBatch($batch));
    }
}
