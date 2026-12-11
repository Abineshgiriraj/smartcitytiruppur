<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/iccc-configuration-activation.php';
function chk(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$a=['department_id'=>1,'category_id'=>2,'zone_id'=>3,'ward_id'=>4,'new_officer_id'=>8];
$b=array_replace($a,['new_officer_id'=>9]);
chk(igc_slot_key($a)==='1:2:3:4:1','Exact Level 1 scope');
chk(igc_select_slots(['a'=>$a,'b'=>$b],['a'])===[$a],'Known selection');
$bad=false;try{igc_select_slots(['a'=>$a,'b'=>$b],['a','b']);}catch(RuntimeException $e){$bad=true;}chk($bad,'Conflicting slot blocked');
$bad=false;try{igc_select_slots(['a'=>$a],['unknown']);}catch(RuntimeException $e){$bad=true;}chk($bad,'Unknown slot blocked');
chk(igc_activation_fingerprint(['x'=>1])!==igc_activation_fingerprint(['x'=>2]),'Stale plan fingerprint');
chk(!igc_apply_local(),'CLI cannot activate');
echo "PASS: activation selection and scope guards. Database integration and concurrency tests required.\n";
