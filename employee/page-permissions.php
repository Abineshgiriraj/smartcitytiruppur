<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/administration-workspace.php';
$user=require_roles(['Super Admin','Admin']);
require_permission('roles.view');
$pageTitle='Role & Page Access Management';
$roles=known_user_roles();$catalog=role_feature_catalog();
$selectedRole=is_string($_GET['role']??null)?$_GET['role']:'Call Centre';
if(!in_array($selectedRole,$roles,true))$selectedRole='Call Centre';
$state=role_feature_state();$invalid=!empty($state['invalid']);
$canEdit=$user['role']==='Super Admin'&&$selectedRole!=='Super Admin'&&!$invalid;
if($_SERVER['REQUEST_METHOD']==='POST'){
    require_roles(['Super Admin']);verify_csrf();
    $target=is_string($_POST['role']??null)?$_POST['role']:'';
    $action=$_POST['action']??'save';
    if(!in_array($target,$roles,true)||$target==='Super Admin'||!in_array($action,['save','reset'],true)){http_response_code(400);exit('Invalid role or action.');}
    $pdo=db();
    try{
        $pdo->beginTransaction();
        $seed=json_encode(['version'=>2,'roles'=>new stdClass()],JSON_THROW_ON_ERROR);
        $pdo->prepare('INSERT INTO system_settings(setting_key,setting_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE setting_key=setting_key')->execute(['role_page_features_v2',$seed]);
        $q=$pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key=? FOR UPDATE');
        $q->execute(['role_page_features_v2']);$data=json_decode((string)$q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
        if(($data['version']??null)!==2||!is_array($data['roles']??null))throw new RuntimeException('Existing feature configuration is invalid.');
        foreach($data['roles'] as $rules){if(!is_array($rules))throw new RuntimeException('Invalid saved role');foreach($rules as $value)if(!is_bool($value))throw new RuntimeException('Invalid saved permission');}
        $previous=$data['roles'][$target]??[];
        if(!hash_equals(hash('sha256',json_encode($previous,JSON_THROW_ON_ERROR)),(string)($_POST['revision']??'')))throw new RuntimeException('Permissions changed since this page was opened. Reload and review the current values.');
        if(empty($_POST['confirm_changes']))throw new RuntimeException('Confirm that you have reviewed the role changes.');
        if($action==='reset'){unset($data['roles'][$target]);}
        else{
            $posted=$_POST['features']??null;
            if(!is_array($posted))throw new RuntimeException('Invalid permission request.');
            $keys=array_keys(array_filter($catalog,static fn($entry,$key)=>role_feature_grantable($target,$key),ARRAY_FILTER_USE_BOTH));
            $next=administration_permission_choices($previous,$keys,$posted);
            $data['roles'][$target]=$next;
        }
        $after=$data['roles'][$target]??[];
        $pdo->prepare('UPDATE system_settings SET setting_value=?,updated_at=NOW() WHERE setting_key=?')->execute([json_encode($data,JSON_THROW_ON_ERROR),'role_page_features_v2']);
        $pdo->prepare('INSERT INTO audit_logs(user_id,action,entity_type,entity_id,details_json,ip_address,user_agent) VALUES(?,?,?,NULL,?,?,?)')->execute([
            (int)$user['id'],'role_features_'.$action,'role',json_encode(['target_role'=>$target,'previous'=>$previous,'after'=>$after],JSON_THROW_ON_ERROR),$_SERVER['REMOTE_ADDR']??null,substr($_SERVER['HTTP_USER_AGENT']??'',0,500)
        ]);
        $pdo->commit();flash('success',$action==='reset'?'Role restored to inherited permissions.':'Role permissions saved.');
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();log_message('Feature save: '.$e->getMessage());flash('danger',APP_ENV==='local'?$e->getMessage():'Unable to save feature permissions.');}
    redirect('employee/page-permissions.php?role='.rawurlencode($target));
}
$target=['role'=>$selectedRole];
$stored=$state['roles'][$selectedRole]??[];
$revision=hash('sha256',json_encode($stored,JSON_THROW_ON_ERROR));
$countStmt=db()->prepare('SELECT COUNT(*) FROM users WHERE role=? AND is_active=1');$countStmt->execute([$selectedRole]);$affected=(int)$countStmt->fetchColumn();$groups=[];$allowed=0;$total=0;
foreach($catalog as $key=>$entry){
    // Show staff menus for every role; show personal officer pages only for the officer portal.
    if($entry['group']==='My Workspace'&&!in_array($selectedRole,['Field Officer','Officer'],true))continue;
    $groups[$entry['group']][$entry['menu']][$key]=$entry;
    if(role_feature_allowed($target,$key))$allowed++;
    $total++;
}
$history=[];
if($user['role']==='Super Admin'){
    $history=db()->query("SELECT a.created_at,a.action,a.details_json,u.full_name FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.action IN ('role_features_save','role_features_reset') ORDER BY a.id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
}
include __DIR__.'/../includes/employee-header.php';
?>
<?php require_once __DIR__.'/../includes/administration-workspace.php'; administration_workspace($user,'accounts','page-permissions.php','Manage role access','Choose a role, review its current access and change only the permissions you intend. Data scope and protected role restrictions remain enforced.'); ?>

<style>
.rp-hero{background:linear-gradient(120deg,#103653,#17637e);border-radius:16px;color:#fff;padding:1.5rem}
.rp-group{border:1px solid #dce8f0;border-radius:12px;overflow:hidden;background:#fff}
.rp-group-title{background:#eaf3f8;padding:.85rem 1rem;color:#103653;font-weight:750}
.rp-menu{border-bottom:1px solid #e7edf2;padding:.85rem 1rem}
.rp-menu:last-child{border:0}.rp-menu summary{cursor:pointer;list-style:none}.rp-menu summary::-webkit-details-marker{display:none}
.rp-row{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:.65rem 0;border-top:1px solid #eef2f6}
.rp-preview{background:#103653;color:white;border-radius:12px;padding:1rem;position:sticky;top:1rem}
.rp-preview h6{font-size:.7rem;text-transform:uppercase;color:#b1d0e4;margin:1rem 0 .4rem}.rp-preview-menu{padding:.4rem .3rem;font-size:.85rem}
.rp-count{font-size:1.6rem;font-weight:750;color:#103653}.rp-row select{width:115px;flex-shrink:0}
</style>
<div class="rp-hero mb-4"><div class="small text-white-50">ADMINISTRATION / ACCESS CONTROL</div><h1 class="h3 fw-bold mb-1">Role &amp; Page Access Management</h1><p class="mb-0 text-white-50">Manage navigation and feature permissions for employee roles.</p></div>
<div class="alert alert-info small">Super Admin can grant and revoke reviewed features. Protected actions and existing data scope remain enforced. Staff Activity &amp; Performance and Super Admin recovery access are exclusive. Public citizen registration remains available.</div>
<?php if($invalid):?><div class="alert alert-danger">Feature settings are invalid. Changes are blocked for safety.</div><?php endif;?>
<div class="card content-card p-3 mb-3"><form method="get" class="row g-2 align-items-end"><div class="col-md-6"><label for="rp-role" class="form-label fw-semibold">Select user role</label><select id="rp-role" name="role" class="form-select" onchange="this.form.submit()"><?php foreach($roles as $r):?><option <?=$r===$selectedRole?'selected':''?>><?=e($r)?></option><?php endforeach;?></select></div><div class="col-auto"><button class="btn btn-outline-primary">View permissions</button></div></form></div>
<form method="post" id="rp-form">
<?=csrf_field()?><input type="hidden" name="role" value="<?=e($selectedRole)?>"><input type="hidden" name="revision" value="<?=e($revision)?>"><div class="adw-help"><strong><?=e($selectedRole)?></strong> — <?=e(administration_role_description($selectedRole))?><br><?=number_format($affected)?> active accounts use this role. Use role default inherits access; Allow and Deny are explicit overrides.</div>
<div class="row g-3 mb-3">
<?php foreach(['total'=>['Total features',$total],'allowed'=>['Allowed',$allowed],'denied'=>['Denied',$total-$allowed]] as $key=>$stat):?><div class="col-4"><div class="card content-card p-3"><div class="small text-muted"><?=e($stat[0])?></div><div class="rp-count" id="rp-<?=$key?>"><?=$stat[1]?></div></div></div><?php endforeach;?>
</div>
<div class="d-flex flex-wrap gap-2 mb-3">
<?php if($canEdit):?><button type="button" class="btn btn-sm btn-outline-secondary" data-bulk="inherit">Use defaults for all editable features</button><button type="submit" class="btn btn-sm btn-outline-secondary" name="action" value="reset" onclick="return confirm('Restore inherited permissions for this role?')">Restore role defaults</button><?php endif;?>
<div class="ms-auto"><input class="form-control form-control-sm" type="search" id="rp-search" placeholder="Search menus or features" aria-label="Search menus or features"></div></div>
<div class="row g-3">
<div class="col-xl-9">
<?php foreach($groups as $group=>$menus):?><section class="rp-group mb-3"><div class="rp-group-title"><?=e($group)?></div>
<?php foreach($menus as $menu=>$features):?><details class="rp-menu" data-menu="<?=e($menu)?>" data-group="<?=e($group)?>"><summary class="d-flex align-items-center gap-2 mb-2"><i class="bi bi-chevron-down text-primary"></i><strong><?=e($menu)?></strong><span class="ms-auto small text-muted rp-menu-count"></span></summary>
<?php if($canEdit):?><div class="d-flex gap-2 mb-2"><button type="button" class="btn btn-sm btn-outline-secondary py-0" data-menu-bulk="inherit">Use defaults for this group</button></div><?php endif;?>
<?php foreach($features as $key=>$entry):
$grant=role_feature_grantable($selectedRole,$key);$on=role_feature_allowed($target,$key);$default=role_feature_default($target,$key);$editable=$canEdit&&$grant;$selection=$editable?(array_key_exists($key,$stored)?($stored[$key]?'allow':'deny'):'inherit'):($on?'allow':'deny');
?><div class="rp-row" data-feature="<?=e($key)?>" data-label="<?=e($entry['label'])?>" data-page="<?=$entry['action']?'0':'1'?>">
<div><div class="fw-semibold small"><?=e($entry['label'])?></div><div class="small text-muted"><?php if(!$grant):?>Protected for this role<?php elseif(!$default):?>Optional grant<?php else:?>Inherited access allowed<?php endif;?><?php if($entry['action']):?> · Action<?php endif;?></div></div>
<select aria-label="<?=e($entry['label'])?>" class="form-select form-select-sm rp-choice" data-default="<?=$default?'allow':'deny'?>" data-initial="<?=e($selection)?>" <?=$editable?'name="features['.e($key).']"':'disabled'?>>
<?php if($editable):?><option value="inherit" <?=$selection==='inherit'?'selected':''?>>Use role default (<?=$default?'Allow':'Deny'?>)</option><?php endif;?><option value="allow" <?=$selection==='allow'?'selected':''?>>Allow</option><option value="deny" <?=$selection==='deny'?'selected':''?>>Deny</option></select></div><?php endforeach;?>
</details><?php endforeach;?></section><?php endforeach;?>
<?php if($canEdit):?><div class="card content-card p-3 mb-4"><p class="small mb-2" id="rp-changes">No permission changes selected.</p><ul id="rp-change-list" class="small mb-3"></ul><label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirm_changes" value="1" required><span class="form-check-label">I reviewed the changes for this role and understand they affect all accounts with the role.</span></label><button class="btn btn-primary" name="action" value="save"><i class="bi bi-shield-check me-1"></i> Save permissions for <?=e($selectedRole)?></button><small class="text-muted mt-2">Changes apply to the selected role. Existing role data scope does not change.</small></div><?php endif;?>
</div><div class="col-xl-3"><div class="rp-preview"><strong>TIRUPPUR</strong><div class="small text-white-50 mb-2">Configured navigation preview</div><div id="rp-preview"></div><small class="text-white-50">Preview reflects selected page features; dependent route checks may further restrict access.</small></div></div></div></form>
<?php if($user['role']==='Super Admin'):?><div class="card content-card p-3 mt-3"><h2 class="h5 fw-bold">Permission change history</h2><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Date</th><th>Changed by</th><th>Role</th><th>Change</th></tr></thead><tbody>
<?php foreach($history as $h):$d=json_decode($h['details_json']??'',true)?:[];?><tr><td><?=e($h['created_at'])?></td><td><?=e($h['full_name']??'Historical administrator')?></td><td><?=e($d['target_role']??'—')?></td><td><details><summary><?=e($h['action']==='role_features_reset'?'Restored defaults':'Saved permissions')?></summary><?php foreach($catalog as $key=>$entry):$before=$d['previous'][$key]??null;$after=$d['after'][$key]??null;if($before===$after)continue;?><div class="small"><?=e($entry['menu'].' / '.$entry['label'])?>: <?=$before===null?'Inherited':($before?'Allow':'Deny')?> → <?=$after===null?'Inherited':($after?'Allow':'Deny')?></div><?php endforeach;?></details></td></tr><?php endforeach;?>
<?php if(!$history):?><tr><td colspan="4" class="text-muted">No feature changes recorded yet.</td></tr><?php endif;?></tbody></table></div></div><?php endif;?>
<script>
(()=>{const form=document.getElementById('rp-form'),menus=[...form.querySelectorAll('[data-menu]')],choices=[...form.querySelectorAll('.rp-choice')];const effective=x=>x.value==='inherit'?x.dataset.default:x.value;function render(){let allowed=choices.filter(x=>effective(x)==='allow').length;const changed=choices.filter(x=>!x.disabled&&x.value!==x.dataset.initial).length;const indicator=document.getElementById('rp-changes');if(indicator)indicator.textContent=changed+' feature setting(s) changed. Review all changes before saving.';const list=document.getElementById('rp-change-list');if(list){list.replaceChildren();for(const x of choices){if(x.disabled||x.value===x.dataset.initial)continue;const li=document.createElement('li');const label=x.closest('[data-feature]').dataset.label;const describe=v=>v==='inherit'?'Use role default ('+x.dataset.default+')':v;li.textContent=label+': '+describe(x.dataset.initial)+' → '+describe(x.value);list.append(li);}}document.getElementById('rp-allowed').textContent=allowed;document.getElementById('rp-denied').textContent=choices.length-allowed;const preview=document.getElementById('rp-preview');preview.replaceChildren();let group='';for(const m of menus){const rows=[...m.querySelectorAll('[data-feature]')];const on=rows.filter(r=>effective(r.querySelector('select'))==='allow');m.querySelector('.rp-menu-count').textContent=on.length+'/'+rows.length+' allowed';if(!on.some(r=>r.dataset.page==='1'))continue;if(group!==m.dataset.group){group=m.dataset.group;const h=document.createElement('h6');h.textContent=group;preview.append(h);}const div=document.createElement('div');div.className='rp-preview-menu';div.textContent=m.dataset.menu;preview.append(div);}}function bulk(scope,value){scope.querySelectorAll('.rp-choice:not(:disabled)').forEach(x=>x.value=value);render();}form.addEventListener('change',render);form.addEventListener('submit',e=>{if(!form.querySelector('[name=confirm_changes]')?.checked){e.preventDefault();alert('Review and confirm the permission changes first.');}});form.querySelectorAll('[data-bulk]').forEach(b=>b.addEventListener('click',()=>bulk(form,b.dataset.bulk)));form.querySelectorAll('[data-menu-bulk]').forEach(b=>b.addEventListener('click',()=>bulk(b.closest('[data-menu]'),b.dataset.menuBulk)));document.getElementById('rp-search').addEventListener('input',e=>{const q=e.target.value.toLowerCase().trim();for(const m of menus){let found=false;for(const row of m.querySelectorAll('[data-feature]')){const show=(m.dataset.menu+' '+row.dataset.label).toLowerCase().includes(q);row.hidden=!show;found||=show;}m.hidden=!found;if(q&&found)m.open=true;}});render();})();
</script>
<?php include __DIR__.'/../includes/employee-footer.php';?>
