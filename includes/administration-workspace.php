<?php
declare(strict_types=1);

/** Only links to existing, individually protected routes; never grants access. */
function administration_links(string $section): array {
    return match($section) {
      'officers'=>[
        ['officers.php','officers','Active officers','Search current municipal staff.'],
        ['officers.php?status=inactive','officers','Complaint history officers','View inactive officers retained for past complaints.'],
        ['officers.php?status=pending_inactive','officers','Inactive with pending work','Review assignments requiring handover.'],
        ['masters.php?section=officers','officer-master','Add officer','Create a municipal officer profile.'],
        ['masters.php?section=mappings','officer-mapping','Responsibilities','Assign departments, categories and wards.'],
        ['officer-transfer.php','officer-transfer','Transfer & retirement','Hand over pending work and review departures.'],
        ['user-mapping-details.php','mapping-details','Check service coverage','Find officers for a category and ward.'],
      ],
      'settings'=>[
        ['masters.php?section=departments','master-data','Departments','Manage complaint departments.'],
        ['masters.php?section=categories','master-data','Complaint categories','Manage service types and response times.'],
        ['masters.php?section=zones','master-data','Zones','Manage municipal zones.'],
        ['masters.php?section=wards','master-data','Wards','Manage wards within zones.'],
        ['masters.php?section=streets','master-data','Street records','Review the street master; public locality search uses separate legacy data.'],
        ['routing-configuration.php','routing-config-drafts','Officer & Escalation Configuration','Prepare future routing changes without altering complaints.'],
        ['masters.php?section=allocations','allocation-rules','Routing rules','Review exact officer rules.'],
        ['pdf-policy-review.php','pdf-review','Escalation policies','Review official roles and response periods.'],
        ['officer-approvals.php','stage-approvals','Officer approvals','Record official authorization.'],
        ['masters.php?section=settings','master-data','Website settings','Manage public contact information and central intake.'],
        ['master-control.php','advanced-masters','Advanced checks','Review designations, legacy records and technical details.'],
      ],
      'accounts'=>[
        ['users.php','users','User accounts','Find accounts, manage login access and create staff accounts.'],
        ['page-permissions.php','mapper','Role permissions','Review page and action access by role.'],
      ],
      default=>[],
    };
}
function administration_link_allowed(array $user,string $feature): bool {
    if (!role_feature_allowed($user,$feature)) return false;
    if ($feature==='officers') return true;
    if (!in_array($user['role']??'',['Super Admin','Admin'],true)) return false;
    if ($feature==='officer-transfer') return can_access_permission($user,'masters.manage') && can_access_permission($user,'complaints.update');
    return true;
}
function administration_task_link(array $user,string $path,string $feature,string $label): void {
    if(administration_link_allowed($user,$feature)) {
        echo '<a class="btn btn-outline-primary btn-sm" href="'.e(url('employee/'.$path)).'">'.e($label).'</a> ';
    }
}
function administration_workspace(array $user,string $section,string $active,string $heading,string $help): void {
    $titles=['officers'=>'Officer Management','settings'=>'Master & Settings','accounts'=>'Users & Permissions'];
    ?>
    <style>
    .adw{border:1px solid #dbe7ef;border-radius:14px;background:#fff;padding:1.1rem;margin-bottom:1rem}
    .adw-top{display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:1rem}
    .adw-top a,.adw-link{display:inline-block;padding:.5rem .75rem;border:1px solid #dbe7ef;border-radius:8px;text-decoration:none;color:#205a79}
    .adw-top a[aria-current],.adw-link[aria-current]{background:#146c94;color:white;border-color:#146c94}
    .adw-tasks{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.75rem}
    .adw-help{background:#eaf5fa;border-left:4px solid #2582a5;padding:.75rem 1rem;border-radius:6px;margin:1rem 0}
    .adw-kpi{background:#fff;border:1px solid #dbe7ef;border-radius:12px;padding:1rem;height:100%}
    .adw-kpi strong{display:block;font-size:1.6rem;color:#173b57}
    .adw-profile ul{padding-left:1.1rem;margin-bottom:.5rem}
    .adw-profile li{margin-bottom:.2rem}
    </style>
    <section class="adw">
      <div class="small text-muted fw-semibold">ADMINISTRATION</div>
      <h1 class="h3 fw-bold mb-1"><?=e($titles[$section]??'Administration')?></h1>
      <nav class="adw-top" aria-label="Administration sections">
      <?php foreach($titles as $key=>$title): foreach(administration_links($key) as [$path,$feature,$label,$desc]):
          if(!administration_link_allowed($user,$feature))continue; ?>
          <a href="<?=e(url('employee/'.$path))?>" <?=$key===$section?'aria-current="page"':''?>><?=e($title)?></a>
      <?php break;endforeach;endforeach;?>
      </nav>
      <h2 class="h5 fw-bold mb-1"><?=e($heading)?></h2><p class="text-muted mb-2"><?=e($help)?></p>
      <nav class="adw-tasks" aria-label="Available tasks">
      <?php foreach(administration_links($section) as [$path,$feature,$label,$desc]):
          if(!administration_link_allowed($user,$feature))continue;?>
          <a class="adw-link" title="<?=e($desc)?>" href="<?=e(url('employee/'.$path))?>" <?=$active===$path?'aria-current="page"':''?>><?=e($label)?></a>
      <?php endforeach;?>
      </nav>
    </section>
    <?php
}
function administration_role_description(string $role): string {
    return match($role) {
      'Super Admin'=>'Protected full administration and recovery access.',
      'Admin'=>'Manage permitted system administration tasks.',
      'Commissioner'=>'Monitor municipal complaints and permitted reports.',
      'Department Head'=>'Work within the assigned department.',
      'Zone Officer'=>'Work within the assigned zone.',
      'Ward Officer'=>'Work within the assigned ward.',
      'Call Centre'=>'Register complaints and assist citizens within permitted access.',
      'Field Officer','Officer'=>'Handle personal assigned complaints in the officer portal.',
      'Report User'=>'View permitted reports.',
      default=>'Review this role’s configured permissions.',
    };
}
/** Preserve inherited permissions rather than turning every default into an explicit override. */
function administration_permission_choices(array $previous,array $keys,array $posted): array {
    $next=$previous;
    foreach($keys as $key) {
        $value=$posted[$key]??null;
        if(!in_array($value,['inherit','allow','deny'],true)) throw new RuntimeException('Incomplete or invalid permission selection.');
        if($value==='inherit')unset($next[$key]);else $next[$key]=$value==='allow';
    }
    return $next;
}
