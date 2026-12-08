<?php
declare(strict_types=1);

/** Verified current handover; a missing migration must not break older complaints. */
function officer_handover_proof(PDO $pdo,array $c,int $stage,?array $last): ?array
{
    try {
        $q=$pdo->prepare(
            'SELECT t.original_stage_started_at,t.original_due_at,t.previous_officer_id,
                    t.new_officer_id,t.transferred_at,t.escalation_stage,
                    p.assigned_at AS previous_at,p.unassigned_at AS previous_end,
                    p.is_current AS previous_current,a.assigned_at AS current_at,
                    a.assigned_by,b.approved_by
             FROM officer_transfer_complaints t
             JOIN officer_transfers b ON b.id=t.transfer_id AND b.source_officer_id=t.previous_officer_id
             JOIN complaint_assignments a ON a.id=t.new_assignment_id AND a.complaint_id=t.complaint_id
                 AND a.officer_id=t.new_officer_id AND a.is_current=1
             JOIN complaint_assignments p ON p.id=t.previous_assignment_id AND p.complaint_id=t.complaint_id
                 AND p.officer_id=t.previous_officer_id
             WHERE t.complaint_id=? AND t.new_officer_id=? AND t.escalation_stage=? LIMIT 2');
        $q->execute([(int)$c['id'],(int)$c['assigned_officer_id'],$stage]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1)return null;
        $r=$rows[0];
        if((int)$r['previous_current']!==0 || (int)$r['approved_by']<1
            || (int)$r['assigned_by']!==(int)$r['approved_by']
            || $r['previous_end']!==$r['current_at'] || $r['current_at']!==$r['transferred_at']
            || $r['previous_at']>$r['current_at']
            || $r['original_stage_started_at']>$r['previous_at']
            || $r['original_due_at']!==($c['due_at']??null)
            || ($last && ($r['original_stage_started_at']!==$last['escalated_at']
                         || (int)$last['level_no']!==$stage)))return null;
        return $r;
    }catch(PDOException $e){
        if((string)$e->getCode()==='42S02')return null;
        throw $e;
    }
}
