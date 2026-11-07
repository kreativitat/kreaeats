<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */

/** Read-only client. Secrets stay outside the document root and request logs. */
class KreaEatsConnector
{
    private $config;
    private $entity;

    public function __construct($entity)
    {
        $this->entity = (int) $entity;
        $configPath = getenv('KREAEATS_CONFIG_FILE') ?: getDolGlobalString('KREAEATS_CONFIG_FILE');
        $path = realpath((string) $configPath);
        $root = realpath(DOL_DOCUMENT_ROOT);
        if (!$path || !$root || strpos($path, $root.DIRECTORY_SEPARATOR) === 0 || !is_file($path) || (fileperms($path) & 0077) !== 0) {
            throw new RuntimeException('KreaEatsConnectorNotConfigured');
        }
        $all = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        $this->config = $all[(string) $this->entity] ?? array();
        $url = parse_url($this->config['url'] ?? '');
        if (isset($this->config['loopback_port']) && (!is_int($this->config['loopback_port']) || $this->config['loopback_port'] < 1024 || $this->config['loopback_port'] > 65535)) {
            throw new RuntimeException('KreaEatsConnectorNotConfigured');
        }
        if (!$url || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) || !preg_match('/^[A-Za-z0-9._~-]{32,512}$/D', $this->config['token'] ?? '')) {
            throw new RuntimeException('KreaEatsConnectorNotConfigured');
        }
    }

    public function get($path)
    {
        return $this->request($path);
    }

    private function request($path, $payload = null)
    {
        if ($payload !== null && !preg_match('~^/reports(?:/[A-Za-z0-9_-]+/collect)?$~D', $path)) {
            throw new RuntimeException('KreaEatsInvalidReport');
        }
        if ($payload === null && !preg_match('~^/(status|stores|reports(?:/[A-Za-z0-9_-]+(?:/sections/[A-Za-z0-9_-]+/rows)?)?)(?:\?[A-Za-z0-9_=%&.-]+)?$~D', $path)) {
            throw new RuntimeException('KreaEatsInvalidReport');
        }
        // Dolibarr 23 getURLContent logs outgoing headers and can globally disable TLS checks.
        // Use a narrowly scoped cURL transport to protect the reporting bearer credential.
        $curl = curl_init(rtrim($this->config['url'], '/').'/api/v1'.$path);
        $body = '';
        curl_setopt_array($curl, array(
            CURLOPT_HTTPHEADER => array('Accept: application/json', 'Authorization: Bearer '.$this->config['token']),
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30,
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > 4000000) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }
        ));
        if ($payload !== null) {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
            curl_setopt($curl, CURLOPT_HTTPHEADER, array('Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer '.$this->config['token']));
        }
        if (isset($this->config['loopback_port'])) {
            // Preserve TLS hostname verification while the private SSH tunnel supplies transport.
            $url = parse_url($this->config['url']);
            curl_setopt($curl, CURLOPT_CONNECT_TO, array($url['host'].':'.($url['port'] ?? 443).':127.0.0.1:'.$this->config['loopback_port']));
            curl_setopt($curl, CURLOPT_PROXY, '');
        }
        $ok = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($ok === false || !in_array($code, $payload === null ? array(200) : array(200, 202), true)) {
            dol_syslog('KreaEats connector read failed; HTTP '.(int) $code, LOG_WARNING);
            throw new RuntimeException('KreaEatsConnectorUnavailable');
        }
        $result = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($result)) {
            throw new RuntimeException('KreaEatsInvalidReport');
        }
        return $result;
    }

    /** Report-list items omit entity; validate the connector's store ownership on both sides. */
    public function reports($storeId)
    {
        $verify = function () use ($storeId) {
            foreach ($this->get('/stores') as $store) {
                if (($store['id'] ?? '') === $storeId && (int) ($store['entity'] ?? 0) === $this->entity && ($store['currency'] ?? '') === 'EUR') {
                    return;
                }
            }
            throw new RuntimeException('KreaEatsForbidden');
        };
        $verify();
        $reports = $this->get('/reports?store_id='.rawurlencode($storeId));
        foreach ($reports as $report) {
            if (($report['store_id'] ?? '') !== $storeId) {
                throw new RuntimeException('KreaEatsForbidden');
            }
        }
        $verify();
        return $reports;
    }

    public function requestReport($storeId, $start, $end, $key)
    {
        $this->reports($storeId); // Revalidate store ownership before a provider request.
        KreaEatsReport::date($start);
        KreaEatsReport::date($end);
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) { throw new RuntimeException('KreaEatsInvalidReport'); }
        $result = $this->request('/reports', array('store_id'=>$storeId, 'report_type'=>'PAYMENT_DETAILS_REPORT', 'start_date'=>$start, 'end_date'=>$end, 'request_key'=>$key));
        if ((int) ($result['entity'] ?? 0) !== $this->entity || ($result['store_id'] ?? '') !== $storeId) { throw new RuntimeException('KreaEatsForbidden'); }
        return $result;
    }

    public function collect($id, $storeId)
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id)) { throw new RuntimeException('KreaEatsInvalidReport'); }
        $meta = $this->get('/reports/'.$id);
        if ((int) ($meta['entity'] ?? 0) !== $this->entity || ($meta['store_id'] ?? '') !== $storeId) { throw new RuntimeException('KreaEatsForbidden'); }
        $result = $this->request('/reports/'.$id.'/collect', array());
        if ((int) ($result['entity'] ?? 0) !== $this->entity || ($result['store_id'] ?? '') !== $storeId) { throw new RuntimeException('KreaEatsForbidden'); }
        return $result;
    }

    public function section($reportId, $sectionId, $storeId)
    {
        foreach (array($reportId, $sectionId) as $id) {
            if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id)) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
        }
        $path = '/reports/'.rawurlencode($reportId);
        $meta = $this->get($path);
        if ((int) ($meta['entity'] ?? 0) !== $this->entity || ($meta['store_id'] ?? '') !== $storeId || ($meta['report_type'] ?? '') !== 'PAYMENT_DETAILS_REPORT' || ($meta['state'] ?? '') !== 'complete') {
            throw new RuntimeException('KreaEatsReportNotReady');
        }
        $section = null;
        foreach ($meta['sections'] ?? array() as $candidate) {
            if ($candidate['section_id'] === $sectionId && $candidate['state'] === 'complete') {
                $section = $candidate;
            }
        }
        if (!$section || !preg_match('/^[a-f0-9]{64}$/D', $section['sha256'] ?? '')) {
            throw new RuntimeException('KreaEatsReportNotReady');
        }
        $rows = array();
        $columns = null;
        $total = null;
        do {
            $page = $this->get($path.'/sections/'.rawurlencode($sectionId).'/rows?offset='.count($rows).'&limit=200');
            if (($page['sha256'] ?? '') !== $section['sha256'] || ($page['offset'] ?? -1) !== count($rows) || !isset($page['columns'], $page['rows'], $page['total_rows']) || !is_array($page['rows'])) {
                throw new RuntimeException('KreaEatsReportChanged');
            }
            if ($columns === null) {
                $columns = $page['columns'];
                $total = $page['total_rows'];
            }
            if (is_int($total) && $total > 10000) { throw new RuntimeException('KreaEatsReportRowLimit'); }
            if (!is_int($total) || $total < 0 || $columns !== $page['columns'] || $total !== $page['total_rows'] || count($page['rows']) !== min(200, $total - count($rows))) {
                throw new RuntimeException('KreaEatsInvalidReport');
            }
            $rows = array_merge($rows, $page['rows']);
        } while (count($rows) < $total);
        // Recheck ownership and report state after all pages have been fetched.
        if ($this->get($path) !== $meta) {
            throw new RuntimeException('KreaEatsReportChanged');
        }
        return array('meta' => $meta, 'section' => $sectionId, 'hash' => $section['sha256'], 'columns' => $columns, 'rows' => $rows);
    }
}
