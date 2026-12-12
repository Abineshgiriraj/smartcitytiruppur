<?php
declare(strict_types=1);
require_once __DIR__.'/officer-handover.php';
// Local-only first activation release. Never enable on a shared/live database.
function igc_apply_local():bool{
 $root=strtolower(str_replace('\\','/',(string)realpath(__DIR__.'/..')));
 return $root==='d:/xampp/htdocs/test/smartcitytiruppur'
  && defined('APP_ENV')&&APP_ENV==='local'
  && defined('BASE_URL')&&BASE_URL==='/test/smartcitytiruppur'
  && defined('DB_HOST')&&in_array(DB_HOST,['127.0.0.1','localhost'],true)
  && in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true);
}

/** Live approval uses the same browser workflow, only inside an operator-opened
 * maintenance window. A marker is not proof of writer isolation. */
function igc_live_window_valid($data,int $now):bool{
 return is_array($data)&&($data['server']??null)==='ICCCSERVER1'
  &&($data['database']??null)==='smartcitytiruppur'
  &&is_int($data['expires']??null)&&$data['expires']>$now&&$data['expires']<=$now+3600
  &&($data['writers_isolated']??null)===true&&($data['backup_verified']??null)===true
  &&($data['integration_verified']??null)===true
  &&is_string($data['window_id']??null)&&preg_match('/^[a-f0-9]{32}$/D',$data['window_id'])===1;
}
/** Allow the actual production HTTPS site as well as the existing server browser.
 * The host is a route constraint, not authentication. The controller still
 * requires Super Admin, permissions, CSRF and a window-bound reviewed plan.
 * Do not trust arbitrary client-supplied X-Forwarded-* headers for TLS. */
function igc_live_request_allowed(array $server,string $sapi):bool{
 if(in_array($sapi,['cli','phpdbg'],true))return false;
 if(in_array($server['REMOTE_ADDR']??'',['127.0.0.1','::1'],true))return true;
 $host=strtolower((string)($server['HTTP_HOST']??''));
 $https=in_array(strtolower((string)($server['HTTPS']??'')),['on','1'],true)
  ||strtolower((string)($server['REQUEST_SCHEME']??''))==='https';
 return $https&&in_array($host,['thiranmigutiruppur.com','thiranmigutiruppur.com:443'],true);
}
function igc_live_window(PDO $pdo):?string{
 if(!igc_live_request_allowed($_SERVER,PHP_SAPI))return null;
 $root=strtolower(str_replace('\\','/',(string)realpath(__DIR__.'/..')));
 if($root!=='d:/xampp/htdocs/smartcitytiruppur'||strtoupper((string)gethostname())!=='ICCCSERVER1'||!defined('DB_HOST')||!in_array(DB_HOST,['127.0.0.1','localhost'],true))return null;
 $path='D:/SmartCity_Deploy_Staging/ICCC_Activation_Window.json';
 clearstatcache(true,$path);
 if(!is_file($path)||!is_readable($path)||filesize($path)>4096)return null;
 $raw=@file_get_contents($path);
 if($raw===false)return null;
 $data=json_decode($raw,true);
 if(!igc_live_window_valid($data,time()))return null;
 $db=$pdo->query('SELECT @@hostname AS host,DATABASE() AS db')->fetch(PDO::FETCH_ASSOC);
 if(strtoupper((string)$db['host'])!=='ICCCSERVER1'||$db['db']!=='smartcitytiruppur')return null;
 return $data['window_id'];
}
function igc_live_browser_guard(PDO $pdo,string $window):void{
 $current=igc_live_window($pdo);
 if($current===null||!hash_equals($current,$window))throw new RuntimeException('Approved live maintenance window is closed or changed. Validate again.');
 // Defense in depth; external clients and all other web/API/cron writers must
 // already be isolated. An empty process list alone cannot establish this.
 if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID<>CONNECTION_ID() AND DB=DATABASE()")->fetchColumn()!==0)
  throw new RuntimeException('Other database sessions are connected. Isolate all writers before applying.');
}

function igc_apply_ready(PDO $pdo):bool{
 // Fail closed if legacy tables cannot participate in the same transaction.
 $tables="'iccc_configuration_activations','officer_transfers','officer_transfer_complaints','department_allocations','complaints','complaint_assignments','complaint_status_history','complaint_escalations','officers','users','officer_department_map','officer_category_map','officer_ward_map','officer_stage_approvals'";
 if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($tables) AND ENGINE='InnoDB'")->fetchColumn()!==14)return false;
 $keys=$pdo->query("SELECT INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='department_allocations' AND NON_UNIQUE=0 GROUP BY INDEX_NAME")->fetchAll(PDO::FETCH_COLUMN,1);
 if(!in_array('department_id,category_id,zone_id,ward_id,stage_no',$keys,true))return false;
 // Unreviewed triggers could have wider side effects than this transaction plan.
 if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('iccc_configuration_activations','officer_transfers','officer_transfer_complaints','department_allocations','complaints','complaint_assignments','complaint_status_history')")->fetchColumn()!==0)return false;
 return true;
}
function igc_max_rule_options():int{return 3000;}
/** One JSON field avoids PHP max_input_vars silently dropping selected checkboxes. */
function igc_decode_selection($raw):array{
 if(!is_string($raw)||$raw===''||strlen($raw)>512000)throw new RuntimeException('Invalid or missing selection. Refresh and select rules again.');
 try{$keys=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}catch(JsonException $e){throw new RuntimeException('Invalid selection. Refresh and select rules again.');}
 if(!is_array($keys)||!array_is_list($keys)||!$keys||count($keys)>igc_max_rule_options())throw new RuntimeException('Select 1–'.igc_max_rule_options().' exact rule options.');
 foreach($keys as $k)if(!is_string($k)||$k===''||strlen($k)>128)throw new RuntimeException('Invalid rule selection.');
 return $keys;
}
function igc_slot_key(array $r):string{
 return implode(':',array_map('intval',[$r['department_id'],$r['category_id'],$r['zone_id'],$r['ward_id'],1]));
}
function igc_slot_options(PDO $pdo,array $scopes):array{
 $options=[];$people=[];$categories=[];$wards=[];
 foreach(handover_query($pdo,"SELECT o.id,o.officer_name,o.designation FROM officers o JOIN users u ON u.id=o.user_id WHERE o.is_active=1 AND u.is_active=1 AND u.role IN ('Officer','Field Officer')") as $r)$people[(int)$r['id']]=$r;
 foreach(handover_query($pdo,"SELECT w.id,w.ward_no,w.zone_id,z.zone_no FROM wards w JOIN zones z ON z.id=w.zone_id WHERE w.is_active=1 AND z.is_active=1") as $w){
  if(preg_match('/\d+/',$w['ward_no'],$wn)&&preg_match('/\d+/',$w['zone_no'],$zn))$wards[(int)$zn[0].':'.(int)$wn[0]][]=$w;
 }
 $q=$pdo->prepare("SELECT c.id category_id,c.category_name,d.id department_id,d.department_name FROM complaint_categories c JOIN departments d ON d.id=c.department_id AND d.is_active=1 JOIN officer_department_map dm ON dm.department_id=d.id AND dm.officer_id=? WHERE c.is_active=1 AND (NOT EXISTS(SELECT 1 FROM officer_category_map a WHERE a.category_id=c.id) OR EXISTS(SELECT 1 FROM officer_category_map a WHERE a.category_id=c.id AND a.officer_id=?)) ORDER BY d.department_name,c.category_name,c.id");
 foreach($scopes as $idx=>$s){
  $oid=(int)$s['officer_id'];$o=$people[$oid]??null;if(!$o||!$s['missing'])continue;
  if(!isset($categories[$oid])){$q->execute([$oid,$oid]);$categories[$oid]=$q->fetchAll(PDO::FETCH_ASSOC);}
  foreach($categories[$oid] as $cat){
   if(!in_array($cat['department_name'],$s['departments'],true))continue;
   $cid=(int)$cat['category_id'];$policy=pdf_policy_routing_ready($pdo,$cid);$step=$policy?pdf_policy_stage($policy,1):null;
   if(!$step||(int)$step['period_days']<=0||pdf_stage1_quarantined_reason($cid)!==null||officer_stage_forbidden_title($o['designation'],1,$oid,$o['officer_name'])||!pdf_policy_role_matches($step['role_label'],$o['designation']))continue;
   foreach($s['missing'] as $wn){
    $ws=$wards[$s['zone'].':'.$wn]??[];if(count($ws)!==1)continue;$w=$ws[0];
    $slot=$cat+['zone_id'=>(int)$w['zone_id'],'ward_id'=>(int)$w['id'],'zone_no'=>$w['zone_no'],'ward_no'=>$w['ward_no'],'new_officer_id'=>$oid,'name'=>$o['officer_name'],'designation'=>$o['designation'],'source_row'=>(int)$idx,'department_provisional'=>(bool)$s['department_inferred']];
    $key=igc_slot_key($slot).':'.$oid;$options[$key]=$slot;
    if(count($options)>igc_max_rule_options())throw new RuntimeException('Too many exact rule options. Compare smaller files.');
   }
  }
 }
 ksort($options);return $options;
}
function igc_select_slots(array $options,$keys):array{
 if(!is_array($keys)||!array_is_list($keys)||!$keys||count($keys)>igc_max_rule_options())throw new RuntimeException('Select 1–'.igc_max_rule_options().' exact rule options.');
 $slots=[];$seen=[];
 foreach($keys as $key){
  if(!is_string($key)||!isset($options[$key]))throw new RuntimeException('Unknown or expired rule option.');
  $r=$options[$key];$k=igc_slot_key($r);
  if(isset($seen[$k]))throw new RuntimeException('Conflicting or repeated selection for '.$k.' ('.($r['category_name']??'category').' / '.($r['ward_no']??'ward').'). Select only one officer per exact rule. Nothing applied.');
  $seen[$k]=true;$slots[$k]=$r;
 }
 ksort($slots);return array_values($slots);
}
function igc_activation_plan(PDO $pdo,array $slots,bool $lock=false):array{
 $rules=[];$items=[];$higher=[];$blocked=[];
 $active=[];
 foreach(handover_query($pdo,"SELECT o.id,o.officer_name,o.designation FROM officers o JOIN users u ON u.id=o.user_id WHERE o.is_active=1 AND u.is_active=1 AND u.role IN ('Officer','Field Officer')") as $o)$active[(int)$o['id']]=$o;
 foreach($slots as $r){
  $d=(int)$r['department_id'];$c=(int)$r['category_id'];$z=(int)$r['zone_id'];$w=(int)$r['ward_id'];$o=(int)$r['new_officer_id'];$key=igc_slot_key($r);
  $person=$active[$o]??null;$policy=pdf_policy_routing_ready($pdo,$c);$step=$policy?pdf_policy_stage($policy,1):null;
  $days=(int)($step['period_days']??0);
  $maps=handover_query($pdo,'SELECT EXISTS(SELECT 1 FROM officer_department_map WHERE officer_id=? AND department_id=?) AS dept, EXISTS(SELECT 1 FROM officer_category_map WHERE category_id=?) AS any_cat, EXISTS(SELECT 1 FROM officer_category_map WHERE officer_id=? AND category_id=?) AS cat, EXISTS(SELECT 1 FROM officer_stage_approvals WHERE officer_id=? AND category_id=? AND stage_no=1 AND revoked_at IS NOT NULL) AS revoked',[$o,$d,$c,$o,$c,$o,$c])[0];
  if(!$person||!valid_complaint_routing_context($pdo,$d,$c,$z,$w)||!$step||$days<1||pdf_stage1_quarantined_reason($c)!==null||officer_stage_forbidden_title($person['designation'],1,$o,$person['officer_name'])||!pdf_policy_role_matches($step['role_label'],$person['designation'])||!(int)$maps['dept']||((int)$maps['any_cat']&&!(int)$maps['cat'])||(int)$maps['revoked']){
   $blocked[]=$key.': current policy, identity, mapping or authority check failed.';continue;
  }
  if($person['officer_name']!==$r['name']||$person['designation']!==$r['designation']){$blocked[]=$key.': officer details changed; re-upload.';continue;}
  $prior=handover_query($pdo,'SELECT id,officer_id,escalation_days,is_active FROM department_allocations WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND stage_no=1'.($lock?' FOR UPDATE':''),[$d,$c,$z,$w]);
  if(count($prior)>1){$blocked[]=$key.': duplicate exact rules.';continue;}
  if($prior&&(int)$prior[0]['is_active']===1&&(int)$prior[0]['escalation_days']!==$days){$blocked[]=$key.': old exact SLA conflicts with approved policy.';continue;}
  $rule=$r+['prior'=>$prior[0]??null,'days'=>$days,'required_role'=>$step['role_label']];
  $hasTransfer=false;
  $cases=handover_query($pdo,"SELECT id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,zone_id,ward_id,created_at,due_at FROM complaints WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND is_deleted=0 AND status NOT IN ('Resolved','Closed','Rejected') ORDER BY id".($lock?' FOR UPDATE':''),[$d,$c,$z,$w]);
  foreach($cases as $case){
   $cid=(int)$case['id'];$stage=complaint_last_stage($pdo,$cid);
   if($stage>=2&&$stage<=6){$higher[$cid]=['id'=>$cid,'reference_no'=>$case['reference_no'],'stage'=>$stage,'officer'=>(int)$case['assigned_officer_id'],'due_at'=>$case['due_at']];continue;}
   if($stage!==1||!in_array($case['status'],['Registered','Assigned','Acknowledged','In Progress','Reopened'],true)||!(int)$case['assigned_officer_id']){$blocked[]=$case['reference_no'].': missing assignment or unsupported status/stage.';continue;}
   try{
    $ctx=handover_current_context($pdo,$case);
    if($ctx['stage']!==1||$ctx['intake'])throw new RuntimeException('Intake or non-Level-1 case requires separate review.');
    if((int)$case['assigned_officer_id']!==$o){$items[$cid]=['case'=>$case,'ctx'=>$ctx,'target'=>$o,'name'=>$person['officer_name']];$hasTransfer=true;}
   }catch(RuntimeException $e){$blocked[]=$case['reference_no'].': '.$e->getMessage();}
   if(count($items)>1000)throw new RuntimeException('Too many pending transfers; select fewer exact rules.');
  }
  if($hasTransfer||!$prior||(int)$prior[0]['is_active']!==1||(int)$prior[0]['officer_id']!==$o)$rules[]=$rule;
 }
 ksort($items);ksort($higher);
 return ['rules'=>$rules,'items'=>array_values($items),'higher'=>array_values($higher),'blocked'=>$blocked];
}
function igc_activation_fingerprint(array $plan):string{return hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}
function igc_activation_apply(PDO $pdo,array $slots,string $fingerprint,string $reference,int $actor,?string $liveWindow=null):int{
 if($liveWindow!==null)igc_live_browser_guard($pdo,$liveWindow);
 elseif(!igc_apply_local())throw new RuntimeException('Activation unavailable outside approved maintenance.');
 if(!igc_apply_ready($pdo))throw new RuntimeException('Required activation migrations unavailable.');
 if($actor<1||mb_strlen($reference)<8||mb_strlen($reference)>255)throw new RuntimeException('Enter a valid order reference.');
 if((int)$pdo->query("SELECT GET_LOCK('smartcity_pdf_escalation',5)")->fetchColumn()!==1)throw new RuntimeException('Escalation worker is busy. Preview again.');
 try{
  $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$pdo->beginTransaction();
  if($liveWindow!==null){
   igc_live_browser_guard($pdo,$liveWindow);
   $approver=handover_query($pdo,"SELECT id FROM users WHERE id=? AND role='Super Admin' AND is_active=1 FOR UPDATE",[$actor]);
   if(count($approver)!==1)throw new RuntimeException('Approval requires an active Super Admin.');
  }
  handover_query($pdo,'SELECT id FROM officers WHERE is_active=1 ORDER BY id FOR UPDATE');
  $plan=igc_activation_plan($pdo,$slots,true);
  if(!$plan['rules']||$plan['blocked']||!hash_equals($fingerprint,igc_activation_fingerprint($plan)))throw new RuntimeException('Preview changed or blocked. No changes saved. Validate again.');
  $at=(string)$pdo->query('SELECT NOW()')->fetchColumn();
  $pdo->prepare('INSERT INTO iccc_configuration_activations(order_reference,approved_by,applied_at,plan_json) VALUES(?,?,?,?)')->execute([$reference,$actor,$at,json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
  $batch=(int)$pdo->lastInsertId();
  // Exact Level 1 routing only. No general map, designation, category or SLA modification.
  $up=$pdo->prepare('INSERT INTO department_allocations(department_id,category_id,zone_id,ward_id,stage_no,officer_id,escalation_days,is_active) VALUES(?,?,?,?,1,?,?,1) ON DUPLICATE KEY UPDATE officer_id=VALUES(officer_id),escalation_days=VALUES(escalation_days),is_active=1,updated_at=NOW()');
  foreach($plan['rules'] as $r){
   $up->execute([$r['department_id'],$r['category_id'],$r['zone_id'],$r['ward_id'],$r['new_officer_id'],$r['days']]);
   $verify=handover_query($pdo,'SELECT officer_id,escalation_days,is_active FROM department_allocations WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND stage_no=1',[$r['department_id'],$r['category_id'],$r['zone_id'],$r['ward_id']]);
   if(count($verify)!==1||(int)$verify[0]['officer_id']!==(int)$r['new_officer_id']||(int)$verify[0]['escalation_days']!==(int)$r['days']||(int)$verify[0]['is_active']!==1)throw new RuntimeException('Exact rule write verification failed.');
   if(!officer_stage_authorized($pdo,(int)$r['category_id'],1,(int)$r['new_officer_id'],(int)$r['department_id'],(int)$r['ward_id']))throw new RuntimeException('Post-write routing authority failed.');
  }
  $transfers=[];
  foreach($plan['items'] as $item){
   $c=$item['case'];$ctx=$item['ctx'];$source=(int)$c['assigned_officer_id'];$target=$item['target'];$cid=(int)$c['id'];
   if(!isset($transfers[$source])){
    $pdo->prepare("INSERT INTO officer_transfers(source_officer_id,reason,remarks,method,selection_scope,disposition,approved_by,created_at,routing_changes) VALUES(?,'Ward Transfer',?,'automatic','selected','keep',?,?,?)")->execute([$source,'ICCC activation #'.$batch.' / '.$reference,$actor,$at,json_encode(['activation_id'=>$batch],JSON_THROW_ON_ERROR)]);
    $transfers[$source]=(int)$pdo->lastInsertId();
   }
   $q=$pdo->prepare('UPDATE complaint_assignments SET is_current=0,unassigned_at=? WHERE id=? AND complaint_id=? AND officer_id=? AND is_current=1');$q->execute([$at,$ctx['assignment_id'],$cid,$source]);if($q->rowCount()!==1)throw new RuntimeException('Assignment changed.');
   $pdo->prepare('INSERT INTO complaint_assignments(complaint_id,officer_id,assigned_by,assigned_at,is_current) VALUES(?,?,?,?,1)')->execute([$cid,$target,$actor,$at]);$new=(int)$pdo->lastInsertId();
   $q=$pdo->prepare('UPDATE complaints SET assigned_officer_id=?,updated_at=? WHERE id=? AND assigned_officer_id=? AND is_deleted=0 AND status=? AND due_at <=> ?');$q->execute([$target,$at,$cid,$source,$c['status'],$c['due_at']]);if($q->rowCount()!==1)throw new RuntimeException('Complaint changed.');
   $pdo->prepare('INSERT INTO officer_transfer_complaints(transfer_id,complaint_id,previous_officer_id,new_officer_id,previous_assignment_id,new_assignment_id,original_status,escalation_stage,original_stage_started_at,original_due_at,transferred_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$transfers[$source],$cid,$source,$target,$ctx['assignment_id'],$new,$c['status'],$ctx['stage'],$ctx['start'],$c['due_at'],$at]);
   $pdo->prepare('INSERT INTO complaint_status_history(complaint_id,old_status,new_status,remarks,changed_by,changed_at) VALUES(?,?,?,?,?,?)')->execute([$cid,$c['status'],$c['status'],'ICCC configuration handover #'.$batch.'. Stage and deadline preserved.',$actor,$at]);
  }
  if($liveWindow!==null){
   foreach($plan['items'] as $item){
    $c=$item['case'];$cid=(int)$c['id'];$target=(int)$item['target'];
    $fresh=handover_query($pdo,'SELECT assigned_officer_id,status,created_at,due_at,is_deleted FROM complaints WHERE id=?',[$cid])[0]??null;
    $assignment=handover_query($pdo,'SELECT officer_id FROM complaint_assignments WHERE complaint_id=? AND is_current=1',[$cid]);
    if(!$fresh||(int)$fresh['assigned_officer_id']!==$target||$fresh['status']!==$c['status']||$fresh['created_at']!==$c['created_at']||$fresh['due_at']!==$c['due_at']||(int)$fresh['is_deleted']!==0||complaint_last_stage($pdo,$cid)!==1||count($assignment)!==1||(int)$assignment[0]['officer_id']!==$target)throw new RuntimeException('Post-handover invariant failed.');
   }
   igc_live_browser_guard($pdo,$liveWindow);
  }
  $pdo->commit();return $batch;
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{$pdo->query("SELECT RELEASE_LOCK('smartcity_pdf_escalation')");}
}
