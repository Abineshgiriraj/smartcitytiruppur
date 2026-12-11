<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/icts-structured-reports.php';
require_once __DIR__.'/../includes/zone-source-report.php';
function sr_check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
$mk=static fn($group,$g,$id,$label,$metrics)=>['group_id'=>$group,'group_label'=>$g,'item_id'=>$id,'item_label'=>$label]+$metrics;
$stat=['received'=>5,'resolved'=>2,'pending'=>2,'rejected'=>1,'escalated'=>3];
$d=icts_structured_data('department-category',[$mk(1,'Accounts',5,'Others',$stat),$mk(1,'Accounts',7,'Other',$stat),$mk(2,'Works',5,'Others',$stat)]);
sr_check($d['grand']['received']===15&&$d['count']===3,'Do not collapse IDs or double count subtotals');
sr_check(count(array_filter($d['rows'],static fn($r)=>$r['_kind']==='subtotal'))===2,'Department totals');
$z=icts_structured_data('zone-category',[],[['id'=>4,'label'=>'ZONE - 04'],['id'=>1,'label'=>'ZONE - 01']],[['id'=>1,'label'=>'Accounts']]);
sr_check(array_column(array_values($z['groups']),'label')===['ZONE - 01','ZONE - 04']&&$z['count']===2,'Permitted zero rows and order');
$source=['received'=>4,'resolved'=>1,'new'=>1,'pending'=>1,'rejected'=>1];
$x=icts_structured_data('zone-source',[$mk(1,'ZONE - 01','Whatsapp','Whatsapp',$source),$mk(1,'ZONE - 01','WhatsApp','WhatsApp',$source)],[],[['id'=>'Tapal','label'=>'Tapal']]);
sr_check($x['grand']['received']===8&&$x['count']===2&&$x['groups'][1]['items']['WhatsApp']['received']===8,'Source normalization and zero rows');
ob_start();icts_zone_source_tables(icts_structured_zone_source_print_data($x),array_slice(icts_structured_columns('zone-source'),1,null,true),false);$html=ob_get_clean();
sr_check(!str_contains($html,'S.No')&&str_contains($html,'Rejected')&&str_contains($html,'Grand Total'),'Source print custom columns');
$age=['received'=>6,'age0'=>1,'age30'=>2,'age60'=>1,'age90'=>2];
$w=icts_structured_data('ward',[$mk(1,'WARD-(01)',2,'<script>',$age)]);
sr_check($w['grand']['age90']===2,'Older backlog included');
ob_start();icts_structured_table(icts_structured_columns('ward'),$w['rows']);$html=ob_get_clean();sr_check(!str_contains($html,'<script>')&&str_contains($html,'&lt;script&gt;'),'Escaped labels');
$failed=false;try{icts_structured_data('ward',[$mk(1,'WARD-(01)',2,'Works',array_replace($age,['received'=>7]))]);}catch(RuntimeException $e){$failed=true;}sr_check($failed,'Mismatch rejected');
foreach(icts_structured_types() as $type){$sql=icts_structured_query($type,'c.is_deleted=0','c.status');sr_check(!str_contains($sql,'LIMIT 500'),'No truncated groups');}
echo "PASS: grouped report fixtures, totals, zero rows, status reconciliation, source aliases and escaping. DB integration still required.\n";
