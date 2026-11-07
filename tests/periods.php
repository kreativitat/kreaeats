<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__).'/class/kreaeatsservice.class.php';
require __DIR__.'/payment-fixture.php';
define('MAIN_DB_PREFIX', 'fixture_');
class PeriodUser {
    public $socid=0;
    public function hasRight(...$parts) { return true; }
}
class PeriodDb {
    public $queries=0;
    private $last=0;
    public function query($sql) {
        foreach (array('s.entity=42','b.entity=s.entity','r.entity=s.entity','b.superseded_by=0','ORDER BY s.rowid ASC LIMIT 1') as $required) {
            if (!str_contains($sql,$required)) { throw new RuntimeException('Unbounded or unscoped period query'); }
        }
        preg_match('/s.rowid>([0-9]+)/',$sql,$match);
        $this->last=(int)$match[1]+1; $this->queries++; return true;
    }
    public function fetch_array($result) {
        if ($this->last>120) { return false; }
        $raw=paymentFixture();
        $row=KreaEatsReport::normalize(array_keys($raw),array($raw),KreaEatsPayment::mapping($raw['Store UUID']))[0]['rows'][0];
        $rows=array();
        for ($i=1;$i<=100;$i++) {
            $row['source_row']=$i;
            for ($j=0;$j<60;$j++) { $row['raw']['Unused '.$j]=str_repeat('payload ',12).$this->last.':'.$i.':'.$j; }
            $rows[]=$row;
        }
        return array('rowid'=>(string)$this->last,'fk_store'=>'7','payout_ref'=>'DEMO-'.$this->last,'gross'=>'152000','fees'=>'-36000','adjustments'=>'7500','net'=>'123500','review_note'=>'','evidence_json'=>json_encode($rows),'label'=>'Fixture','date_start'=>'2026-09-01','date_end'=>'2026-09-07','bank'=>'0');
    }
    public function free($result) {}
}
$db=new PeriodDb();$service=new KreaEatsService($db,new PeriodUser(),42);$start=memory_get_usage(true);
$rows=$service->settlements();
if ($db->queries!==121 || count($rows)!==51 || (int)$rows[0]['rowid']!==120 || (int)$rows[50]['rowid']!==70) { throw new RuntimeException('Period pagination/order changed'); }
if (memory_get_peak_usage(true)-$start>=64*1024*1024 || isset($rows[0]['evidence_json'])) { throw new RuntimeException('Raw period evidence retained in memory'); }
$second=$service->settlements(0,51);
if ($db->queries!==121 || (int)$second[0]['rowid']!==69) { throw new RuntimeException('Lightweight period index not reused'); }
echo '3 scoped period-index and bounded-memory checks passed. Peak: '.round(memory_get_peak_usage(true)/1048576)." MiB\n";
