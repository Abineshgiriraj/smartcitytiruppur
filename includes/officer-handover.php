<?php
declare(strict_types=1);
require_once __DIR__.'/officer-handover-proof.php';

function handover_reasons(): array {
    return ['Department Transfer','Zone Transfer','Ward Transfer','Promotion','Retirement','Resignation',
        'Suspension','Temporary Leave','Officer Replacement','Workload Redistribution','Incorrect Allocation','Return to Duty','Other'];
}
function handover_requires_departure(string $reason):bool {
    return in_array($reason,['Retirement','Resignation','Suspension'],true);
}
function handover_rows(PDO $pdo,int $source,bool $lock=false):array {
    $q=$pdo->prepare("SELECT c.id,c.reference_no,c.status,c.department_id,c.category_id,c.zone_id,c.ward_id,
        c.assigned_officer_id,c.due_at,c.created_at
        FROM complaints c WHERE c.assigned_officer_id=? AND c.is_deleted=0
        AND c.status NOT IN ('Resolved','Closed','Rejected') ORDER BY c.id".($lock?' FOR UPDATE':''));
    $q->execute([$source]);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function handover_query(PDO $pdo,string $sql,array $args=[]):array {
    $q=$pdo->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function handover_schema_ready(PDO $pdo):bool {
    try {
        $pdo->query('SELECT id FROM officer_transfers LIMIT 0');
        $pdo->query('SELECT id FROM officer_transfer_complaints LIMIT 0');
        return true;
    }catch(PDOException $e){if((string)$e->getCode()==='42S02')return false;throw $e;}
}
function handover_input(array $input):array {
    $reason=(string)($input['reason']??'');
    $method=(string)($input['method']??'');
    $scope=(string)($input['scope']??'');
    $disposition=(string)($input['disposition']??'keep');
    if(!in_array($reason,handover_reasons(),true)||!in_array($method,['single','multiple','automatic'],true)
       ||!in_array($scope,['all','selected','filtered'],true)||!in_array($disposition,['keep','disable'],true))
        throw new InvalidArgumentException('Choose a valid reason, method, scope and account action.');
    if(handover_requires_departure($reason)){$scope='all';$disposition='disable';}
    if($disposition==='disable'&&$scope!=='all')throw new InvalidArgumentException('Disabling an officer requires all pending complaints.');
    $ids=static function($value):array {
        if(!is_array($value))return [];
        $out=array_values(array_unique(array_filter(array_map('intval',$value),static fn($n)=>$n>0)));
        sort($out,SORT_NUMERIC);return $out;
    };
    $targets=$method==='automatic'?[]:$ids($input['targets']??[]);
    if(($method==='single'&&count($targets)!==1)||($method==='multiple'&&count($targets)<2))
        throw new InvalidArgumentException('Choose one or at least two replacement officers, as appropriate.');
    $filters=[];
    foreach(['department_id','category_id','zone_id','ward_id'] as $f)$filters[$f]=max(0,(int)($input[$f]??0));
    if($scope==='filtered'&&!array_filter($filters))throw new InvalidArgumentException('Choose at least one complaint filter.');
    $selected=$ids($input['ids']??[]);
    if($scope==='selected'&&!$selected)throw new InvalidArgumentException('Select at least one complaint.');
    $source=(int)($input['source']??0);
    if($source<1||in_array($source,$targets,true))throw new InvalidArgumentException('Choose a different outgoing and replacement officer.');
    return ['source'=>$source,'reason'=>$reason,'method'=>$method,'scope'=>$scope,'disposition'=>$disposition,
        'targets'=>$targets,'ids'=>$selected,'filters'=>$filters,'remarks'=>mb_substr(trim((string)($input['remarks']??'')),0,500)];
}
function handover_current_context(PDO $pdo,array $c):array {
    $id=(int)$c['id'];$old=(int)$c['assigned_officer_id'];
    $history=handover_query($pdo,'SELECT id,officer_id,assigned_at FROM complaint_assignments
        WHERE complaint_id=? AND is_current=1 ORDER BY id DESC LIMIT 2',[$id]);
    if(count($history)!==1||(int)$history[0]['officer_id']!==$old)
        throw new RuntimeException('Current assignment history requires reconciliation.');
    $last=handover_query($pdo,'SELECT level_no,officer_id,escalated_at FROM complaint_escalations
        WHERE complaint_id=? ORDER BY escalated_at DESC,id DESC LIMIT 1',[$id])[0]??null;
    $stage=$last?(int)$last['level_no']:1;
    if($stage<1||$stage>6)throw new RuntimeException('Invalid escalation stage.');
    $proof=officer_handover_proof($pdo,$c,$stage,$last);
    if($last&&(int)$last['officer_id']!==$old&&!$proof)
        throw new RuntimeException('Escalation history requires reconciliation before transfer.');
    $start=$proof?$proof['original_stage_started_at']:($last?$last['escalated_at']:$history[0]['assigned_at']);
    if(!valid_complaint_routing_context($pdo,(int)$c['department_id'],(int)$c['category_id'],(int)$c['zone_id'],(int)$c['ward_id']))
        throw new RuntimeException('Invalid department/category or ward/zone.');
    if(empty($c['due_at'])) {
        if($stage!==1||$last)throw new RuntimeException('Escalated complaint has no stage deadline.');
        return ['assignment_id'=>(int)$history[0]['id'],'stage'=>1,'start'=>$start,'intake'=>true];
    }
    $policy=pdf_policy_routing_ready($pdo,(int)$c['category_id']);
    $step=$policy?pdf_policy_stage($policy,$stage):null;
    if(!$step||(int)$step['period_days']<=0)throw new RuntimeException('PDF stage policy is missing or invalid.');
    $expected=(new DateTimeImmutable($start))->modify('+'.(int)$step['period_days'].' days')->getTimestamp();
    if(abs($expected-(new DateTimeImmutable((string)$c['due_at']))->getTimestamp())>120)
        throw new RuntimeException('Existing deadline is not aligned with the original PDF stage; review first.');
    return ['assignment_id'=>(int)$history[0]['id'],'stage'=>$stage,'start'=>$start,'intake'=>false];
}
/**
 * A manual handover is not a new automatic allocation. The administrator can
 * choose any independently authorized stage holder; another officer's exact
 * allocation rule still controls new registrations and automatic routing.
 */
function handover_manual_review(PDO $pdo,array $c,int $stage,int $id,array $activeLogins):array {
    $department=(int)$c['department_id'];$category=(int)$c['category_id'];$ward=(int)$c['ward_id'];
    $o=handover_query($pdo,'SELECT id,officer_name,designation,is_active FROM officers WHERE id=?',[$id])[0]??null;
    $label=$o?($o['officer_name'].' (#'.$id.')'):'Officer #'.$id;
    $deny=static fn(string $reason):array=>['candidate'=>null,'reason'=>$label.': '.$reason];
    if(!$o||!isset($activeLogins[$id])||(int)$o['is_active']!==1)return $deny('Active officer record and personal officer login are required.');
    if(!valid_complaint_routing_context($pdo,$department,$category,(int)$c['zone_id'],$ward))
        return $deny('Invalid complaint department/category or zone/ward.');
    if(pdf_stage1_quarantined_reason($category)!==null)return $deny('Category is quarantined for manual policy review.');
    $policy=pdf_policy_routing_ready($pdo,$category);
    $step=$policy?pdf_policy_stage($policy,$stage):null;
    if(!$step)return $deny('PDF policy or current stage is missing.');
    $required=(string)$step['role_label'];$title=(string)$o['designation'];
    $exact=has_verified_exact_allocation_rule($pdo,$department,$category,$ward,$stage,$id);
    if($exact){
        $rule=handover_query($pdo,'SELECT escalation_days FROM department_allocations
          WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND stage_no=? AND officer_id=? AND is_active=1',
          [$department,$category,(int)$c['zone_id'],$ward,$stage,$id])[0]??null;
        if(!$rule||(int)$rule['escalation_days']!==(int)$step['period_days'])
            return $deny('Exact allocation rule deadline conflicts with the PDF stage.');
    }
    if(officer_stage_authorized($pdo,$category,$stage,$id,$department,$ward)){
        $mapped=handover_query($pdo,'SELECT 1 AS found FROM officer_ward_map WHERE officer_id=? AND ward_id=? LIMIT 1',[$id,$ward]);
        $o['ward_rank']=$mapped||$exact?0:1;
        return ['candidate'=>$o,'reason'=>''];
    }
    // Explain the same checks the authority guard enforces; do not override it.
    $maps=handover_query($pdo,'SELECT
        EXISTS(SELECT 1 FROM officer_department_map WHERE officer_id=? AND department_id=?) AS dept,
        EXISTS(SELECT 1 FROM officer_category_map WHERE officer_id=? AND category_id=?) AS category,
        EXISTS(SELECT 1 FROM officer_category_map WHERE category_id=?) AS category_required,
        EXISTS(SELECT 1 FROM officer_ward_map WHERE officer_id=?) AS any_ward,
        EXISTS(SELECT 1 FROM officer_ward_map WHERE officer_id=? AND ward_id=?) AS ward,
        EXISTS(SELECT 1 FROM officer_stage_approvals WHERE officer_id=? AND category_id=? AND stage_no=? AND revoked_at IS NOT NULL) AS revoked',
        [$id,$department,$id,$category,$category,$id,$id,$ward,$id,$category,$stage])[0];
    $reasons=[];
    if((int)$maps['revoked']===1)$reasons[]='Stage authority has been revoked';
    if(officer_stage_forbidden_title($title,$stage,$id,(string)$o['officer_name']))$reasons[]='Designation is restricted for this stage';
    if(!$exact){
        $roleKey=strtoupper(trim(preg_replace('/[^A-Z0-9]+/',' ',$required)??''));
        $executive=in_array($roleKey,['COMMR','DEPUTY COMMR','COMMISSIONER','DEPUTY COMMISSIONER'],true);
        if(!$executive&&!(int)$maps['dept'])$reasons[]='Missing department mapping (#'.$department.')';
        if($stage===1&&(int)$maps['category_required']===1&&!(int)$maps['category'])$reasons[]='Missing complaint category mapping (#'.$category.')';
        if(!pdf_policy_role_matches($required,$title))$reasons[]='Stage '.$stage.' requires '.$required.'; officer designation is '.$title;
        if(!(int)$maps['ward']&&((int)$maps['any_ward']===1||officer_role_requires_ward_scope($required)))
            $reasons[]='Missing required ward mapping (#'.$ward.')';
    }
    return $deny($reasons?implode('; ',$reasons).'.':'Existing routing authority check denied this officer. Review policy and mappings.');
}

/** Exclude outgoing/inactive-login officers before choosing an exact preference. */
function handover_filter_pool(array $pool,int $source,array $targets,array $activeLogins):array {
    $out=[];
    foreach($pool as $row){
        $id=(int)$row['id'];
        if($id!==$source&&isset($activeLogins[$id])&&(!$targets||in_array($id,$targets,true)))$out[$id]=$row;
    }
    return array_values($out);
}

/** Existing-complaint handovers may fall back to independently authorized mapped officers.
 * Future allocation rules must never silently bypass an unusable exact rule.
 */
function handover_exact_preference(array $mapped,?array $exact,bool $hasOtherExact,bool $currentComplaint):array {
    if($exact!==null)return [$exact];
    if($hasOtherExact&&!$currentComplaint)return [];
    return $mapped;
}

function handover_exact_rule(PDO $pdo,array $c,int $stage):?array {
    return handover_query($pdo,'SELECT da.officer_id,da.escalation_days,o.officer_name,o.designation
        FROM department_allocations da JOIN officers o ON o.id=da.officer_id
        WHERE da.department_id=? AND da.category_id=? AND da.zone_id=? AND da.ward_id=?
          AND da.stage_no=? AND da.is_active=1 LIMIT 1',
        [(int)$c['department_id'],(int)$c['category_id'],(int)$c['zone_id'],(int)$c['ward_id'],$stage])[0]??null;
}

/** Candidate pool uses the existing routing guards; no authority is invented or copied. */
function handover_candidates(PDO $pdo,array $c,int $stage,bool $intake,int $source,array $targets,array $activeLogins,bool $manual=false,bool $currentComplaint=false):array {
    $category=(int)$c['category_id'];$department=(int)$c['department_id'];$ward=(int)$c['ward_id'];
    if(!valid_complaint_routing_context($pdo,$department,$category,(int)$c['zone_id'],$ward))return [];
    if($manual&&!$intake&&$targets){
        $pool=[];
        foreach($targets as $id){
            if((int)$id===$source)continue;
            $review=handover_manual_review($pdo,$c,$stage,(int)$id,$activeLogins);
            if($review['candidate'])$pool[]=$review['candidate'];
        }
        return $pool;
    }
    if($intake) {
        $quarantined=pdf_stage1_quarantined_reason($category)!==null;
        $pool=$quarantined?[]:department_intake_candidates($pdo,$department,$category,$ward);
        if($central=configured_central_intake_officer($pdo))$pool[]=$central;
    }else{
        if(pdf_stage1_quarantined_reason($category)!==null)return [];
        $pool=pdf_routing_candidates($pdo,$category,$stage,$department,$ward);
        $mapped=handover_filter_pool($pool,$source,$targets,$activeLogins);
        $rule=handover_exact_rule($pdo,$c,$stage);
        $hasOtherExact=$rule&&(int)$rule['officer_id']!==$source;
        $exact=null;
        if($hasOtherExact){
            $ruleId=(int)$rule['officer_id'];
            $policy=pdf_policy_routing_ready($pdo,$category);$step=$policy?pdf_policy_stage($policy,$stage):null;
            if($step&&(int)$rule['escalation_days']===(int)$step['period_days']
                &&isset($activeLogins[$ruleId])&&(!$targets||in_array($ruleId,$targets,true))
                &&officer_stage_authorized($pdo,$category,$stage,$ruleId,$department,$ward)){
                $exact=['id'=>$ruleId,'officer_name'=>$rule['officer_name'],'designation'=>$rule['designation'],'ward_rank'=>0];
            }
        }
        return handover_exact_preference($mapped,$exact,(bool)$hasOtherExact,$currentComplaint);
    }
    return handover_filter_pool($pool,$source,$targets,$activeLogins);
}

/** Read-only diagnostics: distinguish missing coverage from login and policy blocks. */
function handover_auto_diagnostics(PDO $pdo,array $c,int $stage,bool $intake,int $source,array $activeLogins):array {
    $category=(int)$c['category_id'];$department=(int)$c['department_id'];$ward=(int)$c['ward_id'];
    $scope=handover_query($pdo,'SELECT d.department_name,cc.category_name,z.zone_no,w.ward_no
        FROM departments d JOIN complaint_categories cc ON cc.department_id=d.id
        JOIN wards w ON w.id=? JOIN zones z ON z.id=w.zone_id
        WHERE d.id=? AND cc.id=?',[$ward,$department,$category])[0]??[];
    $policy=pdf_policy_routing_ready($pdo,$category);$step=$policy?pdf_policy_stage($policy,$stage):null;
    $required=$intake?'Department / central intake':(string)($step['role_label']??'Unknown');
    $scopeText=($scope['department_name']??('Department #'.$department)).' / '.($scope['category_name']??('Category #'.$category))
        .' / Zone '.($scope['zone_no']??$c['zone_id']).' / Ward '.($scope['ward_no']??$ward).' / '.$required;
    $notes=[];$near=[];
    if($intake){
        $notes[]='No eligible alternate intake officer with an active personal login was found. Verify the department or central intake configuration.';
        return ['scope'=>$scopeText,'notes'=>$notes,'nearby'=>$near];
    }
    if($quarantine=pdf_stage1_quarantined_reason($category)){
        $notes[]='Category is quarantined: '.$quarantine;
        return ['scope'=>$scopeText,'notes'=>$notes,'nearby'=>$near];
    }
    if($rule=handover_exact_rule($pdo,$c,$stage)){
        $id=(int)$rule['officer_id'];
        if($id===$source)$notes[]='The exact allocation rule points to the outgoing officer; that officer is excluded.';
        else{
            $review=handover_manual_review($pdo,$c,$stage,$id,$activeLogins);
            if($review['reason']!=='')$notes[]='Exact allocation rule: '.$review['reason'];
        }
    }else $notes[]='No active exact allocation rule exists for this complaint scope and stage.';
    $mapped=pdf_routing_candidates($pdo,$category,$stage,$department,$ward);
    $other=array_values(array_filter($mapped,static fn($o)=>(int)$o['id']!==$source));
    $ready=handover_filter_pool($other,$source,[],$activeLogins);
    $notes[]='Other authorized mapped officers: '.count($other).'; with active officer login: '.count($ready).'.';
    // Show potentially relevant active officers for master-data review, not as eligible targets.
    $nearRows=handover_query($pdo,'SELECT o.id,o.officer_name,o.designation,
        EXISTS(SELECT 1 FROM officer_department_map m WHERE m.officer_id=o.id AND m.department_id=?) AS dept_match,
        EXISTS(SELECT 1 FROM officer_ward_map m WHERE m.officer_id=o.id AND m.ward_id=?) AS ward_match
        FROM officers o WHERE o.is_active=1 AND o.id<>? ORDER BY dept_match DESC,ward_match DESC,o.id',
        [$department,$ward,$source]);
    foreach($nearRows as $row){
        $id=(int)$row['id'];
        if(!isset($activeLogins[$id])||!pdf_policy_role_matches($required,(string)$row['designation']))continue;
        $review=handover_manual_review($pdo,$c,$stage,$id,$activeLogins);
        if($review['reason']!=='')$near[]=$review['reason'];
        if(count($near)>=5)break;
    }
    if(!$ready)$notes[]='If a real replacement has been appointed, verify their department, category and ward mappings in Officer Mapping, and their stage designation before previewing again. No automatic assignment is made to an unauthorized officer.';
    return ['scope'=>$scopeText,'notes'=>$notes,'nearby'=>$near];
}

function handover_choose(array $pool,array &$loads,bool $increment=true):?array {
    usort($pool,static fn($a,$b)=>[(int)($a['ward_rank']??0),$loads[(int)$a['id']]??0,(int)$a['id']]
        <=>[(int)($b['ward_rank']??0),$loads[(int)$b['id']]??0,(int)$b['id']]);
    if(!$pool)return null;
    $best=$pool[0];$id=(int)$best['id'];
    if($increment)$loads[$id]=($loads[$id]??0)+1;
    return $best;
}
function handover_plan(PDO $pdo,array $input,bool $lock=false):array {
    $source=$input['source'];
    $officer=handover_query($pdo,'SELECT id,officer_name,designation,is_active,user_id FROM officers WHERE id=?',[$source])[0]??null;
    if(!$officer)throw new RuntimeException('Outgoing officer not found.');
    $rows=handover_rows($pdo,$source,$lock);
    $total=count($rows);
    $activeLogins=[];
    foreach(handover_query($pdo,"SELECT o.id FROM officers o JOIN users u ON u.id=o.user_id
        WHERE o.is_active=1 AND u.is_active=1 AND u.role IN ('Officer','Field Officer')") as $r)$activeLogins[(int)$r['id']]=true;
    $loads=[];
    foreach(handover_query($pdo,"SELECT assigned_officer_id,COUNT(*) n FROM complaints WHERE is_deleted=0
        AND assigned_officer_id IS NOT NULL AND status NOT IN ('Resolved','Closed','Rejected') GROUP BY assigned_officer_id") as $r)
        $loads[(int)$r['assigned_officer_id']]=(int)$r['n'];
    $items=[];$issues=[];$routing=[];$poolCache=[];
    $choose=function(array $c,int $stage,bool $intake,bool $increment=true)use($pdo,$source,$input,$activeLogins,&$loads,&$poolCache){
        // Manual choice applies only to current complaint handover, not future exact rules.
        $manual=$increment&&$input['method']!=='automatic';
        $key=implode(':',[(int)$c['department_id'],(int)$c['category_id'],(int)$c['zone_id'],(int)$c['ward_id'],$stage,(int)$intake,(int)$manual,(int)$increment]);
        if(!isset($poolCache[$key]))$poolCache[$key]=handover_candidates($pdo,$c,$stage,$intake,$source,$input['targets'],$activeLogins,$manual,$increment);
        return handover_choose($poolCache[$key],$loads,$increment);
    };
    foreach($rows as $c){
        if($input['scope']==='selected'&&!in_array((int)$c['id'],$input['ids'],true))continue;
        if($input['scope']==='filtered'){
            foreach($input['filters'] as $field=>$v)if($v&&(int)$c[$field]!==$v)continue 2;
        }
        if(count($items)>=1000)throw new RuntimeException('Batch exceeds 1,000 complaints. Review and split into smaller transfers before disabling.');
        $item=['complaint'=>$c,'context'=>null,'target'=>null,'error'=>'','alternatives'=>[],'diagnostics'=>null];
        try{
            if(!in_array($c['status'],['Registered','Assigned','Acknowledged','In Progress','Reopened'],true))
                throw new RuntimeException('Unknown complaint status; review first.');
            $ctx=handover_current_context($pdo,$c);$item['context']=$ctx;
            $target=$choose($c,$ctx['stage'],$ctx['intake']);
            if(!$target){
                $errors=[];
                if($input['targets']&&!$ctx['intake']){
                    foreach($input['targets'] as $id){
                        $review=handover_manual_review($pdo,$c,$ctx['stage'],(int)$id,$activeLogins);
                        if($review['reason']!=='')$errors[]=$review['reason'];
                    }
                }elseif($input['targets']){
                    $errors[]='Selected officers are not eligible for this intake assignment. Review department intake or central intake configuration.';
                }
                $alternatives=handover_candidates($pdo,$c,$ctx['stage'],$ctx['intake'],$source,[],$activeLogins,false,true);
                $item['diagnostics']=handover_auto_diagnostics($pdo,$c,$ctx['stage'],$ctx['intake'],$source,$activeLogins);
                if(!$ctx['intake']&&$input['targets']){
                    // Also offer independently authorized mapped stage holders, not only the automatic exact-rule choice.
                    foreach(pdf_routing_candidates($pdo,(int)$c['category_id'],$ctx['stage'],(int)$c['department_id'],(int)$c['ward_id']) as $row){
                        $id=(int)$row['id'];
                        if($id===$source||!isset($activeLogins[$id]))continue;
                        $review=handover_manual_review($pdo,$c,$ctx['stage'],$id,$activeLogins);
                        if($review['candidate'])$alternatives[]=$review['candidate'];
                    }
                }
                $unique=[];
                foreach($alternatives as $row)$unique[(int)$row['id']]=['id'=>(int)$row['id'],'name'=>$row['officer_name']];
                $item['alternatives']=array_slice(array_values($unique),0,8);
                throw new RuntimeException($errors?implode(' | ',$errors):'No eligible replacement under the current routing rules. Review the complaint scope and active officer mappings.');
            }
            $item['target']=['id'=>(int)$target['id'],'name'=>$target['officer_name']];
        }catch(RuntimeException $e){$item['error']=$e->getMessage();}
        $items[]=$item;
    }
    if($input['scope']==='selected'&&count($items)!==count($input['ids']))$issues[]='Some selected complaints are no longer pending with this officer.';
    if($input['disposition']==='disable'){
        $central=handover_query($pdo,"SELECT setting_value FROM system_settings WHERE setting_key='central_intake_officer_id'")[0]['setting_value']??null;
        if((int)$central===$source)$issues[]='Replace the configured central intake officer in Master Settings before disabling.';
        if($officer['user_id']){
            $u=handover_query($pdo,'SELECT id,role FROM users WHERE id=?',[(int)$officer['user_id']])[0]??null;
            $shared=handover_query($pdo,'SELECT id FROM officers WHERE user_id=? AND id<>? LIMIT 1',[(int)$officer['user_id'],$source]);
            if(!$u||!in_array($u['role'],['Officer','Field Officer'],true)||$shared)
                $issues[]='Linked login is shared, missing or not an ordinary officer login; resolve it manually before disabling.';
        }
        // Exact rules for future work must be replaced, including routes with no pending complaints.
        $rules=handover_query($pdo,'SELECT id,department_id,category_id,zone_id,ward_id,stage_no,escalation_days
            FROM department_allocations WHERE officer_id=? AND is_active=1 ORDER BY id',[$source]);
        foreach($rules as $rule){
            $stage=(int)$rule['stage_no'];$policy=pdf_policy_routing_ready($pdo,(int)$rule['category_id']);
            $step=$policy?pdf_policy_stage($policy,$stage):null;
            $target=$step&&(int)$step['period_days']===(int)$rule['escalation_days']?$choose($rule,$stage,false,false):null;
            $routing[]=['rule'=>$rule,'target'=>$target?['id'=>(int)$target['id'],'name'=>$target['officer_name']]:null];
            if(!$target)$issues[]='Allocation rule #'.$rule['id'].' has no eligible replacement with a matching PDF SLA.';
        }
    }
    if(!$items&&$input['disposition']==='keep')$issues[]='No pending complaints match your selection.';
    $blocked=count(array_filter($items,static fn($i)=>!$i['target']));
    return ['source'=>$officer,'total'=>$total,'items'=>$items,'routing'=>$routing,'issues'=>$issues,'blocked'=>$blocked];
}
function handover_fingerprint(array $plan):string {
    return hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}
function handover_apply(PDO $pdo,array $input,string $expected,int $actor):int {
    if(!handover_schema_ready($pdo))throw new RuntimeException('Install the additive handover migration first.');
    if((int)$pdo->query("SELECT GET_LOCK('smartcity_pdf_escalation',5)")->fetchColumn()!==1)
        throw new RuntimeException('Escalation worker is busy. Preview again.');
    try{
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        // Lock the source and all active target officer rows; allocation writes
        // use the same active-officer row guard. Deadlocks safely abort the batch.
        handover_query($pdo,'SELECT id FROM officers WHERE id=? OR is_active=1 ORDER BY id FOR UPDATE',[$input['source']]);
        $plan=handover_plan($pdo,$input,true);
        if(!hash_equals($expected,handover_fingerprint($plan)))throw new RuntimeException('Assignments or routing have changed. Create a fresh preview.');
        if($plan['blocked']||$plan['issues'])throw new RuntimeException('Resolve all blocked complaints and routing issues before applying.');
        if($input['disposition']==='disable'&&(int)($plan['source']['user_id']??0)===$actor)
            throw new RuntimeException('You cannot disable your own login.');
        $at=(string)$pdo->query('SELECT NOW()')->fetchColumn();
        $pdo->prepare('INSERT INTO officer_transfers(source_officer_id,reason,remarks,method,selection_scope,disposition,approved_by,created_at,routing_changes)
            VALUES(?,?,?,?,?,?,?,?,?)')->execute([$input['source'],$input['reason'],$input['remarks'],$input['method'],$input['scope'],
            $input['disposition'],$actor,$at,json_encode($plan['routing'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        $batch=(int)$pdo->lastInsertId();
        foreach($plan['items'] as $item){
            $c=$item['complaint'];$ctx=$item['context'];$target=$item['target']['id'];$cid=(int)$c['id'];
            $q=$pdo->prepare('UPDATE complaint_assignments SET is_current=0,unassigned_at=? WHERE id=? AND complaint_id=? AND officer_id=? AND is_current=1');
            $q->execute([$at,$ctx['assignment_id'],$cid,$input['source']]);
            if($q->rowCount()!==1)throw new RuntimeException('Assignment changed during handover.');
            $pdo->prepare('INSERT INTO complaint_assignments(complaint_id,officer_id,assigned_by,assigned_at,is_current) VALUES(?,?,?,?,1)')
                ->execute([$cid,$target,$actor,$at]);
            $new=(int)$pdo->lastInsertId();
            $q=$pdo->prepare('UPDATE complaints SET assigned_officer_id=?,updated_at=? WHERE id=? AND assigned_officer_id=? AND is_deleted=0 AND status=?');
            $q->execute([$target,$at,$cid,$input['source'],$c['status']]);
            if($q->rowCount()!==1)throw new RuntimeException('Complaint changed during handover.');
            $pdo->prepare('INSERT INTO officer_transfer_complaints(transfer_id,complaint_id,previous_officer_id,new_officer_id,
                previous_assignment_id,new_assignment_id,original_status,escalation_stage,original_stage_started_at,original_due_at,transferred_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$batch,$cid,$input['source'],$target,$ctx['assignment_id'],$new,
                $c['status'],$ctx['stage'],$ctx['start'],$c['due_at'],$at]);
            $pdo->prepare('INSERT INTO complaint_status_history(complaint_id,old_status,new_status,remarks,changed_by,changed_at) VALUES(?,?,?,?,?,?)')
                ->execute([$cid,$c['status'],$c['status'],'Administrative officer handover #'.$batch.'. Stage and deadline preserved.',$actor,$at]);
        }
        foreach($plan['routing'] as $r){
            $q=$pdo->prepare('UPDATE department_allocations SET officer_id=? WHERE id=? AND officer_id=? AND is_active=1');
            $q->execute([$r['target']['id'],$r['rule']['id'],$input['source']]);
            if($q->rowCount()!==1)throw new RuntimeException('Allocation rule changed during handover.');
        }
        if($input['disposition']==='disable'){
            if(handover_rows($pdo,$input['source'],true))throw new RuntimeException('New pending complaints appeared; preview again.');
            $pdo->prepare('UPDATE officers SET is_active=0 WHERE id=?')->execute([$input['source']]);
            if($plan['source']['user_id']){
                $uid=(int)$plan['source']['user_id'];
                $q=$pdo->prepare("UPDATE users SET is_active=0,updated_at=NOW() WHERE id=? AND role IN ('Officer','Field Officer')");
                $q->execute([$uid]);
                $pdo->prepare("INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details_json)
                  VALUES(?,'officer_login_contact_changed','user',?,?)")->execute([$actor,$uid,json_encode(['handover_id'=>$batch])]);
            }
        }
        $pdo->commit();return $batch;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    finally{$pdo->query("SELECT RELEASE_LOCK('smartcity_pdf_escalation')");}
}
