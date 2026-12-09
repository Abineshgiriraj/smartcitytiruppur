<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/officer-authority.php';
require_once __DIR__ . '/pdf-escalation-policy.php';

/**
 * Intelligent Complaint Routing & Reassignment Engine
 *
 * Provides:
 * 1. Reconstruction of historical lifecycle & timeline for all complaints.
 * 2. Stage calculation based on PDF escalation policy and original registration date.
 * 3. Identification of best active officer for unassigned and inactive-officer complaints.
 * 4. Safe dry-run analysis and transactional approval execution.
 */
class ComplaintRoutingEngine
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? db();
    }

    /**
     * Reconstruct historical routing timeline for a single complaint.
     * Respects closure date so escalation does not continue past resolved/closed time.
     */
    public function reconstructComplaintRouting(array $complaint): array
    {
        // A calculated timeline is a projection, never evidence of actual escalation.
        $policy = pdf_policy_routing_ready($this->pdo, (int)$complaint['category_id']);
        if (!$policy) return [];
        $start = new DateTimeImmutable((string)$complaint['created_at']);
        $terminal = in_array($complaint['status'], ['Closed','Resolved','Rejected'], true);
        if ($terminal && empty($complaint['closed_at'])) return [];
        $end = $terminal ? new DateTimeImmutable((string)$complaint['closed_at']) : null;
        $stages = [];
        for ($stage=1; $stage <= (int)$policy['stage_count']; $stage++) {
            $def = pdf_policy_stage($policy, $stage);
            if (!$def || (int)$def['period_days'] < 1 || ($end && $start > $end)) break;
            $days = (int)$def['period_days'];
            $due = $start->modify("+{$days} days");
            $stages[] = [
                'complaint_id'=>(int)$complaint['id'], 'stage_no'=>$stage,
                'role_label'=>(string)$def['role_label'], 'officer_id'=>null,
                'period_days'=>$days, 'stage_start_at'=>$start->format('Y-m-d H:i:s'),
                'stage_due_at'=>$due->format('Y-m-d H:i:s'), 'is_completed'=>0,
                'completed_at'=>null, 'routing_type'=>'pdf_policy_calculated',
                'notes'=>'Theoretical current-policy deadline only; no actual officer or completion inferred.',
            ];
            if ($end && $end <= $due) break;
            $start = $due;
        }
        return $stages;
    }

    /**
     * Fetch raw complaint lifecycle events mapped to officers table
     */
    public function fetchRawLifecycleEvents(int $complaintId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT rcl.ComplaintLifeCycleID, rcl.ComplaintID, rcl.ActionCodeMasterID, rcl.StatusDate, rcl.Remarks,
                   udm.UserMasterID as officer_id, o.officer_name, o.designation, o.is_active
            FROM raw_complaintlifecycle rcl
            JOIN raw_userdesignationmapper udm ON udm.UserDesignationMapperID = rcl.UserDesignationMapperID
            LEFT JOIN officers o ON o.id = udm.UserMasterID
            WHERE rcl.ComplaintID = ?
            ORDER BY rcl.StatusDate ASC, rcl.ComplaintLifeCycleID ASC
        ");
        $stmt->execute([$complaintId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Generate proposed reassignment plan for a genuinely open complaint.
     */
    public function assessComplaint(array $c): array
    {
        $result = static fn(string $state, string $reason, int $stage=0, ?array $plan=null): array =>
            ['state'=>$state, 'reason'=>$reason, 'stage'=>$stage, 'plan'=>$plan];
        if ((int)($c['is_deleted']??0)!==0 || in_array($c['status'],['Closed','Resolved','Rejected'],true))
            return $result('terminal','Closed, resolved, rejected or deleted; no reassignment.');
        $id=(int)$c['id']; $cat=(int)$c['category_id']; $dep=(int)$c['department_id'];
        $ward=(int)$c['ward_id']; $zone=(int)$c['zone_id']; $current=(int)($c['assigned_officer_id']??0);
        if (!valid_complaint_routing_context($this->pdo,$dep,$cat,$zone,$ward))
            return $result('review','Invalid category, department, zone or ward relationship.');
        if ($reason=pdf_stage1_quarantined_reason($cat))
            return $result('review','Policy review required: '.$reason);
        $policy=pdf_policy_routing_ready($this->pdo,$cat);
        $q=$this->pdo->prepare('SELECT level_no,officer_id FROM complaint_escalations WHERE complaint_id=? ORDER BY level_no, escalated_at, id');
        $q->execute([$id]); $events=$q->fetchAll(PDO::FETCH_ASSOC);
        $stage=1;
        foreach ($events as $event) {
            if ((int)$event['level_no']!==$stage+1)
                return $result('review','Escalation history is not sequential; manual review required.',$stage);
            $stage++;
        }
        $def=$policy?pdf_policy_stage($policy,$stage):null;
        if (!$def || (int)$def['period_days']<1)
            return $result('review','Missing or invalid current-stage PDF policy.',$stage);
        $q=$this->pdo->prepare('SELECT officer_id FROM complaint_assignments WHERE complaint_id=? AND is_current=1');
        $q->execute([$id]); $assignments=$q->fetchAll(PDO::FETCH_COLUMN);
        if (count($assignments)>1 || ($assignments && (int)$assignments[0]!==$current) ||
            (!$current && $events))
            return $result('review','Inconsistent current assignment or escalation history.',$stage);
        if ($current && officer_stage_authorized($this->pdo,$cat,$stage,$current,$dep,$ward)) {
            if (!$assignments)
                return $result('review','Current officer is eligible but current assignment history is missing.',$stage);
            return $result('retain','Current officer is eligible for the recorded PDF stage and scope.',$stage);
        }
        // Existing escalated assignments require the separate audited handover workflow.
        if ($stage>1) return $result('review','Existing escalation stage must be preserved; review through Officer Transfer.',$stage);
        if ($current && !$assignments)
            return $result('review','Missing current assignment history; reconcile before transfer.',$stage);
        $candidates=pdf_routing_candidates($this->pdo,$cat,$stage,$dep,$ward);
        $selected=pdf_pick_least_loaded_officer($this->pdo,$candidates);
        $officer=(int)($selected['id']??0);
        if (!$officer || $officer===$current || !officer_stage_authorized($this->pdo,$cat,$stage,$officer,$dep,$ward))
            return $result('no_candidate','No eligible mapped replacement found.',$stage);
        $due=$c['due_at'] ?: (new DateTimeImmutable((string)$c['created_at']))->modify('+'.(int)$def['period_days'].' days')->format('Y-m-d H:i:s');
        $reason='Stage 1 mapped PDF officer; department/ward eligibility checked. Existing deadline preserved where present.';
        return $result('candidate',$reason,$stage,[
            'complaint_id'=>$id,'current_status'=>(string)$c['status'],
            'current_officer_id'=>$current?:null,'current_officer_active'=>(int)($c['current_officer_active']??0),
            'proposed_officer_id'=>$officer,'proposed_stage_no'=>$stage,
            'calculated_due_at'=>$due,'reassignment_reason'=>$reason,
            'evidence_source'=>'pdf_policy_ward','plan_status'=>'proposed',
        ]);
    }

    public function proposeReassignmentForOpenComplaint(array $c): ?array
    {
        return $this->assessComplaint($c)['plan'];
    }

    /** Generate immutable reviewed-plan snapshots; never update applied/approved/rejected rows. */
    public function saveProposal(array $plan): bool
    {
        $q=$this->pdo->prepare("INSERT INTO complaint_reassignment_plans
            (complaint_id,current_status,current_officer_id,current_officer_active,proposed_officer_id,
             proposed_stage_no,calculated_due_at,reassignment_reason,evidence_source,plan_status)
            VALUES (?,?,?,?,?,?,?,?,?,'proposed')
            ON DUPLICATE KEY UPDATE
                current_status=IF(plan_status='proposed',VALUES(current_status),current_status),
                current_officer_id=IF(plan_status='proposed',VALUES(current_officer_id),current_officer_id),
                current_officer_active=IF(plan_status='proposed',VALUES(current_officer_active),current_officer_active),
                proposed_officer_id=IF(plan_status='proposed',VALUES(proposed_officer_id),proposed_officer_id),
                proposed_stage_no=IF(plan_status='proposed',VALUES(proposed_stage_no),proposed_stage_no),
                calculated_due_at=IF(plan_status='proposed',VALUES(calculated_due_at),calculated_due_at),
                reassignment_reason=IF(plan_status='proposed',VALUES(reassignment_reason),reassignment_reason),
                evidence_source=IF(plan_status='proposed',VALUES(evidence_source),evidence_source)");
        $q->execute([$plan['complaint_id'],$plan['current_status'],$plan['current_officer_id'],
            $plan['current_officer_active'],$plan['proposed_officer_id'],$plan['proposed_stage_no'],
            $plan['calculated_due_at'],$plan['reassignment_reason'],$plan['evidence_source']]);
        return $q->rowCount()>0;
    }

    /**
     * Historical projection is separate from proposal generation.
     * Existing calculated rows are preserved for a separate legacy audit.
     */
    public function reconstructAfter(int $after=0, int $limit=100): array
    {
        $limit=max(1,min(500,$limit)); $after=max(0,$after);
        $q=$this->pdo->prepare("SELECT * FROM complaints WHERE is_deleted=0 AND id>? ORDER BY id LIMIT {$limit}");
        $q->execute([$after]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $insert=$this->pdo->prepare("INSERT INTO complaint_calculated_routing
            (complaint_id,stage_no,role_label,officer_id,period_days,stage_start_at,stage_due_at,is_completed,completed_at,routing_type,notes)
            VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id");
        $inserted=0; $skipped=0; $last=$after;
        foreach ($rows as $c) {
            $stages=$this->reconstructComplaintRouting($c);
            if (!$stages) $skipped++;
            $this->pdo->beginTransaction();
            try {
                foreach ($stages as $stage) {
                    $insert->execute(array_values($stage));
                    $inserted+=(int)$insert->rowCount();
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
            $last=(int)$c['id'];
        }
        return ['scanned'=>count($rows),'inserted'=>$inserted,'skipped'=>$skipped,'last_id'=>$last];
    }

}
