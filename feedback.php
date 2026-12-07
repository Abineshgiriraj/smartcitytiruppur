<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/feedback-validation.php';

$pageTitle = 'Feedback';
$activePage = 'feedback';
$errors = [];

$nameVal = '';
$mobileVal = '';
$emailVal = '';
$ratingVal = '';
$messageVal = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $nameVal = trim((string)($_POST['name'] ?? ''));
    $mobileVal = trim((string)($_POST['mobile_no'] ?? ''));
    $emailVal = trim((string)($_POST['email'] ?? ''));
    $ratingVal = trim((string)($_POST['rating'] ?? ''));
    $messageVal = trim((string)($_POST['feedback'] ?? ''));

    $validation = feedback_validate_public_submission(db(), $_POST);
    $errors = $validation['errors'];

    if (!$errors) {
        $data = $validation['data'];
        $stmt = db()->prepare(
            'INSERT INTO feedback (name, mobile_no, email, rating, feedback_text, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([
            $data['name'],
            $data['mobile_no'],
            $data['email'],
            $data['rating'],
            $data['feedback_text'],
        ]);
        feedback_record_submission_rate('public_feedback', $data['mobile_no']);
        flash('success', 'Thank you. Your feedback has been submitted.');
        redirect('feedback.php');
    }
}

include __DIR__ . '/includes/header.php';
?>
<style>
    .feedback-stars {display:flex; flex-wrap:wrap; align-items:center; gap:2px;}
    .feedback-star {display:inline-flex; align-items:center; justify-content:center; width:40px; height:44px; font-size:1.75rem; color:#8090a0; cursor:pointer; border-radius:6px;}
    .feedback-star input:checked + i,
    .feedback-star:has(~ .feedback-star input:checked) i {color:#c58412;}
    .feedback-stars:has(.feedback-star:hover) .feedback-star i {color:#8090a0;}
    .feedback-stars .feedback-star:hover i,
    .feedback-stars .feedback-star:has(~ .feedback-star:hover) i {color:#c58412;}
    .feedback-star:focus-within {outline:2px solid #176da4; outline-offset:2px;}
    .feedback-clear:focus-within {outline:2px solid #176da4; outline-offset:2px;}
    @media (max-width: 360px) {.feedback-star {width:34px;}}
</style>
<section class="page-banner"><div class="container-xxl"><h1 class="fw-bold"><?= e(t('Feedback')) ?></h1><p class="mb-0"><?= e(t('Tell us about your experience with municipal grievance services.')) ?></p></div></section>

<div class="container-xxl py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e(t($error)); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
            <form method="post" class="card content-card p-4 p-lg-5" style="position:relative;">
                <?php echo csrf_field(); ?>
                <?php echo feedback_form_guard_fields('public_feedback'); ?>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required"><?= e(t('Name')) ?></label>
                        <input class="form-control" name="name" maxlength="120" value="<?php echo e($nameVal); ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label required"><?= e(t('Mobile Number')) ?></label>
                        <input class="form-control" name="mobile_no" maxlength="10" pattern="[6-9][0-9]{9}" title="Enter a valid 10-digit Indian mobile number" value="<?php echo e($mobileVal); ?>" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label"><?= e(t('Email')) ?></label>
                        <input class="form-control" type="email" name="email" maxlength="150" value="<?php echo e($emailVal); ?>">
                    </div>
                    <div class="col-md-4">
                        <fieldset>
                            <legend class="form-label float-none w-auto mb-1" style="font-size:inherit;"><?= e(t('Rating (Optional)')) ?></legend>
                            <div class="feedback-stars" id="feedback-stars">
                                <?php for ($r = 1; $r <= 5; $r++): ?>
                                    <label class="feedback-star" title="<?= $r ?> star<?= $r === 1 ? '' : 's' ?>">
                                        <input class="visually-hidden" type="radio" name="rating" value="<?= $r ?>" <?= $ratingVal === (string)$r ? 'checked' : '' ?>>
                                        <i class="bi bi-star-fill" aria-hidden="true"></i>
                                        <span class="visually-hidden"><?= $r ?> star<?= $r === 1 ? '' : 's' ?></span>
                                    </label>
                                <?php endfor; ?>
                                <label class="feedback-clear small text-muted text-decoration-underline ms-1" style="cursor:pointer;">
                                    <input class="visually-hidden" type="radio" name="rating" value="" <?= !in_array($ratingVal, ['1','2','3','4','5'], true) ? 'checked' : '' ?>>
                                    <?= e(t('Clear')) ?>
                                </label>
                            </div>
                        </fieldset>
                    </div>
                    <div class="col-12">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                            <label class="form-label required mb-0" for="feedback-message"><?= e(t('Feedback')) ?></label>
                            <button type="button" class="btn btn-outline-primary btn-sm fw-semibold shadow-sm" data-bs-toggle="modal" data-bs-target="#feedbackVoiceModal">
                                <i class="bi bi-mic-fill me-1 text-danger" aria-hidden="true"></i> <?= e(t('Voice Input')) ?>
                            </button>
                        </div>
                        <textarea class="form-control" id="feedback-message" name="feedback" rows="6" maxlength="2000" required><?php echo e($messageVal); ?></textarea>
                        <div class="form-text"><?= e(t('Type your feedback or use Voice Input in English or Tamil (up to 2,000 characters).')) ?></div>
                    </div>
                    <div class="col-12"><button class="btn btn-primary btn-lg" type="submit"><?= e(t('Submit Feedback')) ?></button></div>
                </div>
            </form>
        </div>
    </div>
</div>
<!-- Feedback-only dictation: no GPS, attachments or audio upload. -->
<div class="modal fade" id="feedbackVoiceModal" tabindex="-1" aria-labelledby="feedbackVoiceTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-bottom py-3">
                <h5 class="modal-title fw-bold" id="feedbackVoiceTitle"><i class="bi bi-mic-fill me-2" aria-hidden="true"></i><?= e(t('Voice Input')) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('Close')) ?>"></button>
            </div>
            <div class="modal-body p-4">
                <label class="form-label fw-semibold" for="feedbackVoiceLang"><?= e(t('Select Language:')) ?></label>
                <select class="form-select form-select-lg mb-3" id="feedbackVoiceLang">
                    <option value="en-IN">English (India)</option>
                    <option value="ta-IN">Tamil (தமிழ்)</option>
                </select>
                <div id="feedbackVoiceStatus" class="small text-muted mb-3" role="status" aria-live="polite"><?= e(t('Click Start speaking and allow microphone access.')) ?></div>
                <label class="form-label fw-semibold" for="feedbackVoiceText"><?= e(t('Transcribed Text:')) ?></label>
                <textarea class="form-control" id="feedbackVoiceText" rows="6" maxlength="2000" placeholder="Your speech will appear here..."></textarea>
                <div class="form-text"><?= e(t('Review and edit the text before adding it to your feedback. Speech recognition may use your browser provider\'s online service.')) ?></div>
            </div>
            <div class="modal-footer d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-outline-primary" id="feedbackVoiceStart"><i class="bi bi-mic me-1" aria-hidden="true"></i> <?= e(t('Start speaking')) ?></button>
                <button type="button" class="btn btn-outline-secondary" id="feedbackVoiceStop" disabled><?= e(t('Stop')) ?></button>
                <button type="button" class="btn btn-primary fw-semibold" id="feedbackVoiceUse"><i class="bi bi-check-lg me-1" aria-hidden="true"></i> <?= e(t('Use Text')) ?></button>
            </div>
        </div>
    </div>
</div>
<script>
(() => {
    'use strict';
    const modal = document.getElementById('feedbackVoiceModal');
    const language = document.getElementById('feedbackVoiceLang');
    const status = document.getElementById('feedbackVoiceStatus');
    const transcript = document.getElementById('feedbackVoiceText');
    const feedback = document.getElementById('feedback-message');
    const start = document.getElementById('feedbackVoiceStart');
    const stop = document.getElementById('feedbackVoiceStop');
    const use = document.getElementById('feedbackVoiceUse');
    const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    let active = null;
    let supported = Boolean(Recognition && window.isSecureContext);
    function controls(busy) {
        start.disabled = busy || !supported;
        stop.disabled = !busy;
        use.disabled = busy;
        language.disabled = busy;
        transcript.readOnly = busy;
    }
    function cancel() {
        const previous = active;
        active = null;
        if (previous) { try { previous.abort(); } catch (_) {} }
        controls(false);
    }
    modal.addEventListener('show.bs.modal', () => {
        cancel();
        transcript.value = '';
        status.textContent = supported ? 'Select a language and click Start speaking.' :
            'Voice input is unavailable in this browser or connection. You can type your feedback manually.';
    });
    modal.addEventListener('hide.bs.modal', cancel);
    start.addEventListener('click', () => {
        if (!supported || active) return;
        let recognizer;
        try { recognizer = new Recognition(); } catch (_) {
            status.textContent = 'Unable to start voice input. Please type your feedback.';
            return;
        }
        active = recognizer;
        const prefix = transcript.value.trim();
        let failed = false;
        recognizer.lang = language.value;
        recognizer.continuous = true;
        recognizer.interimResults = true;
        recognizer.maxAlternatives = 1;
        controls(true);
        status.textContent = 'Waiting for microphone access...';
        recognizer.onstart = () => {
            if (active === recognizer) status.textContent = 'Listening... Speak in the selected language.';
        };
        recognizer.onresult = event => {
            if (active !== recognizer) return;
            const words = [];
            for (let i = 0; i < event.results.length; i++) {
                if (event.results[i][0]) words.push(event.results[i][0].transcript);
            }
            const combined = [prefix, words.join(' ').trim()].filter(Boolean).join(' ');
            transcript.value = combined.slice(0, 2000);
            if (combined.length > 2000) {
                failed = true;
                status.textContent = 'The 2,000-character limit has been reached. Review the text.';
                try { recognizer.stop(); } catch (_) { cancel(); }
            }
        };
        recognizer.onerror = event => {
            if (active !== recognizer) return;
            failed = true;
            status.textContent = event.error === 'not-allowed' || event.error === 'service-not-allowed'
                ? 'Microphone or speech service permission denied. Allow access or type manually.'
                : event.error === 'no-speech' ? 'No speech detected. Try again.'
                : 'Voice input stopped or is unavailable. Try again or type manually.';
            cancel();
        };
        recognizer.onend = () => {
            if (active !== recognizer) return;
            active = null;
            controls(false);
            if (!failed) status.textContent = 'Review your text, then click Use Text. You can also speak again.';
        };
        try { recognizer.start(); } catch (_) {
            cancel();
            status.textContent = 'Unable to start voice input. Try again or type manually.';
        }
    });
    stop.addEventListener('click', () => {
        if (!active) return;
        status.textContent = 'Finishing transcription...';
        stop.disabled = true;
        try { active.stop(); } catch (_) { cancel(); }
    });
    use.addEventListener('click', () => {
        if (active) return;
        const text = transcript.value.trim();
        if (!text) { status.textContent = 'Speak or enter some text first.'; return; }
        const combined = [feedback.value.trim(), text].filter(Boolean).join('\n');
        if (combined.length > 2000) {
            status.textContent = 'Combined feedback exceeds 2,000 characters. Shorten the text before adding it.';
            return;
        }
        feedback.value = combined;
        feedback.dispatchEvent(new Event('input', {bubbles:true}));
        if (window.bootstrap) bootstrap.Modal.getInstance(modal)?.hide();
    });
    window.addEventListener('pagehide', cancel);
    controls(false);
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
