<?php
declare(strict_types=1);
// Only inserts reviewed missing Stage 1 rules. Never changes complaints or other mappings.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$root=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
$opt=getopt('', ['expect-db:','source:','report:','dry-run','apply-reviewed','confirmed-roster:','pilot','limit:']);
$write=isset($opt['apply-reviewed']);
$source=$opt['source']??'';$report=$opt['report']??'';
$limit=isset($opt['limit'])&&is_string($opt['limit'])&&ctype_digit($opt['limit'])?(int)$opt['limit']:100;
if($root!=='d:/xampp/htdocs/smartcitytiruppur'||strtoupper(gethostname())!=='ICCCSERVER1'||
 ($opt['expect-db']??'')!=='smartcitytiruppur'||$write===isset($opt['dry-run'])||
 ($write&&($opt['confirmed-roster']??'')!=='2026-12-07')||$limit<1||$limit>500||
 !is_string($source)||!is_string($report)||
 !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\][A-Za-z0-9_-]+[/\\\\]database[/\\\\]migrations[/\\\\]2026_12_verified_allocation_and_officers\.sql$~iD',$source)||
 !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\][A-Za-z0-9_-]+\.csv$~iD',$report)){
 fwrite(STDERR,"Invalid LIVE arguments. Apply requires --confirmed-roster=2026-12-07 after responsibility verification. Limit 1-500.\n");exit(2);
}
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/officer-authority.php';
require_once dirname(__DIR__).'/includes/pdf-escalation-policy.php';
require_once dirname(__DIR__).'/includes/allocation-workspace.php';
$pdo=db();
if(DB_NAME!=='smartcitytiruppur'||!in_array(strtolower(DB_HOST),['localhost','127.0.0.1','::1'],true)||
 $pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||
 strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())!=='ICCCSERVER1'){
 fwrite(STDERR,"Wrong database.\n");exit(2);
}
function dr_key(array $v):string{return implode(':',array_map('intval',$v));}
function dr_rows(PDO $pdo,string $s,array $a=[]):array{$q=$pdo->prepare($s);$q->execute($a);return $q->fetchAll(PDO::FETCH_ASSOC);}
function dr_block(string $s,string $table):string{
 if(!preg_match('~INSERT INTO '.preg_quote(chr(96).$table.chr(96),'~').'\s*\([^;]+?\)\s*VALUES\s*(.*?);~s',$s,$m))throw new RuntimeException('Source identity block missing.');
 return $m[1];
}
$locked=false;$fh=null;$journal=null;
try{
 $s=file_get_contents($source);
 if(!is_string($s)||sha1('blob '.strlen($s)."\0".$s)!=='ac6da4c594c3b67e319ddc6e502eeefae1e92db3')throw new RuntimeException('Archived source does not match the pinned Git blob. Do not use a modified SQL file.');
 preg_match_all('~INSERT INTO department_allocations \(department_id,category_id,zone_id,ward_id,stage_no,officer_id,escalation_days,is_active\) VALUES\s*(.*?);~s',$s,$blocks);
 $matrix=[];foreach($blocks[1] as $block){
  preg_match_all('~\((\d+),(\d+),(\d+),(\d+),1,(\d+),(\d+),1\)~',$block,$m,PREG_SET_ORDER);
  foreach($m as $x){$v=array_map('intval',array_slice($x,1));$k=dr_key(array_slice($v,0,4));if(isset($matrix[$k]))throw new RuntimeException('Duplicate source context.');$matrix[$k]=$v;}
 }
 if(count($matrix)!==18000)throw new RuntimeException('Expected 18000 source rules.');
 $names=[];$cats=[];$depts=[];$wards=[];$quoted="'((?:''|[^'])*)'";
 preg_match_all("~\\((\\d+),\\s*".$quoted.",\\s*".$quoted."\\)~",dr_block($s,'_preflight_expected_officers'),$m,PREG_SET_ORDER);
 foreach($m as $x)$names[(int)$x[1]]=[str_replace("''","'",$x[2]),str_replace("''","'",$x[3])];
 preg_match_all("~\\((\\d+),\\s*(\\d+),\\s*".$quoted."\\)~",dr_block($s,'_preflight_expected_cats'),$m,PREG_SET_ORDER);
 foreach($m as $x)$cats[(int)$x[1]]=[(int)$x[2],str_replace("''","'",$x[3])];
 preg_match_all("~\\((\\d+),\\s*".$quoted."\\)~",dr_block($s,'_preflight_expected_depts'),$m,PREG_SET_ORDER);
 foreach($m as $x)$depts[(int)$x[1]]=str_replace("''","'",$x[2]);
 preg_match_all('~\((\d+),\s*(\d+)\)~',dr_block($s,'_preflight_expected_wards'),$m,PREG_SET_ORDER);
 foreach($m as $x)$wards[(int)$x[1]]=(int)$x[2];
 $fh=fopen($report,'rb');if(!$fh)throw new RuntimeException('Cannot open comparison report.');
 $header=fgetcsv($fh);
 if($header!==['department_id','category_id','zone_id','ward_id','department','category','ward','source_officer_id','source_officer_name','source_sla_days','live_exact_rules','review_state','open_complaints','open_initial_assignment_review_count','review_references'])throw new RuntimeException('Unexpected report header.');
 $seen=[];$plans=[];
 while(($row=fgetcsv($fh))!==false){
  if(count($row)!==15)throw new RuntimeException('Malformed report row.');
  foreach([0,1,2,3,7,9] as $i)if(!ctype_digit($row[$i]))throw new RuntimeException('Invalid numeric report field.');
  $v=array_map('intval',[$row[0],$row[1],$row[2],$row[3],$row[7],$row[9]]);
  $k=dr_key(array_slice($v,0,4));
  if(isset($seen[$k])||($matrix[$k]??null)!==$v)throw new RuntimeException('Report differs from pinned source.');
  $seen[$k]=true;
  if($row[11]!=='MISSING_EXACT_RULE_CANDIDATE')continue;
  if(isset($opt['pilot'])&&!in_array($k,['5:123:2:21','2:15:1:1'],true))continue;
  $plans[$k]=$v;
 }
 fclose($fh);$fh=null;
 if(count($seen)!==18000||!$plans)throw new RuntimeException('Complete report with eligible candidates required.');
 if(isset($opt['pilot'])&&count($plans)!==2)throw new RuntimeException('Both pilot contexts must be present.');
 $pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
 if($write){
  $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='department_allocations'")->fetchColumn();
  if(strtoupper((string)$engine)!=='INNODB')throw new RuntimeException('Transactional allocation table required.');
  $indexes=dr_rows($pdo,"SELECT INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='department_allocations' AND NON_UNIQUE=0 GROUP BY INDEX_NAME");
  if(!in_array('department_id,category_id,zone_id,ward_id,stage_no',array_column($indexes,'cols'),true))throw new RuntimeException('Expected unique allocation context index missing.');
  if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='department_allocations'")->fetchColumn()!==0)throw new RuntimeException('Allocation table triggers require review.');
  $locked=(int)$pdo->query("SELECT GET_LOCK('smartcity_dec07_rule_install',0)")->fetchColumn()===1;
  if(!$locked)throw new RuntimeException('Another rule installer is running.');
 }else $pdo->exec('SET TRANSACTION READ ONLY');
 $pdo->beginTransaction();
 $live=[];foreach(dr_rows($pdo,'SELECT department_id,category_id,zone_id,ward_id,officer_id,escalation_days,is_active FROM department_allocations WHERE stage_no=1') as $x)$live[dr_key([$x['department_id'],$x['category_id'],$x['zone_id'],$x['ward_id']])][]=$x;
 $existing=0;$blocked=0;$ready=[];$conflicts=[];
 foreach($plans as $k=>$v){
  [$dep,$cat,$zone,$ward,$oid,$days]=$v;
  $all=$live[$k]??[];
  if($all){
   if(count($all)===1&&(int)$all[0]['officer_id']===$oid&&(int)$all[0]['escalation_days']===$days&&(int)$all[0]['is_active']===1)$existing++;
   else{$blocked++;if(count($conflicts)<20)$conflicts[]=$k.': EXISTING_RULE';}
   continue;
  }
  if(count($ready)>=$limit)continue;
  $o=dr_rows($pdo,'SELECT officer_name,designation,is_active FROM officers WHERE id=?'.($write?' FOR UPDATE':''),[$oid])[0]??null;
  $c=dr_rows($pdo,'SELECT category_name,department_id FROM complaint_categories WHERE id=?',[$cat])[0]??null;
  $d=dr_rows($pdo,'SELECT department_name FROM departments WHERE id=?',[$dep])[0]??null;
  $p=pdf_policy_routing_ready($pdo,$cat);$step=$p?pdf_policy_stage($p,1):null;
  $reason=null;
  if(!$o||!$c||!$d||($names[$oid]??null)!==[$o['officer_name'],$o['designation']]||($cats[$cat]??null)!==[(int)$c['department_id'],$c['category_name']]||($depts[$dep]??null)!==$d['department_name']||($wards[$ward]??null)!==$zone)$reason='IDENTITY_CHANGED';
  elseif((int)$o['is_active']!==1||!valid_complaint_routing_context($pdo,$dep,$cat,$zone,$ward)||!$step||pdf_stage1_quarantined_reason($cat)!==null||(int)$step['period_days']!==$days)$reason='CONTEXT_OR_POLICY_CHANGED';
  elseif(!pdf_policy_role_matches((string)$step['role_label'],(string)$o['designation'])||!officer_stage_authorized($pdo,$cat,1,$oid,$dep,$ward))$reason='AUTHORITY_CHANGED';
  elseif(dr_rows($pdo,'SELECT id FROM department_allocations WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND stage_no=1'.($write?' FOR UPDATE':''),[$dep,$cat,$zone,$ward]))$reason='RULE_APPEARED';
  if($reason!==null){$blocked++;if(count($conflicts)<20)$conflicts[]=$k.': '.$reason;continue;}
  $ready[$k]=$v;
 }
 $inserted=[];
 if($write&&$ready){
  $journal='D:/xampp/backups/dec07-insert-'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';
  if(file_put_contents($journal,json_encode(['state'=>'prepared','source_blob'=>'ac6da4c594c3b67e319ddc6e502eeefae1e92db3','rules'=>array_values($ready)],JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('Cannot write prepared journal.');
  $ins=$pdo->prepare('INSERT INTO department_allocations(department_id,category_id,zone_id,ward_id,stage_no,officer_id,escalation_days,is_active) VALUES(?,?,?,?,1,?,?,1)');
  foreach($ready as $k=>$v){
   $ins->execute($v);$inserted[]=['id'=>(int)$pdo->lastInsertId(),'rule'=>$v];
   [$dep,$cat,$zone,$ward,$oid,$days]=$v;
   $preview=allocation_preview_initial($pdo,$dep,$cat,$zone,$ward);
   if($preview['state']!=='specialist'||(int)($preview['officer']['id']??0)!==$oid||(int)($preview['days']??0)!==$days||$preview['source']!=='Exact allocation rule')throw new RuntimeException('Post-insert preview mismatch: '.$k);
  }
 }
 if($write){
  if($journal!==null&&file_put_contents($journal,json_encode(['state'=>'pending_commit','inserted'=>$inserted],JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('Cannot record inserted rule IDs.');
  $pdo->commit();
  if($journal!==null&&file_put_contents($journal.'.committed','Committed '.date(DATE_ATOM),LOCK_EX)===false)fwrite(STDERR,"Commit succeeded but journal marker failed. Verify rule IDs.\n");
 }else $pdo->rollBack();
 echo json_encode(['mode'=>$write?'APPLY':'DRY RUN','selected_scope'=>count($plans),'already_matching'=>$existing,'blocked_checked'=>$blocked,'ready_this_batch'=>count($ready),'inserted'=>count($inserted),'remaining_not_installed'=>count($plans)-$existing-count($inserted),'first_blockers'=>$conflicts,'pilot_rules'=>isset($opt['pilot'])?array_values($ready):null,'journal'=>$journal],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
 echo "No complaint, assignment history, existing allocation rule, SMS or scheduler changed. Only new exact rules may have been inserted.\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,"Installer stopped: ".$e->getMessage()."\n");exit(1);}
finally{if(is_resource($fh))fclose($fh);if($locked)$pdo->query("SELECT RELEASE_LOCK('smartcity_dec07_rule_install')");}
