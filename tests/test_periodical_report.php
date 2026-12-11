<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/periodical-report.php';
function period_check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
$mk=static fn($zone,$dept,$open,$during,$ages)=>['zone_id'=>$zone,'zone_no'=>'ZONE - 0'.$zone,'department_name'=>$dept,'opening'=>$open,'during'=>$during,'pending'=>$open+$during]+array_combine(['age0','age30','age60','age90'],$ages);
$data=periodical_data([$mk(3,'Engineering - Water Supply',4,2,[2,1,1,2]),$mk(1,'Accounts',1,1,[1,1,0,0]),$mk(3,'New Infrastructure - works',2,0,[0,0,1,1])],[['id'=>2,'zone_no'=>'ZONE - 02'],['id'=>4,'zone_no'=>'ZONE - 04']]);
period_check(count(periodical_columns())===18,'Legacy headers plus Other Departments');
period_check(array_column($data['rows'],'label')===['ZONE - 01','ZONE - 02','ZONE - 03','ZONE - 04'],'Zone order and empty zones');
period_check($data['total']['pending']===10&&$data['total']['opening']===7&&$data['total']['during']===3,'Backlog totals');
period_check($data['total']['water']===6&&$data['total']['accounts']===2&&$data['total']['other_departments']===2,'Department mapping including additional departments');
period_check(count($data['other'])===1&&str_contains($data['other'][0],'New Infrastructure - works (2)'),'Unmapped department disclosed');
period_check($data['total']['age0']+$data['total']['age30']+$data['total']['age60']+$data['total']['age90']===10,'Age totals');
$invalid=$mk(1,'Accounts',1,0,[0,0,0,0]);$failed=false;try{periodical_data([$invalid]);}catch(RuntimeException $e){$failed=true;}
period_check($failed,'Unreconciled report rejected');
period_check(periodical_department_key('Engineering - Sewerage')==='sewage','Sewerage alias');
echo "PASS: periodical headings, zone order, totals, age reconciliation, additional departments. SQL and browser tests still required.\n";
