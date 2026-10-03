<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__.'/approxmatch.php';
require __DIR__.'/../class/kreaeatsmatchsources.class.php';
define('MAIN_DB_PREFIX','fixture_');
class SourceDb {
    public $last=0;
    public $total=120;
    public $single=false;
    public function query($sql) {
        if(!str_contains($sql,'s.entity=42') || !str_contains($sql,'b.entity=s.entity') || !str_contains($sql,'b.superseded_by=0') || !str_contains($sql,'ORDER BY s.rowid ASC LIMIT 1'))throw new RuntimeException('Unsafe source query');
        preg_match('/s.rowid>([0-9]+)/',$sql,$m);$this->last=(int)$m[1]+1;return true;
    }
    public function fetch_object($result) {
        global $r;
        if($this->last>$this->total)return false;
        $rows=array();
        for($i=1;$i<=($this->single?1:100);$i++){
            $row=$r;$row['source_row']=$i;$row['raw']['Order Accept Time ']='8:15 PM';
            for($j=0;$j<60;$j++)$row['raw']['Unused column '.$j]=str_repeat('payload ',12).$this->last.':'.$i.':'.$j;
            $rows[]=$row;
        }
        return (object)array('rowid'=>$this->last,'fk_store'=>7,'evidence_json'=>json_encode($rows));
    }
    public function free($result) {}
}
$db=new SourceDb();$start=memory_get_usage(true);$compact=array();$count=0;
foreach(KreaEatsMatchSources::read($db,42) as $source){$compact[]=$source['row'];$count++;}
approxCheck($count===12000);
approxCheck(memory_get_peak_usage(true)-$start<64*1024*1024);
approxCheck(count($compact[0]['raw'])===1 && $compact[0]['_uid']==='1:1' && $compact[11999]['_uid']==='120:100');
unset($compact);
$db->total=2;$db->single=true;
$projected=array_column(iterator_to_array(KreaEatsMatchSources::read($db,42),false),'row');
$original=array($r,array_replace($r,array('_uid'=>'2:1')));
$projected[0]['_uid']=$r['_uid'];
approxCheck(approxPlan(array($r),array($t),$projected)===approxPlan(array($r),array($t),$original));
approxCheck(KreaEatsAutoMatch::sourceKey($projected[0])===KreaEatsAutoMatch::sourceKey($r));
echo "5 source projection and bounded-memory checks passed. Peak: ".round(memory_get_peak_usage(true)/1048576)." MiB\n";
