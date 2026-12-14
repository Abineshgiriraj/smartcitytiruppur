<?php
declare(strict_types=1);
/**
 * PDF policy-aware escalation worker. Schedule only after local mapping validation and authorized operational sign-off.
 * --dry-run only reads. --execute requires explicitly verified local main database.
 * Unlike the legacy worker, every category has its own final stage (1..6).
 */
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/local-pdf-workflow-guard.php';
require_once __DIR__.'/includes/officer-authority.php';
require_once __DIR__.'/includes/pdf-escalation-policy.php';
require_once __DIR__.'/includes/officer-handover-proof.php';
if (realpath(__FILE__) === realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
$execute=false;$liveExecute=false;$dryRun=false;$expected=null;$complaintId=null;
foreach(array_slice($argv,1) as $arg){
    if($arg==='--execute'){$execute=true;continue;}
    if($arg==='--live-execute'){$liveExecute=true;continue;}
    if($arg==='--dry-run'){$dryRun=true;continue;}
    if(preg_match('/^--expect-db=([A-Za-z0-9_]+)$/D',$arg,$m)){$expected=$m[1];continue;}
    if(preg_match('/^--complaint-id=([1-9][0-9]*)$/D',$arg,$m)){$complaintId=(int)$m[1];continue;}
    fwrite(STDERR,"Invalid argument {$arg}\n");exit(2);
}
if (($execute && $liveExecute) || ($dryRun && ($execute || $liveExecute))) {
    fwrite(STDERR,"Choose exactly one mode: --dry-run, --execute, or --live-execute.\n");exit(2);
}
if(!$expected){fwrite(STDERR,"Required --expect-db=<database>, including for dry-run.\n");exit(2);}
$pdo=db();$dbName=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
// Always validate the database first, including dry runs.
enforce_local_pdf_workflow($pdo,$expected,false);
$projectPath=strtolower(str_replace('\\','/',(string)realpath(__DIR__)));
if ($liveExecute || $execute) {
    $requiredPath=$liveExecute?'d:/xampp/htdocs/smartcitytiruppur':'d:/xampp/htdocs/test/smartcitytiruppur';
    $machineHost = strtoupper((string)gethostname());
    $databaseHost = strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn());
    $hostMatches = $liveExecute
        ? ($machineHost === 'ICCCSERVER1' && $databaseHost === 'ICCCSERVER1')
        : ($machineHost !== '' && $databaseHost !== '' && $machineHost !== 'ICCCSERVER1' && $databaseHost !== 'ICCCSERVER1');
    if (!$hostMatches || $projectPath!==$requiredPath
        || !in_array(strtolower((string)DB_HOST),['127.0.0.1','localhost','::1'],true)
        || (!$liveExecute && APP_ENV!=='local')
        || ($liveExecute && getenv('SMARTCITY_ENABLE_LIVE_ESCALATION')!=='1')) {
        fwrite(STDERR,"Execution refused: wrong installation, database host or missing explicit live opt-in. No writes.\n");exit(2);
    }
}
$execute=$execute||$liveExecute;
$pdo->exec("SET SESSION time_zone = '+05:30'");
}

/**
 * Recognize an audited same-stage off-zone reassignment, not arbitrary history drift.
 * The original escalation timestamp remains the SLA anchor. Normal officer authority,
 * current-assignment and deadline checks still run after this proof succeeds.
 */
function pdfVerifiedOffzoneHistoryCorrection(PDO $pdo, array $c, array $last): bool
{
    $cid=(int)$c['id']; $old=(int)$last['officer_id'];
    $target=(int)$c['assigned_officer_id']; $level=(int)$last['level_no'];
    if($cid<1 || $old<1 || $target<1 || $old===$target || $level<2 || $level>6
        || empty($last['escalated_at']) || empty($c['due_at'])) return false;
    try {
        $q=$pdo->prepare('SELECT id,officer_id,assigned_by,assigned_at
            FROM complaint_assignments WHERE complaint_id=? AND is_current=1
            ORDER BY id DESC LIMIT 2');
        $q->execute([$cid]); $active=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($active)!==1) return false;
        $a=$active[0]; $at=(string)$a['assigned_at'];
        if((int)$a['officer_id']!==$target || $a['assigned_by']!==null
            || $at<(string)$last['escalated_at']) return false;
        // The immediately preceding assignment must be the historical holder,
        // closed at exactly the same instant that the new assignment began.
        $q=$pdo->prepare('SELECT officer_id,is_current,assigned_at,unassigned_at
            FROM complaint_assignments WHERE complaint_id=? AND id<?
            ORDER BY id DESC LIMIT 1');
        $q->execute([$cid,(int)$a['id']]); $prev=$q->fetch(PDO::FETCH_ASSOC);
        if(!$prev || (int)$prev['officer_id']!==$old || (int)$prev['is_current']!==0
            || (string)$prev['unassigned_at']!==$at
            || (string)$prev['assigned_at']>$at) return false;
        // Require the system-generated correction record at the assignment instant.
        // Match the exact level, source/destination and preserved due_at, not merely
        // the presence of a comment containing an officer name or approval ref.
        $q=$pdo->prepare('SELECT old_status,new_status,remarks FROM complaint_status_history
            WHERE complaint_id=? AND changed_at=? AND changed_by IS NULL
              AND remarks LIKE ?');
        $q->execute([$cid,$at,'Verified off-zone escalation correction [%']);
        $prefix='Verified off-zone escalation correction [';
        $middle=']: Level '.$level.' holder Officer #'.$old.' -> Officer #'.$target.' (';
        $suffix='); original escalation record, level, and deadline ('.(string)$c['due_at'].') preserved.';
        $pattern='~\A'.preg_quote($prefix,'~').'[A-Za-z0-9._:-]+'.preg_quote($middle,'~')
            .'[^\r\n]+'.preg_quote($suffix,'~').'\z~D';
        $matches=0;
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $h){
            if($h['old_status']===$h['new_status'] && preg_match($pattern,(string)$h['remarks'])===1) $matches++;
        }
        return $matches===1;
    } catch(Throwable $error) {
        // Missing or inconsistent proof must never authorize an escalation.
        return false;
    }
}

function pdfEscalationDecision(PDO $pdo,array $c,DateTimeImmutable $now,bool $nullableFk):array
{
    $skip=static fn(string $reason):array=>['ready'=>false,'reason'=>$reason];
    $id=(int)$c['id'];$category=(int)$c['category_id'];$department=(int)$c['department_id'];
    $ward=(int)$c['ward_id'];$zone=(int)$c['zone_id'];$currentOfficer=(int)($c['assigned_officer_id']??0);
    if($currentOfficer<=0)return $skip('UNASSIGNED: initial allocation required');
    if(in_array($c['status'],['Resolved','Closed','Rejected'],true)||(int)$c['is_deleted']!==0)
        return $skip('NOT_OPEN');
    if(!valid_complaint_routing_context($pdo,$department,$category,$zone,$ward))
        return $skip('INVALID_ROUTING_CONTEXT');
    if(pdf_stage1_quarantined_reason($category)!==null)
        return $skip('QUARANTINED_CATEGORY_MANUAL_REVIEW');
    $policy=pdf_policy_routing_ready($pdo,$category);
    if(!$policy)return $skip('PDF_POLICY_MISSING_OR_INVALID');
    $lastStmt=$pdo->prepare(
        'SELECT level_no,officer_id,escalated_at FROM complaint_escalations
         WHERE complaint_id=? ORDER BY escalated_at DESC,id DESC LIMIT 1'
    );
    $lastStmt->execute([$id]);$last=$lastStmt->fetch(PDO::FETCH_ASSOC);
    $level=$last?(int)$last['level_no']:1;
    if($level<1||$level>(int)$policy['stage_count'])return $skip('STAGE_HISTORY_MISMATCH');
    $currentStep=pdf_policy_stage($policy,$level);
    if(!$currentStep)return $skip('CURRENT_PDF_STAGE_MISSING');
    $handover=officer_handover_proof($pdo,$c,$level,$last?:null);
    if($last&&(int)$last['officer_id']!==$currentOfficer
        && !$handover && !pdfVerifiedOffzoneHistoryCorrection($pdo,$c,$last))
        return $skip('HISTORY_ASSIGNEE_MISMATCH');
    $currentPerson=$pdo->prepare('SELECT designation, officer_name FROM officers WHERE id=? AND is_active=1');
    $currentPerson->execute([$currentOfficer]);$personRow=$currentPerson->fetch(PDO::FETCH_ASSOC);
    $currentTitle=$personRow ? (string)$personRow['designation'] : false;
    $hasExactCurrentRule=has_verified_exact_allocation_rule($pdo,$department,$category,$ward,$level,$currentOfficer);
    if($currentTitle===false || (!$hasExactCurrentRule && !pdf_policy_role_matches((string)$currentStep['role_label'],(string)$currentTitle)))
        return $skip('CURRENT_OFFICER_NOT_PDF_ROLE');
    $allowGrandfatheredWard = ($last && (int)$last['level_no'] >= 2 && (int)$last['officer_id'] === $currentOfficer);
    if(!officer_stage_authorized($pdo,$category,$level,$currentOfficer,$department,$ward,$allowGrandfatheredWard))
        return $skip('INELIGIBLE_CURRENT_STAGE_OFFICER');
    $assignmentStmt=$pdo->prepare(
        'SELECT officer_id,assigned_at FROM complaint_assignments
         WHERE complaint_id=? AND is_current=1 ORDER BY id DESC LIMIT 2'
    );
    $assignmentStmt->execute([$id]);$assignments=$assignmentStmt->fetchAll(PDO::FETCH_ASSOC);
    if(count($assignments)!==1 || (int)$assignments[0]['officer_id']!==$currentOfficer)
        return $skip('CURRENT_ASSIGNMENT_HISTORY_INVALID');
    try {
        $start=new DateTimeImmutable((string)($handover?$handover['original_stage_started_at']:($last?$last['escalated_at']:$assignments[0]['assigned_at'])));
        $calculatedDue=$start->modify('+'.(int)$currentStep['period_days'].' days');
        if(empty($c['due_at']))return $skip('MISSING_STAGE_DEADLINE');
        $recordedDue=new DateTimeImmutable((string)$c['due_at']);
    } catch(Throwable $e){return $skip('INVALID_STAGE_DEADLINE');}
    // Never treat a historical total-SLA due_at as the PDF level deadline.
    if(abs($recordedDue->getTimestamp()-$calculatedDue->getTimestamp())>120)
        return $skip('DEADLINE_NOT_ALIGNED_TO_PDF_STAGE: manual review required');
    if($recordedDue>$now)return $skip('WITHIN_SLA');
    if($level>=(int)$policy['stage_count'])return $skip('TERMINAL_STAGE: no next officer');
    $nextLevel=$level+1;$nextStep=pdf_policy_stage($policy,$nextLevel);
    if(!$nextStep || (int)$nextStep['period_days']<=0)return $skip('INVALID_NEXT_PDF_STAGE');
    $candidates=array_values(array_filter(
        pdf_routing_candidates($pdo,$category,$nextLevel,$department,$ward),
        static fn(array $person):bool =>(int)$person['id']!==$currentOfficer
    ));
    // An exact official allocation rule is authoritative for EVERY stage,
    // including when there is only one other approved candidate.
    // Never silently route around a wrong/obsolete exact mapping.
    $exact=$pdo->prepare(
        'SELECT officer_id,escalation_days FROM department_allocations
         WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=?
           AND stage_no=? AND is_active=1 LIMIT 1'
    );
    $exact->execute([$department,$category,$zone,$ward,$nextLevel]);
    $exactRule=$exact->fetch(PDO::FETCH_ASSOC);
    if($exactRule){
        if((int)$exactRule['escalation_days']!==(int)$nextStep['period_days'])
            return $skip('EXACT_STAGE_SLA_CONFLICTS_WITH_PDF');
        $exactId=(int)$exactRule['officer_id'];
        $candidates=array_values(array_filter($candidates,
            static fn(array $r):bool =>(int)$r['id']===$exactId));
        if(count($candidates)!==1)return $skip('EXACT_NEXT_STAGE_OFFICER_INELIGIBLE');
    } else {
        // Without an exact stage rule, prefer ward-explicit over citywide maps.
        if($candidates){
            $firstRank=(int)$candidates[0]['ward_rank'];
            $candidates=array_values(array_filter($candidates,
                static fn(array $person):bool =>(int)$person['ward_rank']===$firstRank));
        }
        if(count($candidates)>1){
            // An equally mapped next-stage officer is selected by workload.
            // Keep all matching candidates here; the picker applies the tie-break.
        }
    }
    if(!$candidates)return $skip('NO_ELIGIBLE_PDF_NEXT_STAGE_OFFICER');
    $officer=$exactRule ? $candidates[0] : pdf_pick_least_loaded_officer($pdo,$candidates);
    if(!$officer)return $skip('NO_ELIGIBLE_PDF_NEXT_STAGE_OFFICER');
    $linked=$pdo->prepare(
        'SELECT id FROM escalation_officer_levels
         WHERE category_id=? AND level_no=? AND officer_id=? AND is_active=1 LIMIT 1'
    );
    $linked->execute([$category,$nextLevel,(int)$officer['id']]);
    $linkedId=$linked->fetchColumn();
    if($linkedId===false && !$nullableFk)return $skip('SCHEMA_REQUIRES_NULLABLE_ESCALATION_LEVEL_ID');
    return [
        'ready'=>true,'reason'=>'ELIGIBLE','current_level'=>$level,'next_level'=>$nextLevel,
        'next_officer_id'=>(int)$officer['id'],'next_label'=>(string)$nextStep['role_label'],
        'next_period_days'=>(int)$nextStep['period_days'],
        'level_id'=>$linkedId===false?null:(int)$linkedId,
        'deadline'=>$recordedDue->format('Y-m-d H:i:s')
    ];
}

if (realpath(__FILE__) === realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
$col=$pdo->query("SHOW COLUMNS FROM complaint_escalations LIKE 'escalation_level_id'")->fetch(PDO::FETCH_ASSOC);
if(!$col){fwrite(STDERR,"Missing escalation_level_id column.\n");exit(2);}
$nullable=strtoupper((string)$col['Null'])==='YES';
$query='SELECT c.id,c.reference_no,c.status,c.is_deleted,c.assigned_officer_id,c.department_id,
               c.category_id,c.zone_id,c.ward_id,c.created_at,c.due_at
        FROM complaints c
        JOIN pdf_escalation_policies p ON p.category_id = c.category_id
        WHERE c.is_deleted=0 AND c.status NOT IN (\'Resolved\',\'Closed\',\'Rejected\')';
$params=[];
if($complaintId!==null){$query.=' AND c.id=?';$params[]=$complaintId;}
else{
    // Exclude terminal-stage complaints in SQL so stagnant max-level backlog
    // cannot starve newer eligible overdue complaints behind a batch cap.
    $query.=' AND c.assigned_officer_id IS NOT NULL AND c.due_at IS NOT NULL
               AND c.due_at <= NOW()
               AND COALESCE((SELECT MAX(ce.level_no) FROM complaint_escalations ce WHERE ce.complaint_id = c.id), 1) < p.stage_count';
}
$query.=' ORDER BY c.due_at ASC,c.id ASC';
$stmt=$pdo->prepare($query);$stmt->execute($params);
$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
echo ($liveExecute?'[LIVE EXECUTE]':($execute?'[LOCAL EXECUTE]':'[DRY RUN]'))." DB={$dbName}, eligible_candidates=".count($rows)."\n";
$locked=false;$applied=0;$maxTransitions=500;$errors=0;
try {
    if($execute){
        $locked=((int)$pdo->query("SELECT GET_LOCK('smartcity_pdf_escalation',0)")->fetchColumn()===1);
        if(!$locked){fwrite(STDERR,"Another worker holds escalation lock.\n");exit(2);}
    }
    foreach($rows as $row){
        if($execute && $applied >= $maxTransitions){
            echo "[LIMIT REACHED] Stopped after {$maxTransitions} local transitions.\n";
            break;
        }
        if(!$execute){
            $decision=pdfEscalationDecision($pdo,$row,new DateTimeImmutable('now'),$nullable);
            echo ($decision['ready']?'[WOULD ESCALATE] ':'[SKIP] ').$row['reference_no'].' '.
                 ($decision['ready']?"L{$decision['current_level']} -> L{$decision['next_level']} officer {$decision['next_officer_id']}":$decision['reason'])."\n";
            continue;
        }
        try {
            $pdo->beginTransaction();
            $lockRow=$pdo->prepare('SELECT id,reference_no,status,is_deleted,assigned_officer_id,
                department_id,category_id,zone_id,ward_id,created_at,due_at FROM complaints WHERE id=? FOR UPDATE');
            $lockRow->execute([(int)$row['id']]);$fresh=$lockRow->fetch(PDO::FETCH_ASSOC);
            if(!$fresh)throw new RuntimeException('Complaint disappeared');
            $now=new DateTimeImmutable('now');
            $decision=pdfEscalationDecision($pdo,$fresh,$now,$nullable);
            if(!$decision['ready']){$pdo->rollBack();echo '[SKIP] '.$fresh['reference_no'].' '.$decision['reason']."\n";continue;}
            if(!lock_active_assignment_officer($pdo,(int)$decision['next_officer_id'])){$pdo->rollBack();continue;}
            $at=$now->format('Y-m-d H:i:s');
            $due=$now->modify('+'.$decision['next_period_days'].' days')->format('Y-m-d H:i:s');
            $pdo->prepare('UPDATE complaints SET assigned_officer_id=?,due_at=?,updated_at=? WHERE id=?')
                ->execute([$decision['next_officer_id'],$due,$at,(int)$fresh['id']]);
            $pdo->prepare('UPDATE complaint_assignments SET is_current=0,unassigned_at=? WHERE complaint_id=? AND is_current=1')
                ->execute([$at,(int)$fresh['id']]);
            $pdo->prepare('INSERT INTO complaint_assignments (complaint_id,officer_id,assigned_by,assigned_at,is_current)
                VALUES(?,?,NULL,?,1)')->execute([(int)$fresh['id'],$decision['next_officer_id'],$at]);
            $text=sprintf('PDF policy escalation to level %d (%s) after %s',
                $decision['next_level'],$decision['next_label'],$decision['deadline']);
            $pdo->prepare('INSERT INTO complaint_status_history
                (complaint_id,old_status,new_status,remarks,changed_by,changed_at)
                VALUES(?,?,?,?,NULL,?)')
                ->execute([(int)$fresh['id'],$fresh['status'],$fresh['status'],$text,$at]);
            $pdo->prepare('INSERT INTO complaint_escalations
                (complaint_id,escalation_level_id,level_no,officer_id,escalated_at) VALUES(?,?,?,?,?)')
                ->execute([(int)$fresh['id'],$decision['level_id'],$decision['next_level'],$decision['next_officer_id'],$at]);
            require_once __DIR__.'/includes/complaint-sms.php';
            scsms_capture($pdo,(int)$fresh['id'],'escalation',(int)$decision['next_level'],(int)$decision['next_officer_id']);
            $pdo->commit();$applied++;
            echo '[ESCALATED] '.$fresh['reference_no'].' L'.$decision['next_level']."\n";
        } catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            $errors++;
            fwrite(STDERR,'[ERROR] '.$row['reference_no'].': '.$error->getMessage()."\n");
        }
    }
} finally {
    if($locked)$pdo->query("SELECT RELEASE_LOCK('smartcity_pdf_escalation')");
}
echo "Completed: {$applied} transitions; errors={$errors}.\n";
exit($errors>0?1:0);
}
