<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/complaint-journey.php';
require_once __DIR__ . '/includes/citizen-contact-sharing.php';
header('Cache-Control: no-store, private');

require_once __DIR__ . '/includes/tracking-otp.php';
$pageTitle = 'Complaint Status';
$activePage = 'complaints';
$errors=[];$complaints=[];
$pdo=db();
$referenceNo=normalize_complaint_reference_input((string)($_GET['reference_no']??''));
$mobileNo='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    $action=(string)($_POST['tracking_action']??'');
    try {
        if($action==='end'){sctrack_clear();redirect('complaint-status.php');}
        if($action==='send_reference'||$action==='send_mobile'){
            $mode=$action==='send_reference'?'reference':'mobile';
            $referenceNo=normalize_complaint_reference_input((string)($_POST['reference_no']??''));
            $mobileNo=trim((string)($_POST['mobile_no']??''));
            $result=sctrack_send($pdo,$mode,$mode==='reference'?$referenceNo:$mobileNo);
        }elseif($action==='resend'){
            $pending=$_SESSION['tracking_sms_issued']??[];
            $mode=(string)($pending['mode']??'');
            $result=sctrack_send($pdo,$mode,(string)($mode==='reference'?($pending['reference']??''):($pending['mobile']??'')));
        }elseif($action==='verify'){
            $result=sctrack_verify($pdo,trim((string)($_POST['otp']??'')));
            if($result['ok'])redirect($result['redirect']);
        }else{
            $result=['ok'=>false,'message'=>'Choose reference number or mobile number to track your complaint.'];
        }
        if(!$result['ok'])$errors[]=$result['message'];
        else redirect('complaint-status.php?otp=1');
    }catch(Throwable $e){log_message('Tracking OTP operation failed.');$errors[]='Unable to complete verification. Please try again later.';}
}
$grant=sctrack_grant($pdo);
if($referenceNo!==''){
    $q=$pdo->prepare('SELECT id,reference_no,mobile_no FROM complaints WHERE reference_no=? AND is_deleted=0 LIMIT 1');
    $q->execute([$referenceNo]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if($row&&sctrack_grant_matches($grant,$row,time()))redirect('complaint-view.php?reference_no='.rawurlencode($referenceNo));
}
$pending=$_SESSION['tracking_sms_issued']??[];
$showOtp=!empty($pending['id']) && (isset($_GET['otp']) || ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['tracking_action']??'',['verify','resend'],true)));
if($grant){
    $where=$grant['mode']==='mobile'?sctrack_mobile_sql('c.mobile_no').' IN (?,?)':'c.id=? AND c.reference_no=?';
    $params=$grant['mode']==='mobile'?[$grant['mobile'],'91'.$grant['mobile']]:[$grant['complaint_id'],$grant['reference']];
    $q=$pdo->prepare("SELECT c.*, COALESCE(cc.category_name,'—') AS category_name, COALESCE(w.ward_no,'—') AS ward_no
        FROM complaints c LEFT JOIN complaint_categories cc ON cc.id=c.category_id LEFT JOIN wards w ON w.id=c.ward_id
        WHERE c.is_deleted=0 AND ".$where." ORDER BY c.created_at DESC,c.id DESC");
    $q->execute($params);
    $complaints=array_values(array_filter($q->fetchAll(PDO::FETCH_ASSOC),fn($row)=>sctrack_grant_matches($grant,$row,time())));
}
$showQuickServices = false;
include __DIR__ . '/includes/header.php';
?>
<section class="tracking-hero">
    <div class="container-xxl">
        <div class="tracking-layout">
            <div>
                <h1 class="hero-title"><?= e(t('TRACKING')) ?></h1>
                <?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
                <p class="text-white-50 mb-4"><?= e(t('Enter your complaint reference number or registered mobile number. OTP verification is required.')) ?></p>
                <form method="post" class="mb-3" action="<?= e(url('complaint-status.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="tracking_action" value="send_reference">
                    <label for="tracking_reference" class="form-label text-white"><?= e(t('Complaint Reference Number')) ?></label>
                    <div class="d-flex gap-2">
                        <div class="tracking-input flex-grow-1"><input class="form-control" id="tracking_reference" name="reference_no" maxlength="50" value="<?= e($referenceNo) ?>" placeholder="<?= e(t('Complaint Reference No')) ?>" required><i class="bi bi-file-text"></i></div>
                        <button class="btn btn-primary px-4" type="submit"><i class="bi bi-search me-1"></i><?= e(t('Track')) ?></button>
                    </div>
                </form>
                <div class="d-flex align-items-center gap-3 my-4 text-white-50"><hr class="flex-grow-1"><span>OR</span><hr class="flex-grow-1"></div>
                <form method="post" action="<?= e(url('complaint-status.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="tracking_action" value="send_mobile">
                    <label for="tracking_mobile" class="form-label text-white"><?= e(t('Registered Mobile Number')) ?></label>
                    <div class="d-flex gap-2">
                        <div class="tracking-input flex-grow-1"><input class="form-control" id="tracking_mobile" name="mobile_no" maxlength="10" inputmode="numeric" autocomplete="tel-national" pattern="[6-9][0-9]{9}" value="<?= e($mobileNo) ?>" placeholder="<?= e(t('Enter Mobile No')) ?>" required><i class="bi bi-shield-lock"></i></div>
                        <button class="btn btn-primary px-4" type="submit"><i class="bi bi-search me-1"></i><?= e(t('Track')) ?></button>
                    </div>
                </form>
                <p class="small text-white-50 mt-3"><i class="bi bi-shield-check me-1"></i><?= e(t('We send an OTP to the mobile number registered with your complaint.')) ?></p>
            </div>
            <aside class="side-service-panel" aria-label="<?= e(t('Quick Services')) ?>">
                <div class="side-service-title"><?= e(t('Quick Services')) ?></div>
                <a class="side-service-item" href="<?php echo e(url('new-complaint.php')); ?>"><i class="bi bi-pencil-square"></i><span><strong><?= e(t('New Complaint')) ?></strong><small><?= e(t('What is troubling you?')) ?></small></span></a>
                <a class="side-service-item" href="<?php echo e(url('complaint-status.php')); ?>"><i class="bi bi-search"></i><span><strong><?= e(t('Track Complaint')) ?></strong><small><?= e(t('What happened so far?')) ?></small></span></a>
                <a class="side-service-item" href="<?php echo e(url('contact.php')); ?>"><i class="bi bi-chat-dots"></i><span><strong><?= e(t('Contact Us')) ?></strong><small><?= e(t('Get in touch with us')) ?></small></span></a>
                <a class="side-service-item" href="<?php echo e(url('feedback.php')); ?>"><i class="bi bi-megaphone"></i><span><strong><?= e(t('Feedback')) ?></strong><small><?= e(t('Tell us what you think.')) ?></small></span></a>
            </aside>
        </div>
    </div>
</section>

<?php if($showOtp): ?>
<div class="modal fade" id="trackingOtpModal" tabindex="-1" aria-labelledby="trackingOtpTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title h5" id="trackingOtpTitle"><?= e(t('Verify Mobile Number')) ?></h2><a class="btn-close" href="<?= e(url('complaint-status.php')) ?>" aria-label="Close"></a></div>
    <div class="modal-body p-4">
      <div class="text-center mb-3"><i class="bi bi-shield-check fs-1 text-primary"></i>
      <?php if($pending['mode']==='reference'): ?><p class="fw-semibold mb-1"><?= e(t('Complaint Reference Number')) ?>: <?= e($pending['reference']) ?></p><?php endif; ?>
      <p><?= e(t('Enter the OTP sent to your registered mobile number ending in')) ?> <strong><?= e(substr($pending['mobile'],-4)) ?></strong>.</p></div>
      <?php if($errors): ?><div class="alert alert-danger"><?= e(implode(' ',$errors)) ?></div><?php endif; ?>
      <form method="post" action="<?= e(url('complaint-status.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="tracking_action" value="verify">
        <label class="form-label" for="trackingCode"><?= e(t('Enter 6-Digit OTP')) ?></label>
        <input class="form-control form-control-lg text-center" id="trackingCode" name="otp" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" autocomplete="one-time-code" required>
        <button class="btn btn-success w-100 mt-3" type="submit"><?= e(t($pending['mode']==='reference'?'Verify & View Complaint':'Verify & View My Complaints')) ?></button>
      </form>
      <form method="post" action="<?= e(url('complaint-status.php')) ?>" class="text-center mt-3">
        <?= csrf_field() ?><input type="hidden" name="tracking_action" value="resend">
        <button class="btn btn-link" id="trackingResend" type="submit"><?= e(t('Resend OTP')) ?></button>
      </form>
      <p class="small text-muted text-center mb-0"><?= e(t('OTP is valid for 5 minutes.')) ?></p>
    </div>
  </div></div>
</div>
<script>
document.addEventListener('DOMContentLoaded',()=>{
    const modal=document.getElementById('trackingOtpModal');
    if(window.bootstrap){new bootstrap.Modal(modal).show();modal.addEventListener('shown.bs.modal',()=>document.getElementById('trackingCode').focus());}
    else{modal.classList.remove('fade');modal.style.display='block';modal.classList.add('show');}
    const button=document.getElementById('trackingResend'), until=Date.now()+<?= max(0,60-(time()-(int)($pending['issued_at']??0))) ?>*1000;
    const tick=()=>{const seconds=Math.max(0,Math.ceil((until-Date.now())/1000));button.disabled=seconds>0;button.textContent=seconds?'Resend OTP in '+seconds+'s':'Resend OTP';};
    tick();setInterval(tick,1000);
});
</script>
<?php endif; ?>
<?php if($grant): ?>
<div class="container-xxl py-5">
    <?php $counts=['Pending'=>0,'Closed'=>0,'Rejected'=>0];foreach($complaints as &$item){$display=complaint_display_status($pdo,$item);$item['_tracking_status']=in_array($display,['Resolved','Closed'],true)?'Closed':($display==='Rejected'?'Rejected':'Pending');$counts[$item['_tracking_status']]++;}unset($item); ?>
    <div class="d-flex flex-wrap gap-3 justify-content-between align-items-center mb-4">
        <div><h2 class="h3 mb-1"><?= e(t('My Complaints')) ?></h2><span class="text-success small"><i class="bi bi-shield-check me-1"></i><?= e(t('Mobile number verified')) ?></span></div>
        <form method="post" action="<?= e(url('complaint-status.php')) ?>"><?= csrf_field() ?><input type="hidden" name="tracking_action" value="end"><button class="btn btn-outline-secondary" type="submit"><?= e(t('End Session')) ?></button></form>
    </div>
    <div class="row g-3 mb-4">
    <?php foreach(['Total Complaints'=>count($complaints)]+$counts as $label=>$count): ?>
      <div class="col-6 col-lg-3"><div class="card h-100 border-0 shadow-sm p-3"><span class="text-muted"><?= e(t($label)) ?></span><strong class="fs-2"><?= (int)$count ?></strong></div></div>
    <?php endforeach; ?>
    </div>
    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="trackingFilterText" placeholder="<?= e(t('Search by reference or category')) ?>"></div><div class="col-md-4"><select class="form-select" id="trackingFilterStatus"><option value=""><?= e(t('All')) ?></option><?php foreach(array_keys($counts) as $label): ?><option value="<?= e($label) ?>"><?= e(t($label)) ?></option><?php endforeach; ?></select></div></div>
    <div class="row g-3" id="trackingResults">
    <?php foreach($complaints as $item): ?>
        <div class="col-md-6 tracking-result" data-status="<?= e($item['_tracking_status']) ?>" data-search="<?= e($item['reference_no'].' '.$item['category_name']) ?>">
        <article class="card h-100 border-0 shadow-sm p-3"><div class="d-flex justify-content-between align-items-center mb-2"><strong class="text-primary">#<?= e($item['reference_no']) ?></strong><span class="badge text-bg-<?= $item['_tracking_status']==='Closed'?'success':($item['_tracking_status']==='Rejected'?'danger':'warning') ?>"><?= e(t($item['_tracking_status'])) ?></span></div>
        <h3 class="h5"><?= e(t($item['category_name'])) ?></h3><p class="small text-muted"><?= e(t('Ward')) ?> <?= e((string)$item['ward_no']) ?> · <?= e(date('d-m-Y',strtotime($item['created_at']))) ?></p>
        <a class="btn btn-outline-primary mt-auto" href="<?= e(url('complaint-view.php?reference_no='.rawurlencode($item['reference_no']))) ?>"><?= e(t('View Complaint Details')) ?> <i class="bi bi-chevron-right"></i></a></article></div>
    <?php endforeach; ?>
    </div>
    <p id="trackingEmpty" class="text-center text-muted my-4" <?= $complaints?'hidden':'' ?>><?= e(t('No matching complaints.')) ?></p>
</div>
<script>
(()=>{const search=document.getElementById('trackingFilterText'),status=document.getElementById('trackingFilterStatus'),cards=[...document.querySelectorAll('.tracking-result')];function filter(){let shown=0;for(const card of cards){const visible=(!status.value||card.dataset.status===status.value)&&card.dataset.search.toLowerCase().includes(search.value.trim().toLowerCase());card.hidden=!visible;if(visible)shown++;}document.getElementById('trackingEmpty').hidden=shown!==0;}search.addEventListener('input',filter);status.addEventListener('change',filter);})();
</script>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
