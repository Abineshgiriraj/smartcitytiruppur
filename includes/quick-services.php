<section class="quick-services-band">
    <div class="container-xxl">
        <h2 class="visually-hidden"><?= e(t('Quick Services')) ?></h2>
        <div class="row g-0 quick-service-grid">
            <div class="col-md-6 col-xl-3">
                <a class="quick-service-link" href="<?php echo e(url('new-complaint.php')); ?>">
                    <i class="bi bi-pencil-square"></i>
                    <span><strong><?= e(t('New Complaint')) ?></strong><small><?= e(t('What is troubling you?')) ?></small></span>
                </a>
            </div>
            <div class="col-md-6 col-xl-3">
                <a class="quick-service-link" href="<?php echo e(url('complaint-status.php')); ?>">
                    <i class="bi bi-search"></i>
                    <span><strong><?= e(t('Track Complaint')) ?></strong><small><?= e(t('What happened so far?')) ?></small></span>
                </a>
            </div>
            <div class="col-md-6 col-xl-3">
                <a class="quick-service-link" href="<?php echo e(url('contact.php')); ?>">
                    <i class="bi bi-chat-dots"></i>
                    <span><strong><?= e(t('Contact Us')) ?></strong><small><?= e(t('Get in touch with us')) ?></small></span>
                </a>
            </div>
            <div class="col-md-6 col-xl-3">
                <a class="quick-service-link" href="<?php echo e(url('feedback.php')); ?>">
                    <i class="bi bi-megaphone"></i>
                    <span><strong><?= e(t('Feedback')) ?></strong><small><?= e(t('Tell us what you think.')) ?></small></span>
                </a>
            </div>
        </div>
    </div>
</section>
