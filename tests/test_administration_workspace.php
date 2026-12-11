<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/administration-workspace.php';
require_once __DIR__.'/../includes/administration-safety.php';
function adm_check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$old=['a'=>true,'b'=>false,'legacy'=>true];
adm_check(administration_permission_choices($old,['a','b','c'],['a'=>'inherit','b'=>'deny','c'=>'allow'])===['b'=>false,'legacy'=>true,'c'=>true],'inherit and explicit overrides');
$rejected=false;try{administration_permission_choices([],['x'],[]);}catch(RuntimeException $e){$rejected=true;}adm_check($rejected,'missing choice rejected');
adm_check(count(administration_links('officers'))===5,'officer tasks');
adm_check(count(administration_links('settings'))>=8,'settings tasks');
adm_check(administration_role_description('Field Officer')!==administration_role_description('Super Admin'),'different roles');
echo "PASS: administration task catalog, role descriptions and inherited permissions. Database-dependent safety tests still required.\n";
