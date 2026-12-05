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
<section class="page-banner"><div class="container-xxl"><h1 class="fw-bold">Feedback</h1><p class="mb-0">Tell us about your experience with municipal grievance services.</p></div></section>

<div class="container-xxl py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
            <form method="post" class="card content-card p-4 p-lg-5" style="position:relative;">
                <?php echo csrf_field(); ?>
                <?php echo feedback_form_guard_fields('public_feedback'); ?>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required">Name</label>
                        <input class="form-control" name="name" maxlength="120" value="<?php echo e($nameVal); ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label required">Mobile Number</label>
                        <input class="form-control" name="mobile_no" maxlength="10" pattern="[6-9][0-9]{9}" title="Enter a valid 10-digit Indian mobile number" value="<?php echo e($mobileVal); ?>" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label">Email</label>
                        <input class="form-control" type="email" name="email" maxlength="150" value="<?php echo e($emailVal); ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Rating (Optional)</label>
                        <select class="form-select" name="rating">
                            <option value="">-- Select --</option>
                            <?php for ($r = 5; $r >= 1; $r--): ?>
                                <option value="<?php echo $r; ?>" <?php echo $ratingVal === (string)$r ? 'selected' : ''; ?>>
                                    <?php echo $r; ?> Star<?php echo $r > 1 ? 's' : ''; ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label required">Feedback</label>
                        <textarea class="form-control" name="feedback" rows="6" maxlength="2000" required><?php echo e($messageVal); ?></textarea>
                        <div class="form-text">Supports English and Tamil (up to 2,000 characters).</div>
                    </div>
                    <div class="col-12"><button class="btn btn-primary btn-lg" type="submit">Submit Feedback</button></div>
                </div>
            </form>
        </div>
    </div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
