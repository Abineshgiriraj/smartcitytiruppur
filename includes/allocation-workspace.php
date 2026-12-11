<?php
declare(strict_types=1);

/** Presentation helpers for the existing three protected admin routes. */
function allocation_workspace_nav(array $user,string $active): void {
    $tabs=[
        ['review','Review complaints','routing-analysis.php','routing','bi-clipboard-check','complaints.view'],
        ['test','Test allocation','allocation-inspector.php','allocation-inspector','bi-search',null],
        ['mapping','Escalation & mapping','officer-readiness.php','mapping-readiness','bi-diagram-3',null],
        ['history','History & audit','routing-analysis.php?view=history','routing','bi-clock-history','complaints.view'],
    ];
    ?>
    <style>
    .aw-header{padding:1.15rem 1.35rem;background:#fff;border:1px solid #dbe7ef;border-radius:16px;margin-bottom:1rem}
    .aw-tabs{display:flex;flex-wrap:wrap;gap:.5rem;border-top:1px solid #e0ebf2;padding-top:1rem;margin-top:1rem}
    .aw-tabs a{display:inline-flex;align-items:center;gap:.45rem;text-decoration:none;padding:.65rem .85rem;border-radius:8px;color:#265571;border:1px solid #dbe7ef;font-weight:600}
    .aw-tabs a[aria-current=page]{background:#146c94;color:#fff;border-color:#146c94}
    .aw-kpi{display:block;text-decoration:none;color:inherit;border:1px solid #dbe7ef;background:#fff;border-radius:12px;padding:1rem;height:100%}
    .aw-kpi:hover{border-color:#146c94;color:inherit}
    .aw-kpi[aria-current=true]{border:2px solid #146c94}
    .aw-kpi strong{display:block;font-size:1.65rem;line-height:1.25;color:#153952;margin:.25rem 0}
    .aw-help{border-left:4px solid #2582a5;padding:.85rem 1rem;background:#eaf5fa;border-radius:8px}
    .aw-technical{margin-top:.5rem;color:#536c7e;font-size:.82rem}
    .aw-technical summary{cursor:pointer;color:#176b90;font-weight:600}
    .aw-table td{vertical-align:top}
    .aw-table th{white-space:normal}
    .aw-result{border:1px solid #dbe7ef;border-radius:12px;padding:1rem}
    @media(max-width:700px){.aw-tabs a{flex:1 1 42%;font-size:.85rem}.aw-header{padding:1rem}}
    </style>
    <header class="aw-header">
      <h1 class="h3 fw-bold mb-1">Allocation &amp; Review</h1>
      <p class="text-muted mb-0">Check who handles complaints, test new assignments and manage escalation responsibilities.</p>
      <nav class="aw-tabs" aria-label="Allocation and review sections">
        <?php foreach($tabs as [$key,$label,$path,$feature,$icon,$extra]):
          if (!can_access_permission($user,'masters.view') || ($extra && !can_access_permission($user,$extra)) || !role_feature_allowed($user,$feature)) continue; ?>
          <a href="<?= e(url('employee/'.$path)) ?>" <?= $active===$key?'aria-current="page"':'' ?>><i class="bi <?= e($icon) ?>" aria-hidden="true"></i><?= e($label) ?></a>
        <?php endforeach; ?>
      </nav>
    </header>
    <?php
}
function allocation_review_presentation(string $state): array {
    return match($state) {
        'retain'=>['Correctly assigned','success','Keep the current officer. Follow up on resolution if overdue.'],
        'candidate'=>['Suggested officer','info','Check the suggested officer. Use the verified assignment or transfer workflow to make a change.'],
        'no_candidate'=>['No suitable officer found','danger','Check the department, category and ward mapping.'],
        'terminal'=>['No reassignment needed','secondary','This complaint is closed, rejected or deleted.'],
        default=>['Needs attention','warning','Review the reason before making any assignment changes.'],
    };
}
/**
 * Read-only forecast of the current registration routing decision. It deliberately
 * does not call the writer, lock rows, register a complaint or grant approval.
 * Registration rechecks the data at execution time; multiple exact rules are
 * flagged rather than promising an arbitrary winner.
 */
function allocation_preview_initial(PDO $pdo,int $dept,int $cat,int $zone,int $ward): array {
    $result=['state'=>'unassigned','officer'=>null,'source'=>'','reason'=>'','stages'=>[],'days'=>null,'candidate_count'=>0,'specialist_reason'=>''];
    if (!valid_complaint_routing_context($pdo,$dept,$cat,$zone,$ward)) {
        $result['state']='invalid';$result['reason']='The category, department, zone or ward is not valid.';return $result;
    }
    $policy=pdf_policy_routing_ready($pdo,$cat);
    $first=$policy?pdf_policy_stage($policy,1):null;
    $result['stages']=$policy['stages']??[];
    $quarantine=pdf_stage1_quarantined_reason($cat);
    $selected=null;$exact=false;
    if (!$first || (int)$first['period_days']<=0) {
        $result['specialist_reason']='No usable first-level escalation policy is configured.';
    } elseif ($quarantine!==null) {
        $result['specialist_reason']='This category requires administrative review: '.$quarantine;
    } else {
        $q=$pdo->prepare('SELECT da.officer_id AS id,da.escalation_days,o.officer_name,o.designation
          FROM department_allocations da JOIN officers o ON o.id=da.officer_id AND o.is_active=1
          WHERE da.department_id=? AND da.category_id=? AND da.zone_id=? AND da.ward_id=? AND da.stage_no=1 AND da.is_active=1 LIMIT 2');
        $q->execute([$dept,$cat,$zone,$ward]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>1) {
            $result['state']='review';$result['reason']='Multiple active exact rules exist. Review them before relying on a predicted assignment.';return $result;
        }
        if ($rows) {
            $selected=$rows[0];$exact=true;$result['source']='Exact allocation rule';
        } else {
            $candidates=pdf_routing_candidates($pdo,$cat,1,$dept,$ward);
            $result['candidate_count']=count($candidates);
            $selected=pdf_pick_least_loaded_officer($pdo,$candidates);
            $result['source']='Eligible mapped officer (ward first, then workload)';
        }
        if (!$selected) {
            $result['specialist_reason']='No eligible mapped specialist was found.';
        } else {
            $id=(int)$selected['id'];
            $q=$pdo->prepare('SELECT designation FROM officers WHERE id=? LIMIT 1');$q->execute([$id]);$title=$q->fetchColumn();
            $override=has_verified_exact_allocation_rule($pdo,$dept,$cat,$ward,1,$id);
            if (!officer_stage_authorized($pdo,$cat,1,$id,$dept,$ward) || $title===false ||
                (!$override && !pdf_policy_role_matches((string)$first['role_label'],(string)$title))) {
                $result['specialist_reason']='The selected specialist does not pass the current role or mapping checks.';
            } elseif ($exact && (int)$selected['escalation_days']!==(int)$first['period_days']) {
                $result['specialist_reason']='The exact rule deadline conflicts with the official first-level period.';
            } else {
                $result['state']='specialist';$result['officer']=$selected;$result['days']=(int)$first['period_days'];
                $result['reason']='This officer passes the current specialist selection checks. Registration will validate again.';
                return $result;
            }
        }
    }
    // Registration attempts intake after specialist allocation returns no officer.
    if ($quarantine!==null) {
        $intake=configured_central_intake_officer($pdo);$source='Central intake (category requires review)';
    } else {
        $intake=pdf_pick_least_loaded_officer($pdo,department_intake_candidates($pdo,$dept,$cat,$ward));
        $source='Department intake';
        if (!$intake) {$intake=configured_central_intake_officer($pdo);$source='Central intake';}
    }
    if ($intake) {
        $result['state']='intake';$result['officer']=$intake;$result['source']=$source;
        $result['reason']='A new complaint may be assigned to intake for further review, not to a Level 1 specialist.';
    } else {
        $result['source']='No assignment';$result['reason']='No eligible intake officer was found. A new complaint may remain unassigned.';
    }
    return $result;
}
