<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$root=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
if($root!=='d:/xampp/htdocs/smartcitytiruppur'||strtoupper(gethostname())!=='ICCCSERVER1'){
 fwrite(STDERR,"LIVE project and server required.\n");exit(2);
}
$opt=getopt('', ['expect-db:','source:','report:']);
$source=$opt['source']??'';$report=$opt['report']??'';
if(($opt['expect-db']??'')!=='smartcitytiruppur'||!is_string($source)||!is_string($report)||
 !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\][A-Za-z0-9_-]+[/\\\\]database[/\\\\]migrations[/\\\\]2026_12_verified_allocation_and_officers\.sql$~iD',$source)||
 !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\][A-Za-z0-9_-]+\.csv$~iD',$report)){
 fwrite(STDERR,"Use the archived December 7 source and a new CSV report in D:/xampp/backups.\n");exit(2);
}
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/officer-authority.php';
require_once dirname(__DIR__).'/includes/pdf-escalation-policy.php';
$pdo=db();
if(DB_NAME!=='smartcitytiruppur'||!in_array(strtolower(DB_HOST),['localhost','127.0.0.1','::1'],true)||
 $pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||
 strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())!=='ICCCSERVER1'){
 fwrite(STDERR,"Wrong database.\n");exit(2);
}
function dm07_key(array $v):string{return implode(':',array_map('intval',$v));}
function dm07_rows(PDO $p,string $s):array{return $p->query($s)->fetchAll(PDO::FETCH_ASSOC);}
function dm07_block(string $s,string $table):string{
 $table=chr(96).$table.chr(96);
 if(!preg_match('~INSERT INTO '.preg_quote($table,'~').'\s*\([^;]+?\)\s*VALUES\s*(.*?);~s',$s,$m))
   throw new RuntimeException('Source preflight block absent: '.$table);
 return $m[1];
}
function dm07_csv($f,array $r):void{
 foreach($r as &$v){if(is_string($v)&&preg_match('/^[=+@\-\t\r]/',$v))$v="'".$v;}unset($v);
 if(fputcsv($f,$r)===false)throw new RuntimeException('CSV write failed.');
}
$fh=null;
try{
 $s=file_get_contents($source);
 if(!is_string($s)||strlen($s)>2000000)throw new RuntimeException('Cannot read archived source.');
 // Parse data only. Never execute the source SQL.
 preg_match_all('~INSERT INTO department_allocations \(department_id,category_id,zone_id,ward_id,stage_no,officer_id,escalation_days,is_active\) VALUES\s*(.*?);~s',$s,$blocks);
 $matrix=[];
 foreach($blocks[1] as $block){
  preg_match_all('~\((\d+),(\d+),(\d+),(\d+),(\d+),(\d+),(\d+),(\d+)\)~',$block,$m,PREG_SET_ORDER);
  foreach($m as $row){
   $v=array_map('intval',array_slice($row,1));$key=dm07_key(array_slice($v,0,4));
   if($v[4]!==1||$v[7]!==1||isset($matrix[$key]))throw new RuntimeException('Unexpected source rule or duplicate context.');
   $matrix[$key]=$v;
  }
 }
 if(count($matrix)!==18000)throw new RuntimeException('Expected exactly 18,000 distinct Stage 1 source rules.');
 $expectedOfficers=[];$expectedCats=[];$expectedDepts=[];$expectedWards=[];
 $quoted="'((?:''|[^'])*)'";
 preg_match_all("~\\((\\d+),\\s*".$quoted.",\\s*".$quoted."\\)~",dm07_block($s,'_preflight_expected_officers'),$m,PREG_SET_ORDER);
 foreach($m as $x)$expectedOfficers[(int)$x[1]]=[str_replace("''","'",$x[2]),str_replace("''","'",$x[3])];
 preg_match_all("~\\((\\d+),\\s*(\\d+),\\s*".$quoted."\\)~",dm07_block($s,'_preflight_expected_cats'),$m,PREG_SET_ORDER);
 foreach($m as $x)$expectedCats[(int)$x[1]]=[(int)$x[2],str_replace("''","'",$x[3])];
 preg_match_all("~\\((\\d+),\\s*".$quoted."\\)~",dm07_block($s,'_preflight_expected_depts'),$m,PREG_SET_ORDER);
 foreach($m as $x)$expectedDepts[(int)$x[1]]=str_replace("''","'",$x[2]);
 preg_match_all('~\((\d+),\s*(\d+)\)~',dm07_block($s,'_preflight_expected_wards'),$m,PREG_SET_ORDER);
 foreach($m as $x)$expectedWards[(int)$x[1]]=(int)$x[2];
 if(count($expectedWards)!==60||count($expectedDepts)!==14||count($expectedCats)<300||count($expectedOfficers)<90)
  throw new RuntimeException('Incomplete source identity preflight data.');
 $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
 $officers=[];$cats=[];$wards=[];$depts=[];$zones=[];$rules=[];$deptMap=[];$catMap=[];$catAny=[];$wardMap=[];$wardAny=[];$revoked=[];$policy=[];$open=[];$current=[];
 foreach(dm07_rows($pdo,"SELECT id,officer_name,designation,is_active FROM officers") as $x)$officers[(int)$x['id']]=$x;
 foreach(dm07_rows($pdo,"SELECT id,department_id,category_name,is_active FROM complaint_categories") as $x)$cats[(int)$x['id']]=$x;
 foreach(dm07_rows($pdo,"SELECT id,ward_no,zone_id,is_active FROM wards") as $x)$wards[(int)$x['id']]=$x;
 foreach(dm07_rows($pdo,"SELECT id,department_name,is_active FROM departments") as $x)$depts[(int)$x['id']]=$x;
 foreach(dm07_rows($pdo,"SELECT id,is_active FROM zones") as $x)$zones[(int)$x['id']]=$x;
 foreach(dm07_rows($pdo,"SELECT department_id,category_id,zone_id,ward_id,officer_id,escalation_days,is_active FROM department_allocations WHERE stage_no=1") as $x)
  $rules[dm07_key([$x['department_id'],$x['category_id'],$x['zone_id'],$x['ward_id']])][]=$x;
 foreach(dm07_rows($pdo,"SELECT officer_id,department_id FROM officer_department_map") as $x)$deptMap[dm07_key([$x['officer_id'],$x['department_id']])]=true;
 foreach(dm07_rows($pdo,"SELECT officer_id,category_id FROM officer_category_map") as $x){$catMap[dm07_key([$x['officer_id'],$x['category_id']])]=true;$catAny[(int)$x['category_id']]=true;}
 foreach(dm07_rows($pdo,"SELECT officer_id,ward_id FROM officer_ward_map") as $x){$wardMap[dm07_key([$x['officer_id'],$x['ward_id']])]=true;$wardAny[(int)$x['officer_id']]=true;}
 foreach(dm07_rows($pdo,"SELECT officer_id,category_id FROM officer_stage_approvals WHERE stage_no=1 AND revoked_at IS NOT NULL") as $x)$revoked[dm07_key([$x['officer_id'],$x['category_id']])]=true;
 foreach(dm07_rows($pdo,"SELECT c.id,c.reference_no,c.department_id,c.category_id,c.zone_id,c.ward_id,c.assigned_officer_id,c.status
 FROM complaints c WHERE c.is_deleted=0 AND c.status NOT IN ('Closed','Resolved','Rejected')") as $x){
  $k=dm07_key([$x['department_id'],$x['category_id'],$x['zone_id'],$x['ward_id']]);$open[$k][]=$x;
 }
 foreach(dm07_rows($pdo,"SELECT c.id FROM complaints c WHERE c.is_deleted=0 AND c.status='Assigned'
 AND c.assigned_officer_id IS NOT NULL
 AND (SELECT COUNT(*) FROM complaint_assignments a WHERE a.complaint_id=c.id)=1
 AND EXISTS(SELECT 1 FROM complaint_assignments a WHERE a.complaint_id=c.id AND a.is_current=1 AND a.officer_id=c.assigned_officer_id)
 AND NOT EXISTS(SELECT 1 FROM complaint_escalations e WHERE e.complaint_id=c.id)
 AND EXISTS(SELECT 1 FROM complaint_status_history h WHERE h.complaint_id=c.id AND h.new_status='Assigned' AND h.changed_by IS NULL AND h.remarks LIKE 'Automatically allocated to %')") as $x)$current[(int)$x['id']]=true;
 $fh=fopen($report,'xb');if(!$fh)throw new RuntimeException('Choose a new CSV filename.');
 dm07_csv($fh,['department_id','category_id','zone_id','ward_id','department','category','ward','source_officer_id','source_officer_name','source_sla_days','live_exact_rules','review_state','open_complaints','open_initial_assignment_review_count','review_references']);
 $stats=[];$counts=[];$n=0;$reviewCount=0;
 foreach($matrix as $k=>$v){
  [$dep,$cat,$zone,$ward,$stage,$oid,$days]=$v;
  $o=$officers[$oid]??[];$c=$cats[$cat]??[];$d=$depts[$dep]??[];$w=$wards[$ward]??[];$z=$zones[$zone]??[];
  $expected=$expectedOfficers[$oid]??[];
  if(!array_key_exists($cat,$policy)){$p=pdf_policy_routing_ready($pdo,$cat);$policy[$cat]=$p?pdf_policy_stage($p,1):null;}
  $step=$policy[$cat];
  $all=$rules[$k]??[];$active=array_values(array_filter($all,fn($x)=>(int)$x['is_active']===1));
  $same=count($active)===1&&(int)$active[0]['officer_id']===$oid&&(int)$active[0]['escalation_days']===$days;
  $identity=count($expected)===2&&$expected[0]===($o['officer_name']??null)&&$expected[1]===($o['designation']??null)&&
     ($expectedCats[$cat]??null)===[(int)($c['department_id']??0),$c['category_name']??null]&&
     isset($expectedDepts[$dep])&&$expectedDepts[$dep]===($d['department_name']??null)&&
     ($expectedWards[$ward]??null)===$zone&&(int)($w['zone_id']??0)===$zone&&(int)($c['department_id']??0)===$dep;
  if(!$identity)$state='REVIEW_IDENTITY_OR_CONTEXT';
  elseif((int)($o['is_active']??0)!==1||(int)($c['is_active']??0)!==1||(int)($d['is_active']??0)!==1||(int)($w['is_active']??0)!==1||(int)($z['is_active']??0)!==1)$state='REVIEW_INACTIVE';
  elseif(!$step||pdf_stage1_quarantined_reason($cat)!==null||(int)$step['period_days']!==$days)$state='REVIEW_POLICY_OR_SLA';
  elseif(isset($revoked[dm07_key([$oid,$cat])])||officer_stage_is_test_or_operator($oid,(string)$o['officer_name'])||
    officer_stage_forbidden_title((string)$o['designation'],1,$oid,(string)$o['officer_name'])||
    !pdf_policy_role_matches((string)$step['role_label'],(string)$o['designation']))$state='REVIEW_AUTHORITY_OR_ROLE';
  elseif($same)$state='EXACT_RULE_MATCH';
  elseif($all)$state='REVIEW_EXISTING_RULE';
  elseif(!isset($deptMap[dm07_key([$oid,$dep])])||
    (isset($catAny[$cat])&&!isset($catMap[dm07_key([$oid,$cat])]))||
    (!isset($wardMap[dm07_key([$oid,$ward])])&&(isset($wardAny[$oid])||officer_role_requires_ward_scope((string)$step['role_label']))))$state='REVIEW_CURRENT_SCOPE';
  else $state='MISSING_EXACT_RULE_CANDIDATE';
  $refs=[];foreach($open[$k]??[] as $x){if(isset($current[(int)$x['id']])&&(int)$x['assigned_officer_id']!==$oid)$refs[]=$x['reference_no'];}
  $reviewCount+=count($refs);
  $cnt=count($open[$k]??[]);$stats[$state]=($stats[$state]??0)+1;$counts[$state]=($counts[$state]??0)+$cnt;
  dm07_csv($fh,[$dep,$cat,$zone,$ward,$d['department_name']??'',$c['category_name']??'',$w['ward_no']??'',$oid,$expected[0]??'',$days,json_encode($all),$state,$cnt,count($refs),implode(';',$refs)]);
  if(++$n%3000===0)echo "Checked {$n} source rules\n";
 }
 fclose($fh);$fh=null;$pdo->rollBack();
 echo json_encode(['source_rules'=>$n,'rule_review_counts'=>$stats,'open_complaints_by_review_state'=>$counts,'initial_assignment_difference_review_count'=>$reviewCount,
  'open_complaints_outside_source_matrix'=>array_sum(array_map('count',array_diff_key($open,$matrix))),
  'live_stage1_contexts_outside_source_matrix'=>count(array_diff_key($rules,$matrix)),
  'report'=>$report],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
 echo "READ ONLY. Source SQL was parsed, not executed. No assignments or rules changed.\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,"Comparison stopped: ".$e->getMessage()."\n");exit(1);}
finally{if(is_resource($fh))fclose($fh);}
