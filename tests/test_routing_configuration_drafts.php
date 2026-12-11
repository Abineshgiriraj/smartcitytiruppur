<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/routing-configuration-drafts.php';
function rcd_check(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
function rcd_reject(array $m):void{$failed=false;try{rcd_normalize($m);}catch(RuntimeException $e){$failed=true;}rcd_check($failed,'Expected invalid rows to be rejected');}
$h=rcd_fields();$r=['1','2','3','4','5','6'];$rows=rcd_normalize([$h,$r]);
rcd_check($rows[0]['stage_no']===5&&$rows[0]['new_officer_id']===6,'Correct fields');
rcd_reject([$h,$r,$r]);rcd_reject([$h,['1','2','3','4','7','6']]);rcd_reject([$h,['1','2','3','4','5','=6']]);rcd_reject([$h,['1','2','3','4','5','0']]);rcd_reject([['wrong'],$r]);
$f=tempnam(sys_get_temp_dir(),'rcdtest');file_put_contents($f,"\xEF\xBB\xBF".implode(',',$h)."\n".implode(',',$r)."\n");
try{rcd_check(rcd_normalize(rcd_csv_matrix($f))===$rows,'CSV UTF-8 BOM');}finally{unlink($f);}
if(class_exists('ZipArchive')&&class_exists('DOMDocument')){
 $blocked=false;try{rcd_xml('<!DOCTYPE x [<!ENTITY a "bad">]><x>&a;</x>');}catch(RuntimeException $e){$blocked=true;}rcd_check($blocked,'DTD rejection');
 $p=rcd_template_xlsx();try{rcd_check(rcd_xlsx_matrix($p)===[$h],'Excel template roundtrip');}finally{unlink($p);}
 echo "PASS: XLSX template roundtrip.\n";
}else echo "SKIP: XLSX extensions unavailable.\n";
echo "PASS: draft parsing, validation, duplicate and formula rejection. Database and browser tests still required.\n";
