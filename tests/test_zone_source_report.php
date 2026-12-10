<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/zone-source-report.php';
function check($ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$mk=static function(int $id,string $source,array $v):array {
    return ['report_zone_id'=>$id,'report_zone_no'=>'ZONE - 0'.$id,'report_source'=>$source]+array_combine(array_keys(icts_zone_source_fields()),$v);
};
$rows=[
$mk(4,'WhatsApp',[2,0,2,0,0,0]),$mk(1,'Website',[4,0,4,4,4,0]),
$mk(2,'Call Centre',[3,0,3,2,2,0]),$mk(2,'Website',[9,2,7,4,4,0]),
$mk(2,'WhatsApp',[1,0,1,0,1,0]),$mk(3,'Call Centre',[10,0,10,1,3,0]),
$mk(3,'Website',[6,0,6,4,4,0]),$mk(3,'Whatsapp',[2,0,2,1,1,0]),
$mk(3,' WhatsApp ',[1,0,1,0,0,0]),$mk(4,'Call Centre',[5,0,5,0,2,0]),$mk(4,'Website',[5,0,5,1,4,0])];
$d=icts_zone_source_data($rows);
check(array_column($d['groups'],'label')===['Zone 1','Zone 2','Zone 3','Zone 4'],'Zone order');
check(array_column(array_column($d['groups'],'total'),'received')===[4,13,19,12],'Zone totals');
check(array_values($d['grand'])===[48,2,46,17,25,0],'Grand total');
check(count($d['flat'])===10,'WhatsApp aliases combined');
check(count(icts_zone_source_data([], [['id'=>2,'zone_no'=>'ZONE - 02']])['groups'])===1,'Empty permitted zone');
check(array_values(icts_zone_source_data([])['grand'])===[0,0,0,0,0,0],'Empty report total');
ob_start(); icts_zone_source_tables($d); $html=ob_get_clean();
check(substr_count($html,'<table class="zs-table">')===5,'Four zone tables and summary');
check(substr_count($html,'<td class="zs-serial">1</td>')===4,'Serial restarts');
check(str_contains($html,'Grand Total'),'Grand total rendered');
$unsafe=icts_zone_source_data([$mk(1,'<script>alert(1)</script>',[1,0,1,0,0,0])]);
ob_start(); icts_zone_source_tables($unsafe); $html=ob_get_clean();
check(!str_contains($html,'<script>') && str_contains($html,'&lt;script&gt;'),'Escaped source');
echo "PASS: zone order, subtotals, grand total, source aliases, empty report, table layout and escaping.\n";
