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

class IndexedSourceDb extends SourceDb {
    public $revision='a'; public $sourceQueries=0; public $versionQueries=0; public $changeDuringScan=false;
    private $versionMode=false; private $versionRow=0;
    public function query($sql) {
        if (str_contains($sql,'b.source_hash')) {
            if (!str_contains($sql,'s.entity=42') || !str_contains($sql,'b.entity=s.entity') || !str_contains($sql,'b.superseded_by=0')) { throw new RuntimeException('Unsafe version query'); }
            $this->versionQueries++; $this->versionMode=true; $this->versionRow=0; return true;
        }
        $this->versionMode=false; $this->sourceQueries++; return parent::query($sql);
    }
    public function fetch_object($result) {
        if ($this->versionMode) {
            if (++$this->versionRow > $this->total) { return false; }
            return (object) array('rowid'=>$this->versionRow,'fk_store'=>7,'source_hash'=>str_repeat($this->revision,64));
        }
        $row=parent::fetch_object($result);
        if (!$row && $this->changeDuringScan) { $this->revision='c'; }
        return $row;
    }
}
$indexedDb=new IndexedSourceDb(); $indexedDb->total=2; $indexedDb->single=true;
$index=KreaEatsMatchSources::index($indexedDb,42); $queries=$indexedDb->sourceQueries;
approxCheck(count($index['rows'])===2 && $index['counts'][7][KreaEatsAutoMatch::sourceKey($r)]===2);
$again=KreaEatsMatchSources::index($indexedDb,42,$index);
approxCheck($again===$index && $indexedDb->sourceQueries===$queries);
$indexedDb->revision='b'; $index=KreaEatsMatchSources::index($indexedDb,42,$index);
approxCheck($indexedDb->sourceQueries>$queries && $index['version'][0][2]===str_repeat('b',64));
$indexedDb->total=1; $index=KreaEatsMatchSources::index($indexedDb,42,$index);
approxCheck(count($index['rows'])===1 && $index['counts'][7][KreaEatsAutoMatch::sourceKey($r)]===1);
$otherDb=new IndexedSourceDb(); $otherDb->total=1; $otherDb->single=true; $otherDb->revision='b';
$index=KreaEatsMatchSources::index($otherDb,42,$index);
approxCheck($otherDb->sourceQueries>0);
$otherDb->revision='a'; $otherDb->changeDuringScan=true;
try { KreaEatsMatchSources::index($otherDb,42); throw new LogicException('Expected changed source rejection'); }
catch (RuntimeException $e) { approxCheck($e->getMessage()==='KreaEatsReportChanged'); }
try { KreaEatsMatchSources::index($otherDb,0); throw new LogicException('Expected company rejection'); }
catch (RuntimeException $e) { approxCheck($e->getMessage()==='KreaEatsForbidden'); }
echo "7 immutable source-index reuse and invalidation checks passed.\n";
