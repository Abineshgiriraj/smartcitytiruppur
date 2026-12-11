<?php
declare(strict_types=1);

/** Central registry for reviewed menu/page permissions. It never changes data scope. */
function role_feature_catalog(): array
{
    static $all = null;
    if ($all !== null) return $all;
    $all = [];
    $admin = ['Super Admin','Admin'];
    $manager = ['Super Admin','Admin','Commissioner','Department Head'];
    $global = ['Super Admin','Admin','Commissioner'];
    $intake = ['Call Centre','Report User'];
    $officer = ['Officer','Field Officer'];
    $add = static function(string $group,string $menu,string $key,string $label,string $target,?string $permission,array $roles=[],array $optional=[],bool $action=false) use (&$all):void {
        $all[$key]=compact('group','menu','label','target','permission','roles','optional','action');
    };
    $add('Workspace','Dashboard','dashboard','Overview','dashboard.php','dashboard.view');
    $add('Complaint Management','New Complaint','register','Register complaint','../new-complaint.php','complaints.update');
    $add('Complaint Management','All Complaints','complaints','All complaints','complaints.php','complaints.view');
    $add('Complaint Management','All Complaints','assigned','Assigned complaints','complaints.php?status=Assigned','complaints.view');
    $add('Complaint Management','All Complaints','reopened','Reopened complaints','complaints.php?status=Reopened','complaints.view');
    $add('Complaint Management','All Complaints','completed','Closed / resolved','complaint-centre.php?view=completed','complaints.view');
    $add('Complaint Management','All Complaints','repeated','Potential repeats','complaint-centre.php?view=repeated','complaints.view');
    $add('Complaint Management','All Complaints','detail','View complaint details and attachments','complaint-view.php','complaints.view');
    $add('Complaint Management','All Complaints','update','Update complaint status / assigned officer','','complaints.update',[],[],true);
    $add('Complaint Management','Escalation Centre','escalation-report','Escalation reports','escalation-reports.php','escalation.view',[], $intake);
    $add('Complaint Management','Escalation Centre','overdue','Overdue monitor','escalation.php','escalation.view',[], $intake);
    $add('Complaint Management','Escalation Centre','escalation-audit','Configuration audit','escalation-audit.php','masters.view',$admin);
    $add('Complaint Management','Allocation & Review','routing','Routing & reassignment','routing-analysis.php','masters.view',$admin);
    $add('Complaint Management','Allocation & Review','allocation-inspector','Allocation inspector','allocation-inspector.php','masters.view',$admin);
    $add('Complaint Management','Allocation & Review','mapping-readiness','Mapping readiness','officer-readiness.php','masters.view',$admin);
    $add('Complaint Management','Allocation & Review','routing-write','Apply reassignment (also requires complaint update and master edit)','','masters.manage',$admin,[],true);
    $add('Complaint Management','Citizen Feedback','feedback','View citizen feedback','feedback.php','feedback.view');
    $add('Complaint Management','Citizen Feedback','feedback-read','Mark feedback as read','','feedback.manage',[],[],true);
    foreach (role_feature_icts_reports() as $type=>$label) $add('Reports','Reports & Analytics','icts-'.$type,$label,'icts-reports.php?type='.$type,'reports.view');
    $add('Reports','Reports & Analytics','data-export','Data export report','reports.php','reports.view');
    $add('Reports','Reports & Analytics','category','Category dashboard','complaint-centre.php?view=category','complaints.view');
    $add('Reports','Reports & Analytics','zone','Zone dashboard','complaint-centre.php?view=zone','complaints.view');
    $add('Reports','Reports & Analytics','map','Area coverage','complaint-centre.php?view=map','complaints.view');
    $add('Reports','Reports & Analytics','report-download','Download CSV / report export','','reports.view',[],[],true);
    $add('Reports','Officer Performance','officer-report','Workload and performance','officer-complaint-report.php','complaints.view',$manager,$intake);
    $add('Reports','Officer Performance','legacy-report','Verified historical report','legacy-officer-report.php','complaints.view',$global,$intake);
    $add('Reports','Staff Activity & Performance','staff-performance','Staff activity and performance','staff-performance.php',null,['Super Admin']);
    $add('Administration','Officer Management','officers','Officer directory','officers.php','officers.view');
    $add('Administration','Officer Management','officer-transfer','Officer & Complaint Transfer','officer-transfer.php','masters.view',$admin);
    $add('Administration','Officer Management','officer-master','Officer master','masters.php?section=officers','masters.view',$admin);
    $add('Administration','Officer Management','officer-mapping','Officer mapping','masters.php?section=mappings','masters.view',$admin);
    $add('Administration','Officer Management','mapping-details','Mapping details','user-mapping-details.php','masters.view',$admin);
    $add('Administration','Master & Settings','master-data','Master data','masters.php','masters.view',$admin);
    $add('Administration','Master & Settings','routing-config-drafts','Officer & Escalation Configuration','routing-configuration.php','masters.view',$admin);
    $add('Administration','Master & Settings','allocation-rules','Allocation rules','masters.php?section=allocations','masters.view',$admin);
    $add('Administration','Master & Settings','pdf-review','PDF policy review','pdf-policy-review.php','masters.view',$admin);
    $add('Administration','Master & Settings','stage-approvals','Stage approvals','officer-approvals.php','masters.view',$admin);
    $add('Administration','Master & Settings','advanced-masters','Advanced masters','master-control.php','masters.view',$admin);
    $add('Administration','Master & Settings','master-write','Edit master data and approvals','','masters.manage',$admin,[],true);
    $add('Administration','Master & Settings','designation-write','Edit verified officer designations','','designations.manage',$admin,[],true);
    $add('Administration','Users & Permissions','users','Users and roles','users.php','users.view',$admin);
    $add('Administration','Users & Permissions','users-write','Create, manage and enable / disable users','','users.manage',$admin,[],true);
    $add('Administration','Users & Permissions','mapper','View access management','page-permissions.php','roles.view',$admin);
    $add('Administration','Users & Permissions','mapper-write','Save role permissions (Super Admin only)','','roles.manage',['Super Admin'],[],true);
    $add('My Workspace','Dashboard','my-dashboard','Officer dashboard','officer-dashboard.php',null,$officer);
    foreach ([''=>'All current','Assigned'=>'Needs action','Overdue'=>'Overdue','TransferredToMe'=>'Transferred to me','PreviouslyHandled'=>'Previously handled','In Progress'=>'In progress','Resolved'=>'Resolved','Closed'=>'Closed','Reopened'=>'Reopened'] as $status=>$label) {
        $add('My Workspace','My Complaints','my-list-'.($status===''?'all':strtolower(str_replace(' ','-',$status))),$label,'my-complaints.php'.($status===''?'':'?status='.rawurlencode($status)),null,$officer);
    }
    $add('My Workspace','My Complaints','my-history','Verified historical complaints','legacy-complaint-history.php',null,$officer);
    $add('My Workspace','My Complaints','my-detail','View own complaint details / attachments','officer-complaint.php',null,$officer);
    $add('My Workspace','My Complaints','my-update','Update own assigned complaint','','', $officer,[],true);
    $add('My Workspace','Citizen Feedback','my-feedback','Own feedback','officer-feedback.php',null,$officer);
    $add('My Workspace','My Profile','my-profile','My profile','officer-profile.php',null,$officer);
    return $all;
}
function role_feature_icts_reports():array {
    return ['department'=>'Department Wise Report','department-category'=>'Department Category Wise Report','zone-source'=>'Zone and Complaint Source Wise Report','zone-category'=>'Zonal Wise Category Report','periodical'=>'Periodical Report','ward'=>'Ward Wise Report','employee-grievance'=>'Employee Wise Grievance Report','rating'=>'Rating Abstract Report','department-performance'=>'Department Performance Report','employee-escalation'=>'Employee Wise Escalation Report','employee-performance'=>'Employee Performance Report'];
}
function role_feature_grantable(string $role,string $key):bool {
    $entry=role_feature_catalog()[$key]??null;
    if (!$entry || !in_array($role,known_user_roles(),true)) return false;
    if ($role==='Super Admin') return $entry['roles']===[] || in_array($role,$entry['roles'],true);
    if ($entry['roles'] && !in_array($role,$entry['roles'],true) && !in_array($role,$entry['optional'],true)) return false;
    $permission=$entry['permission'];
    return $permission===null || $permission==='' || role_permission_grantable($role,$permission);
}
function role_feature_default(array $user,string $key):bool {
    $entry=role_feature_catalog()[$key]??null;$role=(string)($user['role']??'');
    if (!$entry || !role_feature_grantable($role,$key)) return false;
    if ($entry['roles'] && !in_array($role,$entry['roles'],true)) return false;
    // Use existing permission matrix as the migration/default; optional grants stay off.
    return !$entry['permission'] || role_legacy_permission_access($user,$entry['permission']);
}
function role_feature_state():?array {
    static $loaded=false,$state=null;
    if($loaded)return $state;$loaded=true;
    try {
        $q=db()->prepare('SELECT setting_value FROM system_settings WHERE setting_key=? LIMIT 1');
        $q->execute(['role_page_features_v2']);$raw=$q->fetchColumn();
        if($raw===false)return null;
        $data=json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['version']??null)!==2||!is_array($data['roles']??null)) throw new RuntimeException('Invalid feature settings');
        foreach($data['roles'] as $role=>$rules) {
            if(!is_array($rules))throw new RuntimeException('Invalid role feature settings');
            foreach($rules as $key=>$value)if(!is_bool($value))throw new RuntimeException('Invalid feature value');
        }
        $state=$data;
    }catch(Throwable $e){log_message('Role feature settings unavailable: '.$e->getMessage());$state=['invalid'=>true];}
    return $state;
}
function role_feature_allowed(array $user,string $key):bool {
    $role=(string)($user['role']??'');
    if(!role_feature_grantable($role,$key))return false;
    if($role==='Super Admin')return true;
    $legacy=permission_matrix_state();$state=role_feature_state();
    if(!empty($legacy['invalid'])||!empty($state['invalid']))return false;
    $rules=$state['roles'][$role]??[];
    if(array_key_exists($key,$rules))return $rules[$key]===true;
    return role_feature_default($user,$key);
}
/** Returns a feature for the effective request, not merely a menu label. */
function role_feature_route(string $page,array $query,array $user):?string {
    $page=basename($page);
    $officer=in_array($user['role']??'',['Field Officer','Officer'],true);
    if(in_array($page,['complaint-view.php','download-attachment.php','officer-complaint.php'],true))return $officer?'my-detail':'detail';
    if($page==='dashboard.php'&&$officer)return 'my-dashboard';
    if($page==='new-complaint.php')return 'register';
    if($page==='icts-reports.php'){
        $type=$query['type']??'department';
        return 'icts-'.(is_string($type)&&isset(role_feature_icts_reports()[$type])?$type:'department');
    }
    if($page==='complaint-centre.php'){
        $view=$query['view']??'category';
        return is_string($view)&&in_array($view,['repeated','completed','category','zone','map'],true)?$view:'category';
    }
    if($page==='masters.php'){
        $section=$query['section']??'departments';
        return ['officers'=>'officer-master','mappings'=>'officer-mapping','allocations'=>'allocation-rules'][is_string($section)?$section:'']??'master-data';
    }
    if($page==='complaints.php'){
        $status=$query['status']??'';
        return $status==='Assigned'?'assigned':($status==='Reopened'?'reopened':'complaints');
    }
    if($page==='my-complaints.php'){
        $status=$query['status']??'';
        $key='my-list-'.strtolower(str_replace(' ','-',is_string($status)?$status:''));
        return isset(role_feature_catalog()[$key])?$key:'my-list-all';
    }
    foreach(role_feature_catalog() as $key=>$e)if(!$e['action']&&$e['target']===$page)return $key;
    return null;
}
function role_feature_request_page():?string {
    if(PHP_SAPI==='cli')return null;
    $file=realpath((string)($_SERVER['SCRIPT_FILENAME']??''));
    $root=realpath(dirname(__DIR__));
    if(!$file||!$root)return null;
    $file=str_replace('\\','/',$file);$root=rtrim(str_replace('\\','/',$root),'/');
    if(strncasecmp($file,$root.'/',strlen($root)+1)!==0)return null;
    $relative=substr($file,strlen($root)+1);
    if($relative==='new-complaint.php'||preg_match('~^employee/[^/]+\.php$~D',$relative))return basename($relative);
    return null;
}
function role_feature_deny():never {http_response_code(403);exit('Access denied by Role & Page Access Management.');}
/** Direct URLs and exports use the same checks as navigation. Existing route guards stay in place. */
function role_feature_enforce_request():void {
    $page=role_feature_request_page();if($page===null)return;
    if($page!=='new-complaint.php'&&!role_feature_route($page,$_GET,['role'=>'Admin']))return;
    $user=current_user();if(!$user)return; // existing route guards handle anonymous requests; citizen form stays public.
    if($user['role']==='Super Admin')return;
    $key=role_feature_route($page,$_GET,$user);if($key===null)return;
    $state=role_feature_state();
    // The public form was historically available even to a signed-in visitor. Only explicit
    // registration settings restrict authenticated sessions; citizens without a login are unaffected.
    if($page==='new-complaint.php'&&!array_key_exists('register',$state['roles'][$user['role']]??[]))return;
    if($page==='icts-reports.php'&&!isset($_GET['type'])&&!role_feature_allowed($user,$key)){
        foreach(role_feature_icts_reports() as $type=>$label)if(role_feature_allowed($user,'icts-'.$type)){
            if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'||isset($_GET['export']))role_feature_deny();
            redirect('employee/icts-reports.php?'.http_build_query(array_replace($_GET,['type'=>$type])));
        }
    }
    if(!role_feature_allowed($user,$key))role_feature_deny();
    if(isset($_GET['export'])&&$_GET['export']!==''&&!role_feature_allowed($user,'report-download'))role_feature_deny();
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        $actionKey=match($page){
            'complaint-view.php'=>$key==='my-detail'?'my-update':'update',
            'feedback.php'=>'feedback-read','users.php'=>'users-write',
            'routing-analysis.php'=>'routing-write','masters.php','pdf-policy-review.php','officer-approvals.php','officer-readiness.php'=>'master-write',
            'master-control.php'=>'designation-write','page-permissions.php'=>'mapper-write',default=>null,
        };
        if($actionKey!==null&&!role_feature_allowed($user,$actionKey))role_feature_deny();
    }
}
/** Shared action permissions are still checked by the original handlers and AJAX controllers. */
function role_feature_action_override(array $user,string $permission):?bool {
    $key=['complaints.update'=>'update','feedback.manage'=>'feedback-read','masters.manage'=>'master-write','designations.manage'=>'designation-write','users.manage'=>'users-write','roles.manage'=>'mapper-write'][$permission]??null;
    if(!$key)return null;
    $role=(string)($user['role']??'');
    if($role==='Super Admin')return null;
    $state=role_feature_state();
    if(!empty($state['invalid']))return false;
    $rules=$state['roles'][$role]??[];
    if(!array_key_exists($key,$rules))return null;
    return role_feature_allowed($user,$key);
}
/** Only the specific route's read permission may be granted, not unrelated actions or global scope. */
function role_feature_request_grant(array $user,string $permission):bool {
    $page=role_feature_request_page();if(!$page)return false;
    $key=role_feature_route($page,$_GET,$user);$e=$key?role_feature_catalog()[$key]??null:null;
    if(!$e||$e['action']||$e['permission']!==$permission||!str_ends_with($permission,'.view'))return false;
    return role_feature_allowed($user,$key);
}
