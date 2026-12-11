<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/iccc-configuration-comparison.php';
require_once __DIR__.'/../includes/iccc-pending-impact.php';
function check_impact(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
$r=['scope_valid'=>true,'officer_id'=>10,'current_name'=>'Example','zone'=>1,'missing'=>[9],'extra'=>[11],'departments'=>['Engineering - Works','Engineering - Water Supply'],'department'=>'ENG-WORKS','department_difference'=>false];
$s=igc_impact_scopes([$r,$r]);
check_impact(count($s)===2&&$s[0]['departments']===['Engineering - Works'],'Explicit department narrowing');
$case=['id'=>1,'is_deleted'=>0,'status'=>'Registered','ward_no'=>'WARD-(09)','zone_no'=>'ZONE - 01','department_name'=>'Engineering - Works','assigned_officer_id'=>99,'stage_no'=>3,'due_at'=>'2026-12-11'];
$extra=array_replace($case,['id'=>2,'ward_no'=>'WARD-(11)','assigned_officer_id'=>10]);
$closed=array_replace($case,['id'=>3,'status'=>'Closed']);
$wrong=array_replace($case,['id'=>4,'department_name'=>'Engineering - Water Supply']);
$rejected=array_replace($case,['id'=>5,'status'=>'Rejected']);
$other=array_replace($extra,['id'=>6,'assigned_officer_id'=>99]);
$deleted=array_replace($case,['id'=>7,'is_deleted'=>1]);
$hits=igc_impact_match($s,[$case,$extra,$closed,$wrong,$rejected,$other,$deleted]);
check_impact(count($hits)===2&&count($hits[0]['matches'])===2,'Distinct cases, no closed/rejected/deleted or wrong department');
check_impact($hits[0]['stage_no']===3&&$hits[0]['due_at']==='2026-12-11','Stage/deadline preserved in preview');
check_impact(igc_impact_scopes([array_replace($r,['department_difference'=>true])])===[],'Department conflict excluded');
check_impact(igc_impact_scopes([array_replace($r,['officer_id'=>null])])===[],'Unmatched excluded');
echo "PASS: read-only pending impact scope and distinct complaint fixtures.\n";
