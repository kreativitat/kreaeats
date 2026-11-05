<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

require_once __DIR__.'/kreaeatssync.class.php';

/** Bounded unattended collection using the same ownership and transaction checks as the UI. */
class KreaEatsAutomation
{
    private $service;
    private $client;
    public function __construct($service, $client) { $this->service = $service; $this->client = $client; }

    public function run($start, $end)
    {
        KreaEatsReport::date($start); KreaEatsReport::date($end);
        $sync = new KreaEatsSync($this->service, $this->client);
        $result = array('imports'=>0, 'pending'=>0, 'preserved'=>0, 'reviews'=>array(), 'errors'=>array(), 'matching'=>array());
        foreach ($this->service->stores() as $store) {
            try {
                // Collect existing requests, including browser requests, before planning new gaps.
                $known = array_column($this->service->batches($store['rowid']), 'report_id');
                $reports = $this->client->reports($store['store_uuid']);
                foreach ($reports as $report) {
                    if ($report['report_type'] !== 'PAYMENT_DETAILS_REPORT' || in_array($report['id'], $known, true)) { continue; }
                    if ($report['start_date'] < $start || $report['end_date'] > date('Y-m-d')) { continue; }
                    try { $this->record($sync->collect($store['rowid'], $report['id'], false), $result, array('report'=>$report['id'])); }
                    catch (Throwable $e) { $this->reportFailure(array('operation'=>'collect', 'report'=>$report['id']), $e, $result); }
                }
                foreach ($sync->plan($store['rowid'], $start, $end) as $part) {
                    if ($part['state'] === 'preserved') { continue; }
                    try { $this->record($sync->request($store['rowid'], $part['start'], $part['end']), $result, array('start'=>$part['start'], 'end'=>$part['end'])); }
                    catch (Throwable $e) { $this->reportFailure(array('operation'=>'request', 'start'=>$part['start'], 'end'=>$part['end']), $e, $result); }
                }
            } catch (Throwable $e) { $result['errors'][] = array('operation'=>'store', 'store'=>(int) $store['rowid'], 'code'=>$this->code($e)); }
        }
        // Recheck all retained history so late invoices and receipts are picked up too.
        foreach (array('sales'=>'automaticSalesPeriod', 'bank'=>'automaticBankPeriod', 'fees'=>'automaticFeesPeriod') as $kind=>$method) {
            try { $result['matching'][$kind] = $this->service->$method('2000-01-01', date('Y-m-d')); }
            catch (Throwable $e) { $result['errors'][] = array('operation'=>$kind, 'code'=>$this->code($e)); }
        }
        return $result;
    }

    private function code($e)
    {
        return preg_match('/^KreaEats[A-Za-z]+$/D', $e->getMessage()) ? $e->getMessage() : 'KreaEatsAutomationError';
    }

    private function reportFailure(array $context, $e, array &$result)
    {
        $failure = $context + array('code'=>$this->code($e));
        // The import guard preserved the source; a split payout needs operator review.
        // Keep it visible without treating it as a failed transport or parser operation.
        $result[$failure['code'] === 'KreaEatsPayoutAlreadyImported' ? 'reviews' : 'errors'][] = $failure;
    }

    private function record(array $item, array &$result, array $context = array())
    {
        if ($item['state'] === 'range') { foreach ($item['results'] as $part) { $this->record($part, $result, $context); } return; }
        if ($item['state'] === 'imported') { $result['imports']++; }
        elseif ($item['state'] === 'preserved') { $result['preserved']++; }
        elseif (in_array($item['state'], array('pending','requested','ready'), true)) { $result['pending']++; }
        elseif ($item['state'] === 'unknown') { $result['reviews'][] = $context + array('operation'=>'report', 'code'=>'KreaEatsReportState', 'state'=>'unknown'); }
        else { $result['errors'][] = array('operation'=>'report', 'code'=>'KreaEatsReportState', 'state'=>$item['state']); }
        foreach (array('automatic_sales','automatic_bank') as $key) {
            if (!empty($item[$key]['failed']) || !empty($item[$key]['skipped'])) { $result['errors'][] = array('operation'=>$key, 'code'=>'KreaEatsMatchingIncomplete'); }
        }
    }
}
