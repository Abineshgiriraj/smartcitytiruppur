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
$many=[];for($i=1;$i<=3000;$i++)$many['key-'.$i]=array_replace($a,['ward_id'=>$i]);
$keys=array_keys($many);$decoded=igc_decode_selection(json_encode($keys,JSON_THROW_ON_ERROR));
chk(count($decoded)===3000&&count(igc_select_slots($many,$decoded))===3000,'All 3000 options preserved through JSON selection');
chk(count(igc_select_slots($many,array_slice($keys,0,201)))===201,'More than 200 rules accepted');
foreach(['{}','[1]',json_encode(array_fill(0,3001,'x')),'not-json','[]'] as $invalid){
 $bad=false;try{igc_decode_selection($invalid);}catch(RuntimeException $e){$bad=true;}chk($bad,'Invalid selection rejected');
}
$bad=false;try{igc_select_slots($many,array_merge($keys,['key-1']));}catch(RuntimeException $e){$bad=true;}chk($bad,'Over-limit selection rejected');
$bad=false;try{igc_select_slots($many,['key-1','key-1']);}catch(RuntimeException $e){$bad=true;}chk($bad,'Repeated slot rejected');
chk(!igc_apply_local(),'CLI cannot activate through local browser guard');
$fixtureSlot=['department_id'=>1,'category_id'=>2,'zone_id'=>3,'ward_id'=>4,'new_officer_id'=>5,'department_name'=>'Works','category_name'=>'Road','zone_no'=>'Zone 3','ward_no'=>'Ward 4','name'=>'Officer','designation'=>'AE','source_row'=>0,'department_provisional'=>false];
$fixturePlan=['rules'=>[$fixtureSlot],'items'=>[],'higher'=>[],'blocked'=>[]];
$package=igc_preview_package([$fixtureSlot],$fixturePlan,1);
chk(igc_read_preview_package($package)['slots']===[$fixtureSlot],'Reviewed plan package roundtrip');
$bad=false;$altered=$package;$altered['plan']['rules']=[];try{igc_read_preview_package($altered);}catch(RuntimeException $e){$bad=true;}chk($bad,'Altered package plan rejected');
$bad=false;$altered=$package;$altered['slots'][]=$fixtureSlot;try{igc_read_preview_package($altered);}catch(RuntimeException $e){$bad=true;}chk($bad,'Duplicate package slot rejected');
echo "PASS: activation selection and scope guards. Database integration and concurrency tests required.\n";
