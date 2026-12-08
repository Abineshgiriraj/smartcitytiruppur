<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/officer-handover.php';
function check_handover(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$base=['source'=>1,'reason'=>'Workload Redistribution','method'=>'single','scope'=>'selected','ids'=>[3,3,4],'targets'=>[2],'disposition'=>'keep'];
$p=handover_input($base);check_handover($p['ids']===[3,4],'IDs must be unique');
$p=handover_input(array_replace($base,['reason'=>'Retirement']));check_handover($p['scope']==='all'&&$p['disposition']==='disable','Retirement requires full handover');
foreach([['targets'=>[1]],['method'=>'multiple'],['scope'=>'filtered'],['disposition'=>'disable']] as $bad){
    try{handover_input(array_replace($base,$bad));throw new RuntimeException('Invalid input accepted');}catch(InvalidArgumentException $expected){}
}
$loads=[2=>3,3=>3];$pool=[['id'=>2,'ward_rank'=>0],['id'=>3,'ward_rank'=>0]];
check_handover((int)handover_choose($pool,$loads)['id']===2,'Stable tie break');
check_handover((int)handover_choose($pool,$loads)['id']===3,'Workload includes proposed assignment');
$mapped=[['id'=>2],['id'=>3]];
$filtered=handover_filter_pool($mapped,2,[],[2=>true,3=>true]);
check_handover($filtered===[['id'=>3]],'Outgoing officer is excluded');
check_handover(handover_filter_pool($mapped,2,[],[2=>true])===[],'No inactive-login fallback');
check_handover(handover_exact_preference($filtered,null,true,true)===$filtered,'Current handover can fall back from unusable exact rule');
check_handover(handover_exact_preference($filtered,null,true,false)===[],'Future routing cannot bypass unusable exact rule');
check_handover(handover_exact_preference($filtered,['id'=>4],true,true)===[['id'=>4]],'Valid exact replacement preferred');
echo "Officer handover input, load balancing and fallback checks passed.\n";
