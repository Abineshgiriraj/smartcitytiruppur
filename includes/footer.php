</main>

<?php if (($showQuickServices ?? true) === true): ?>
    <?php include __DIR__ . '/quick-services.php'; ?>
<?php endif; ?>

<footer class="site-footer">
    <div class="container-xxl">
        <nav class="footer-links" aria-label="Footer links">
            <a href="<?php echo e(url('contact.php')); ?>"><span>›</span><?= e(t('Contact Us')) ?></a>
            <a href="<?php echo e(url('department-contacts.php')); ?>"><span>›</span><?= e(t('Complaint Officers')) ?></a>
            <a href="<?php echo e(url('faq.php')); ?>"><span>›</span><?= e(t('FAQ')) ?></a>
            <a href="<?php echo e(url('sitemap.php')); ?>"><span>›</span><?= e(t('Site Map')) ?></a>
            <a href="<?php echo e(url('help.php')); ?>"><span>›</span><?= e(t('Help')) ?></a>
            <a href="<?php echo e(url('privacy-policy.php')); ?>"><span>›</span><?= e(t('Privacy Policy')) ?></a>
        </nav>

        <div class="footer-bottom">
            <p><?= e(t('Copyrights ©')) ?> <?php echo date('Y'); ?> <?= e(t('| All Rights Reserved by')) ?> <a href="<?php echo e(url('index.php')); ?>"><?= e(t('Tiruppur City Municipal Corporation')) ?></a></p>
            <p><?= e(t('No of Visitors:')) ?> <strong><?php echo number_format((int)($visitorCount ?? 0)); ?></strong></p>
            <div class="social-icons">
                <a href="https://www.facebook.com/tiruppurcmc" target="_blank" rel="noopener" aria-label="Facebook"><i class="bi bi-facebook"></i></a>
                <button type="button" data-bs-toggle="modal" data-bs-target="#whatsappModal" aria-label="WhatsApp"><i class="bi bi-whatsapp"></i></button>
                <button type="button" data-bs-toggle="modal" data-bs-target="#phoneModal" aria-label="Telephone"><i class="bi bi-telephone"></i></button>
                <button type="button" data-bs-toggle="modal" data-bs-target="#emailModal" aria-label="Email"><i class="bi bi-envelope"></i></button>
            </div>
        </div>
    </div>
</footer>

<?php if (($activePage ?? '') === 'home'): ?>
<style>
    /* Enlarge the contact popups, not the floating contact icons. */
    #whatsappModal .modal-dialog, #phoneModal .modal-dialog, #emailModal .modal-dialog {
        --bs-modal-width: 760px;
    }
    :is(#whatsappModal, #phoneModal, #emailModal) .modal-header {
        padding: 22px 28px;
    }
    :is(#whatsappModal, #phoneModal, #emailModal) .modal-title,
    :is(#whatsappModal, #phoneModal, #emailModal) .modal-title a {
        font-size: 1.75rem !important;
        line-height: 1.35;
    }
    :is(#whatsappModal, #phoneModal, #emailModal) .modal-body {
        padding: 28px 32px;
        font-size: 1.25rem;
        line-height: 1.75;
    }
    :is(#whatsappModal, #phoneModal, #emailModal) .modal-body a {
        font-size: 1.5rem !important;
        overflow-wrap: anywhere;
        text-decoration: underline;
    }
    :is(#whatsappModal, #phoneModal, #emailModal) .modal-body ol {
        margin-bottom: 0;
    }
    @media (max-width: 575.98px) {
        :is(#whatsappModal, #phoneModal, #emailModal) .modal-header {padding: 18px;}
        :is(#whatsappModal, #phoneModal, #emailModal) .modal-title,
        :is(#whatsappModal, #phoneModal, #emailModal) .modal-title a {font-size: 1.4rem !important;}
        :is(#whatsappModal, #phoneModal, #emailModal) .modal-body {padding: 22px 18px; font-size: 1.1rem;}
        :is(#whatsappModal, #phoneModal, #emailModal) .modal-body a {font-size: 1.25rem !important;}
    }
</style>
<?php endif; ?>
<div class="floating-contact-tools" aria-label="Complaint contact methods">
    <button class="float-contact whatsapp" type="button" data-bs-toggle="modal" data-bs-target="#whatsappModal" title="WhatsApp complaint" aria-label="WhatsApp complaint"><i class="bi bi-whatsapp"></i></button>
    <button class="float-contact phone" type="button" data-bs-toggle="modal" data-bs-target="#phoneModal" title="Call helpline" aria-label="Call helpline"><i class="bi bi-telephone"></i></button>
    <button class="float-contact email" type="button" data-bs-toggle="modal" data-bs-target="#emailModal" title="Email complaint" aria-label="Email complaint"><i class="bi bi-envelope"></i></button>
</div>

<div class="modal fade public-modal" id="whatsappModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h5"><i class="bi bi-whatsapp me-2"></i><a class="text-white text-decoration-underline fw-bold fs-4" href="https://wa.me/917305712225" target="_blank" rel="noopener noreferrer">7305712225</a></h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body"><ol><li><?= e(t('Write your grievance with grievance, area and contact details.')) ?></li><li><?= e(t('Attach a photograph when required.')) ?></li><li><?= e(t('Send the message to')) ?> <a class="link-primary fw-bold fs-5" href="https://wa.me/917305712225" target="_blank" rel="noopener noreferrer">7305712225</a>.</li></ol></div>
    </div></div>
</div>
<div class="modal fade public-modal" id="phoneModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h5"><i class="bi bi-telephone me-2"></i><a class="text-white text-decoration-underline fw-bold fs-4" href="tel:155304">155304</a></h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body"><p class="mb-0"> <?= e(t('Call')) ?> <a class="link-primary fw-bold fs-5" href="tel:155304">155304</a> <?= e(t('for suggestions and complaints.')) ?></p></div>
    </div></div>
</div>
<div class="modal fade public-modal" id="emailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h5 fs-4"><i class="bi bi-envelope me-2"></i><?= e(t('Email Complaint')) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <?php
        $contactModalEmail = (string) setting('support_email', 'commr.tiruppur@tn.gov.in');
        $contactModalGmailUrl = 'https://mail.google.com/mail/?view=cm&fs=1&to=' . rawurlencode($contactModalEmail) . '&su=' . rawurlencode('Municipal Complaint');
        ?>
        <div class="modal-body">
            <ol><li><?= e(t('Write the grievance and area details.')) ?></li><li><?= e(t('Attach a photograph when required.')) ?></li><li><?= e(t('Email')) ?> <a class="link-primary fw-bold fs-5 text-break" href="<?php echo e($contactModalGmailUrl); ?>" target="_blank" rel="noopener noreferrer"><?php echo e($contactModalEmail); ?></a>.</li></ol>
        </div>
    </div></div>
</div>

<script>
window.APP_BASE_URL = <?php echo json_encode(rtrim(BASE_URL, '/')); ?>;
window.APP_ENV = <?php echo json_encode(APP_ENV); ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?php echo e(url('assets/js/app.js?v=20261121-server-categories')); ?>"></script>
<script src="<?php echo e(url('assets/js/civic-effects.js?v=20261124')); ?>" defer></script>
<script src="<?php echo e(url('assets/js/neo-experience.js?v=20261124')); ?>" defer></script>

</body>
</html>
