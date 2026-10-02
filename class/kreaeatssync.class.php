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

    public function request($storeId, $start, $end, $refresh = false)
    {
        $store = $this->service->store($storeId);
        KreaEatsReport::date($start);
        KreaEatsReport::date($end);
        $days = (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days;
        if ($start > $end || $end > date('Y-m-d') || $days >= 30) { throw new RuntimeException('KreaEatsInvalidPeriod'); }
        $reports = $this->client->reports($store['store_uuid']);
        foreach ($reports as $report) {
            if ($report['report_type'] === 'PAYMENT_DETAILS_REPORT' && $report['start_date'] === $start && $report['end_date'] === $end && (!$refresh || $report['state'] !== 'complete')) {
                return $this->collect($storeId, $report['id']);
            }
        }
        // Refreshes within a day reuse the same request, including uncertain responses.
        $key = hash('sha256', 'kreaeats-v1|'.$store['store_uuid'].'|'.$start.'|'.$end.'|'.($refresh ? date('Y-m-d') : 'initial'));
        $report = $this->client->requestReport($store['store_uuid'], $start, $end, $key);
        return $this->collect($storeId, $report['id']);
    }

    public function collect($storeId, $reportId)
    {
        $store = $this->service->store($storeId);
        $meta = $this->client->get('/reports/'.rawurlencode($reportId));
        if ((int) ($meta['entity'] ?? 0) !== (int) $store['entity'] || ($meta['store_id'] ?? '') !== $store['store_uuid'] || ($meta['report_type'] ?? '') !== 'PAYMENT_DETAILS_REPORT') { throw new RuntimeException('KreaEatsForbidden'); }
        if ($meta['state'] !== 'complete') { $meta = $this->client->collect($reportId, $store['store_uuid']); }
        if ($meta['state'] !== 'complete') { return array('state'=>$meta['state'], 'rows'=>0, 'batches'=>array()); }
        // One verified store, one payment section. Do not partially import a multipart export.
        if (count($meta['sections'] ?? array()) !== 1) { throw new RuntimeException('KreaEatsUnknownSchema'); }
        $source = $this->client->section($reportId, $meta['sections'][0]['section_id'], $store['store_uuid']);
        $batch = $this->service->import($storeId, $source, KreaEatsPayment::mapping($store['store_uuid']));
        return array('state'=>'imported', 'rows'=>count($source['rows']), 'batches'=>array($batch), 'automatic_sales'=>$this->service->automaticSalesBatch($batch), 'automatic_bank'=>$this->service->automaticBankBatch($batch));
    }
}
