<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/feedback-analysis.php';

$user = require_permission('feedback.view');
$pageTitle = 'Citizen Feedback';

$allowedPerPage = [10, 25, 50, 100];
$perPage = (int)($_GET['per_page'] ?? $_POST['per_page'] ?? 25);
if (!in_array($perPage, $allowedPerPage, true)) {
    $perPage = 25;
}
$page = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));

$filters = [
    'type' => in_array($_GET['type'] ?? $_POST['type'] ?? 'all', ['all', 'complaint', 'website'], true)
        ? (string)($_GET['type'] ?? $_POST['type'] ?? 'all') : 'all',
    'portal' => in_array($_GET['portal'] ?? $_POST['portal'] ?? 'all', ['all', 'old', 'new'], true)
        ? (string)($_GET['portal'] ?? $_POST['portal'] ?? 'all') : 'all',
    'status' => in_array($_GET['status'] ?? $_POST['status'] ?? 'all', ['all', 'read', 'unread'], true)
        ? (string)($_GET['status'] ?? $_POST['status'] ?? 'all') : 'all',
    'rating' => in_array($_GET['rating'] ?? $_POST['rating'] ?? 'all', ['all', '5', '4', '3', '2', '1', 'none'], true)
        ? (string)($_GET['rating'] ?? $_POST['rating'] ?? 'all') : 'all',
    'classification' => in_array($_GET['classification'] ?? $_POST['classification'] ?? 'all', ['all', 'clean', 'genuine', 'review', 'flagged'], true)
        ? (string)($_GET['classification'] ?? $_POST['classification'] ?? 'all') : 'all',
    'q' => trim((string)($_GET['q'] ?? $_POST['q'] ?? '')),
];

$buildUrl = static function (array $overrides = []) use ($filters, $page, $perPage): string {
    $params = array_merge($filters, ['page' => $page, 'per_page' => $perPage], $overrides);
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v === '' || $v === 'all' && $k !== 'classification') {
            continue;
        }
        if ($k === 'classification' && $v === 'all') {
            continue;
        }
        if ($k === 'page' && (int)$v <= 1) {
            continue;
        }
        if ($k === 'per_page' && (int)$v === 25) {
            continue;
        }
        $clean[$k] = $v;
    }
    $qs = http_build_query($clean);
    return 'employee/feedback.php' . ($qs !== '' ? '?' . $qs : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('feedback.manage');
    verify_csrf();
    $feedbackId = (int)($_POST['feedback_id'] ?? 0);

    if ($feedbackId > 0) {
        db()->prepare('UPDATE feedback SET is_read = 1 WHERE id = ?')->execute([$feedbackId]);
        flash('success', 'Feedback marked as read.');
    }

    redirect($buildUrl());
}

$pdo = db();
$result = feedback_query_unified($pdo, $filters, $page, $perPage);
$rows = $result['items'];
$totalMatching = $result['total_matching'];
$totalPages = $result['total_pages'];
$page = $result['page'];
$offset = $result['offset'];
$summary = $result['summary'];

$modalPayloads = [];
foreach ($rows as $idx => $row) {
    $modalPayloads[$row['uid']] = [
        'uid' => $row['uid'],
        'id' => $row['id'],
        'source_label' => ($row['portal_key'] === 'old' ? 'Old Portal' : 'New Portal') . ' · ' . ($row['type_key'] === 'complaint' ? 'Complaint Feedback' : 'Website Feedback'),
        'date' => $row['created_at'] !== '' ? date('d M Y, h:i A', strtotime($row['created_at'])) : 'Not available',
        'name' => $row['name'] !== '' ? $row['name'] : '—',
        'mobile' => $row['mobile_no'] !== '' ? $row['mobile_no'] : '—',
        'email' => $row['email'] !== '' ? $row['email'] : '—',
        'reference_no' => $row['reference_no'] !== '' ? $row['reference_no'] : '',
        'complaint_url' => $row['complaint_id'] ? url('employee/complaint-view.php?id=' . (int)$row['complaint_id']) : '',
        'rating' => $row['rating'] !== null ? ($row['rating'] . ' / 5') : 'No rating',
        'status' => $row['is_read'] ? 'Read' : 'Unread',
        'category_label' => $row['category_label'],
        'reason' => $row['classification_reason'],
        'feedback_text' => $row['feedback_text'] !== '' ? $row['feedback_text'] : '(No remarks provided)',
    ];
}

$startRecord = $totalMatching > 0 ? $offset + 1 : 0;
$endRecord = min($offset + count($rows), $totalMatching);

include __DIR__ . '/../includes/employee-header.php';
?>
<style>
.sct-fb-summary-card {
    border: 1px solid #e2ebf2;
    border-radius: 12px;
    background: #fff;
    padding: 0.9rem 1rem;
    height: 100%;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.sct-fb-summary-card:hover {
    border-color: #93c5fd;
    box-shadow: 0 4px 12px rgba(14, 42, 71, 0.06);
}
.sct-fb-summary-label {
    font-size: 0.75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    color: #5c7084;
    margin-bottom: 0.25rem;
}
.sct-fb-summary-val {
    font-size: 1.55rem;
    font-weight: 700;
    line-height: 1.15;
    color: #0e2a47;
}
.sct-fb-filter-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
}
.sct-fb-pill {
    font-size: 0.8125rem;
    padding: 0.3rem 0.72rem;
    border-radius: 999px;
    border: 1px solid #cbd5e1;
    background: #fff;
    color: #334155;
    text-decoration: none;
    transition: all 0.15s ease;
}
.sct-fb-pill:hover {
    background: #f1f5f9;
    color: #0e2a47;
}
.sct-fb-pill.active {
    background: #0e2a47;
    border-color: #0e2a47;
    color: #fff;
}
.sct-feedback-table-wrap {
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}
.sct-feedback-table {
    table-layout: fixed;
    width: 100%;
    min-width: 1330px;
    margin-bottom: 0;
}
.sct-feedback-table th,
.sct-feedback-table td {
    vertical-align: middle;
    overflow-wrap: anywhere;
    word-break: break-word;
    white-space: normal;
    padding: 0.65rem 0.6rem;
    font-size: 0.875rem;
}
.sct-feedback-table thead th {
    font-size: 0.8rem;
    font-weight: 600;
    white-space: nowrap;
    letter-spacing: 0.02em;
}
.sct-fb-cell-clamp-2 {
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    line-height: 1.35;
}
.sct-fb-date-line {
    display: block;
    line-height: 1.3;
    white-space: nowrap;
}
.sct-fb-preview {
    display: -webkit-box;
    -webkit-line-clamp: 3;
    -webkit-box-orient: vertical;
    overflow: hidden;
    line-height: 1.4;
    color: #1e293b;
}
.sct-fb-modal-body-pre {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    word-break: break-word;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 0.85rem 1rem;
    font-size: 0.93rem;
    line-height: 1.5;
    max-height: 360px;
    overflow-y: auto;
}
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 fw-bold mb-1">Citizen Feedback</h1>
        <p class="text-muted mb-0">
            Showing <?php echo number_format($startRecord); ?>–<?php echo number_format($endRecord); ?>
            of <strong><?php echo number_format($totalMatching); ?></strong> matching record(s)
            <?php if ($summary['proposed_removal'] > 0): ?>
                <span class="ms-2 badge bg-warning-subtle text-dark border border-warning-subtle">
                    <?php echo number_format($summary['proposed_removal']); ?> flagged test/spam/scanner pending cleanup
                </span>
            <?php endif; ?>
        </p>
    </div>
</div>

<!-- Phase 6 Summary Cards -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4 col-xl">
        <a href="<?php echo e(url($buildUrl(['classification' => 'genuine', 'type' => 'all', 'portal' => 'all', 'status' => 'all', 'page' => 1]))); ?>" class="text-decoration-none d-block h-100">
            <div class="sct-fb-summary-card">
                <div class="sct-fb-summary-label">Total Genuine Feedback</div>
                <div class="sct-fb-summary-val text-success"><?php echo number_format($summary['total_genuine']); ?></div>
                <div class="small text-muted mt-1">Verified citizen records</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <a href="<?php echo e(url($buildUrl(['type' => 'complaint', 'classification' => 'clean', 'page' => 1]))); ?>" class="text-decoration-none d-block h-100">
            <div class="sct-fb-summary-card">
                <div class="sct-fb-summary-label">Complaint Feedback</div>
                <div class="sct-fb-summary-val text-primary"><?php echo number_format($summary['complaint_feedback']); ?></div>
                <div class="small text-muted mt-1">Linked to complaints</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-4 col-xl">
        <a href="<?php echo e(url($buildUrl(['type' => 'website', 'classification' => 'clean', 'page' => 1]))); ?>" class="text-decoration-none d-block h-100">
            <div class="sct-fb-summary-card">
                <div class="sct-fb-summary-label">Website Feedback</div>
                <div class="sct-fb-summary-val text-info"><?php echo number_format($summary['website_feedback']); ?></div>
                <div class="small text-muted mt-1">General portal feedback</div>
            </div>
        </a>
    </div>
    <div class="col-6 col-md-6 col-xl">
        <a href="<?php echo e(url($buildUrl(['status' => 'unread', 'classification' => 'all', 'page' => 1]))); ?>" class="text-decoration-none d-block h-100">
            <div class="sct-fb-summary-card">
                <div class="sct-fb-summary-label">Unread Feedback</div>
                <div class="sct-fb-summary-val text-warning"><?php echo number_format($summary['unread_feedback']); ?></div>
                <div class="small text-muted mt-1">Awaiting review/read</div>
            </div>
        </a>
    </div>
    <div class="col-12 col-md-6 col-xl">
        <a href="<?php echo e(url($buildUrl(['classification' => 'review', 'type' => 'all', 'portal' => 'all', 'status' => 'all', 'page' => 1]))); ?>" class="text-decoration-none d-block h-100">
            <div class="sct-fb-summary-card">
                <div class="sct-fb-summary-label">Records Requiring Review</div>
                <div class="sct-fb-summary-val text-danger"><?php echo number_format($summary['requires_review']); ?></div>
                <div class="small text-muted mt-1">Repeated / ambiguous items</div>
            </div>
        </a>
    </div>
</div>

<!-- Filters & Search -->
<div class="card content-card p-3 p-md-4 mb-4">
    <div class="sct-fb-filter-pills mb-3">
        <a class="sct-fb-pill <?php echo ($filters['type'] === 'all' && $filters['portal'] === 'all' && $filters['status'] === 'all' && $filters['classification'] === 'all') ? 'active' : ''; ?>"
           href="<?php echo e(url('employee/feedback.php' . ($perPage !== 25 ? '?per_page=' . $perPage : ''))); ?>">All Feedback</a>
        <a class="sct-fb-pill <?php echo $filters['type'] === 'complaint' ? 'active' : ''; ?>"
           href="<?php echo e(url($buildUrl(['type' => 'complaint', 'page' => 1]))); ?>">Complaint Feedback</a>
        <a class="sct-fb-pill <?php echo $filters['type'] === 'website' ? 'active' : ''; ?>"
           href="<?php echo e(url($buildUrl(['type' => 'website', 'page' => 1]))); ?>">Website Feedback</a>
        <a class="sct-fb-pill <?php echo $filters['portal'] === 'old' ? 'active' : ''; ?>"
           href="<?php echo e(url($buildUrl(['portal' => 'old', 'page' => 1]))); ?>">Old Portal</a>
        <a class="sct-fb-pill <?php echo $filters['portal'] === 'new' ? 'active' : ''; ?>"
           href="<?php echo e(url($buildUrl(['portal' => 'new', 'page' => 1]))); ?>">New Portal</a>
        <a class="sct-fb-pill <?php echo $filters['status'] === 'read' ? 'active' : ''; ?>"
           href="<?php echo e(url($buildUrl(['status' => 'read', 'page' => 1]))); ?>">Read</a>
        <a class="sct-fb-pill <?php echo $filters['status'] === 'unread' ? 'active' : ''; ?>"
           href="<?php echo e(url($buildUrl(['status' => 'unread', 'page' => 1]))); ?>">Unread</a>
    </div>

    <form method="get" action="<?php echo e(url('employee/feedback.php')); ?>" class="row g-2 align-items-end">
        <div class="col-12 col-md-4 col-lg-3">
            <label class="form-label small fw-semibold mb-1" for="fb-search">Search</label>
            <input type="text" class="form-control form-control-sm" id="fb-search" name="q"
                   value="<?php echo e($filters['q']); ?>"
                   placeholder="Ref no, name, mobile, or text...">
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <label class="form-label small fw-semibold mb-1" for="fb-type">Type</label>
            <select class="form-select form-select-sm" id="fb-type" name="type">
                <option value="all" <?php echo $filters['type'] === 'all' ? 'selected' : ''; ?>>All Types</option>
                <option value="complaint" <?php echo $filters['type'] === 'complaint' ? 'selected' : ''; ?>>Complaint</option>
                <option value="website" <?php echo $filters['type'] === 'website' ? 'selected' : ''; ?>>Website</option>
            </select>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <label class="form-label small fw-semibold mb-1" for="fb-portal">Portal</label>
            <select class="form-select form-select-sm" id="fb-portal" name="portal">
                <option value="all" <?php echo $filters['portal'] === 'all' ? 'selected' : ''; ?>>All Portals</option>
                <option value="old" <?php echo $filters['portal'] === 'old' ? 'selected' : ''; ?>>Old Portal</option>
                <option value="new" <?php echo $filters['portal'] === 'new' ? 'selected' : ''; ?>>New Portal</option>
            </select>
        </div>
        <div class="col-6 col-md-3 col-lg-1">
            <label class="form-label small fw-semibold mb-1" for="fb-rating">Rating</label>
            <select class="form-select form-select-sm" id="fb-rating" name="rating">
                <option value="all" <?php echo $filters['rating'] === 'all' ? 'selected' : ''; ?>>All</option>
                <option value="5" <?php echo $filters['rating'] === '5' ? 'selected' : ''; ?>>5 ★</option>
                <option value="4" <?php echo $filters['rating'] === '4' ? 'selected' : ''; ?>>4 ★</option>
                <option value="3" <?php echo $filters['rating'] === '3' ? 'selected' : ''; ?>>3 ★</option>
                <option value="2" <?php echo $filters['rating'] === '2' ? 'selected' : ''; ?>>2 ★</option>
                <option value="1" <?php echo $filters['rating'] === '1' ? 'selected' : ''; ?>>1 ★</option>
                <option value="none" <?php echo $filters['rating'] === 'none' ? 'selected' : ''; ?>>None</option>
            </select>
        </div>
        <div class="col-6 col-md-3 col-lg-2">
            <label class="form-label small fw-semibold mb-1" for="fb-class">Classification</label>
            <select class="form-select form-select-sm" id="fb-class" name="classification">
                <option value="all" <?php echo $filters['classification'] === 'all' ? 'selected' : ''; ?>>All Records</option>
                <option value="clean" <?php echo $filters['classification'] === 'clean' ? 'selected' : ''; ?>>Genuine &amp; Review</option>
                <option value="genuine" <?php echo $filters['classification'] === 'genuine' ? 'selected' : ''; ?>>Genuine Only</option>
                <option value="review" <?php echo $filters['classification'] === 'review' ? 'selected' : ''; ?>>Requires Review</option>
                <option value="flagged" <?php echo $filters['classification'] === 'flagged' ? 'selected' : ''; ?>>Flagged Test/Spam</option>
            </select>
        </div>
        <div class="col-6 col-md-3 col-lg-1">
            <label class="form-label small fw-semibold mb-1" for="fb-per-page">Rows</label>
            <select class="form-select form-select-sm" id="fb-per-page" name="per_page">
                <?php foreach ($allowedPerPage as $sz): ?>
                    <option value="<?php echo $sz; ?>" <?php echo $perPage === $sz ? 'selected' : ''; ?>><?php echo $sz; ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <input type="hidden" name="status" value="<?php echo e($filters['status']); ?>">
        <div class="col-6 col-md-3 col-lg-1 d-flex gap-1">
            <button type="submit" class="btn btn-primary btn-sm w-100">Apply</button>
        </div>
    </form>
</div>

<!-- Table Card -->
<div class="card content-card p-3 p-md-4">
    <div class="sct-feedback-table-wrap table-responsive">
        <table class="table table-bordered table-hover align-middle sct-feedback-table">
            <colgroup>
                <col style="width: 55px;">
                <col style="width: 130px;">
                <col style="width: 160px;">
                <col style="width: 130px;">
                <col style="width: 200px;">
                <col style="min-width: 260px;">
                <col style="width: 120px;">
                <col style="width: 85px;">
                <col style="width: 90px;">
                <col style="width: 100px;">
            </colgroup>
            <thead class="table-dark">
                <tr>
                    <th>S.No</th>
                    <th>Date</th>
                    <th>Name</th>
                    <th>Mobile</th>
                    <th>Email</th>
                    <th>Feedback</th>
                    <th>Type</th>
                    <th>Rating</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="10" class="text-center text-muted py-4">No feedback records match the selected filters.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $i => $row):
                    $sno = $offset + $i + 1;
                    $rawText = $row['feedback_text'];
                    $previewClean = preg_replace('/\s+/u', ' ', trim($rawText)) ?? trim($rawText);
                    $isLongText = mb_strlen($previewClean, 'UTF-8') > 110 || mb_strlen($row['name'], 'UTF-8') > 35 || mb_strlen($row['mobile_no'], 'UTF-8') > 15 || mb_strlen($row['email'], 'UTF-8') > 35;
                    $previewShort = $previewClean !== '' ? mb_strimwidth($previewClean, 0, 110, '…', 'UTF-8') : '—';
                    $ts = $row['created_at'] !== '' ? strtotime($row['created_at']) : false;
                ?>
                    <tr class="<?php echo $row['is_read'] ? '' : 'table-warning'; ?>">
                        <td class="text-center text-muted fw-semibold"><?php echo (int)$sno; ?></td>
                        <td>
                            <?php if ($ts !== false): ?>
                                <span class="sct-fb-date-line fw-medium"><?php echo e(date('d M Y', $ts)); ?></span>
                                <span class="sct-fb-date-line text-muted small"><?php echo e(date('h:i A', $ts)); ?></span>
                            <?php else: ?>
                                <span class="text-muted small">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="sct-fb-cell-clamp-2 fw-medium" title="<?php echo e($row['name']); ?>">
                                <?php echo e($row['name'] !== '' ? $row['name'] : '—'); ?>
                            </div>
                        </td>
                        <td>
                            <div class="sct-fb-cell-clamp-2 font-monospace small" title="<?php echo e($row['mobile_no']); ?>">
                                <?php echo e($row['mobile_no'] !== '' ? $row['mobile_no'] : '—'); ?>
                            </div>
                        </td>
                        <td>
                            <div class="sct-fb-cell-clamp-2 small text-muted" title="<?php echo e($row['email']); ?>">
                                <?php echo e($row['email'] !== '' ? $row['email'] : '—'); ?>
                            </div>
                        </td>
                        <td>
                            <div class="sct-fb-preview"><?php echo e($previewShort); ?></div>
                            <button type="button"
                                    class="btn btn-link btn-sm p-0 mt-1 text-decoration-none js-view-feedback"
                                    data-uid="<?php echo e($row['uid']); ?>">
                                <?php echo $isLongText ? 'View More' : 'Details'; ?>
                            </button>
                        </td>
                        <td>
                            <?php if ($row['type_key'] === 'complaint'): ?>
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle d-inline-block mb-1">Complaint</span>
                                <?php if ($row['reference_no'] !== '' && $row['complaint_id']): ?>
                                    <div class="small">
                                        <a href="<?php echo e(url('employee/complaint-view.php?id=' . (int)$row['complaint_id'])); ?>" class="text-decoration-none fw-semibold">
                                            #<?php echo e($row['reference_no']); ?>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="badge bg-info-subtle text-dark border border-info-subtle d-inline-block mb-1">Website</span>
                            <?php endif; ?>
                            <div class="small text-muted"><?php echo $row['portal_key'] === 'old' ? 'Old Portal' : 'New Portal'; ?></div>
                        </td>
                        <td class="text-center">
                            <?php if ($row['rating'] !== null): ?>
                                <span class="badge <?php echo $row['rating'] >= 4 ? 'bg-success-subtle text-success' : ($row['rating'] <= 2 ? 'bg-danger-subtle text-danger' : 'bg-warning-subtle text-dark'); ?> border">
                                    <?php echo (int)$row['rating']; ?> ★
                                </span>
                            <?php else: ?>
                                <span class="text-muted small">N/A</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <div>
                                <?php if ($row['is_read']): ?>
                                    <span class="badge bg-light text-secondary border">Read</span>
                                <?php else: ?>
                                    <span class="badge bg-warning text-dark">Unread</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($row['category'] === 'manual_review'): ?>
                                <span class="badge bg-info-subtle text-dark border mt-1" style="font-size:0.68rem;">Review</span>
                            <?php elseif ($row['category'] !== 'genuine'): ?>
                                <span class="badge bg-danger-subtle text-danger border mt-1" style="font-size:0.68rem;">Flagged</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="d-grid gap-1">
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary py-1 js-view-feedback"
                                        data-uid="<?php echo e($row['uid']); ?>">
                                    View
                                </button>
                                <?php if ($row['can_mark_read'] && can_access_permission($user, 'feedback.manage')): ?>
                                    <form method="post" action="<?php echo e(url($buildUrl())); ?>">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="feedback_id" value="<?php echo (int)$row['id']; ?>">
                                        <button class="btn btn-sm btn-outline-success w-100 py-1">Mark Read</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-2 border-top">
            <div class="small text-muted">
                Page <?php echo (int)$page; ?> of <?php echo (int)$totalPages; ?> (<?php echo number_format($totalMatching); ?> total)
            </div>
            <nav aria-label="Feedback pagination">
                <ul class="pagination pagination-sm mb-0">
                    <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                        <a class="page-link" href="<?php echo e(url($buildUrl(['page' => max(1, $page - 1)]))); ?>">Previous</a>
                    </li>
                    <?php
                    $winStart = max(1, $page - 2);
                    $winEnd = min($totalPages, $page + 2);
                    if ($winStart > 1): ?>
                        <li class="page-item"><a class="page-link" href="<?php echo e(url($buildUrl(['page' => 1]))); ?>">1</a></li>
                        <?php if ($winStart > 2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                    <?php endif;
                    for ($p = $winStart; $p <= $winEnd; $p++): ?>
                        <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                            <a class="page-link" href="<?php echo e(url($buildUrl(['page' => $p]))); ?>"><?php echo (int)$p; ?></a>
                        </li>
                    <?php endfor;
                    if ($winEnd < $totalPages): ?>
                        <?php if ($winEnd < $totalPages - 1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?>
                        <li class="page-item"><a class="page-link" href="<?php echo e(url($buildUrl(['page' => $totalPages]))); ?>"><?php echo (int)$totalPages; ?></a></li>
                    <?php endif; ?>
                    <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>">
                        <a class="page-link" href="<?php echo e(url($buildUrl(['page' => min($totalPages, $page + 1)]))); ?>">Next</a>
                    </li>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<!-- Full Feedback Detail Modal -->
<div class="modal fade" id="feedbackDetailModal" tabindex="-1" aria-labelledby="feedbackDetailModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="feedbackDetailModalLabel">Citizen Feedback Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 mb-3 small">
                    <div class="col-md-6">
                        <div class="text-muted">Citizen Name</div>
                        <div class="fw-semibold" id="fbModalName"></div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted">Submitted Date</div>
                        <div class="fw-semibold" id="fbModalDate"></div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted">Mobile Number</div>
                        <div class="fw-semibold font-monospace" id="fbModalMobile"></div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted">Email Address</div>
                        <div class="fw-semibold" id="fbModalEmail"></div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted">Source &amp; Type</div>
                        <div class="fw-semibold" id="fbModalSource"></div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted">Rating</div>
                        <div class="fw-semibold" id="fbModalRating"></div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted">Read Status</div>
                        <div class="fw-semibold" id="fbModalStatus"></div>
                    </div>
                    <div class="col-md-12" id="fbModalComplaintWrap" style="display:none;">
                        <div class="text-muted">Linked Complaint</div>
                        <a id="fbModalComplaintLink" href="#" class="fw-semibold text-decoration-none"></a>
                    </div>
                    <div class="col-md-12">
                        <div class="text-muted">Classification Assessment</div>
                        <div>
                            <span class="badge bg-secondary-subtle text-dark border me-1" id="fbModalCategory"></span>
                            <span class="text-muted" id="fbModalReason"></span>
                        </div>
                    </div>
                </div>
                <div class="text-muted small mb-1 fw-semibold">Full Feedback Message</div>
                <div class="sct-fb-modal-body-pre" id="fbModalText"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script id="feedback-modal-payloads" type="application/json"><?php echo json_encode($modalPayloads, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var payloadEl = document.getElementById('feedback-modal-payloads');
    var payloads = {};
    try {
        payloads = payloadEl ? JSON.parse(payloadEl.textContent || '{}') : {};
    } catch (e) {
        payloads = {};
    }

    var modalEl = document.getElementById('feedbackDetailModal');
    if (!modalEl || typeof bootstrap === 'undefined') {
        return;
    }
    var modalInstance = new bootstrap.Modal(modalEl);

    document.querySelectorAll('.js-view-feedback').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var uid = btn.getAttribute('data-uid') || '';
            var item = payloads[uid];
            if (!item) {
                return;
            }
            document.getElementById('fbModalName').textContent = item.name || '—';
            document.getElementById('fbModalDate').textContent = item.date || '—';
            document.getElementById('fbModalMobile').textContent = item.mobile || '—';
            document.getElementById('fbModalEmail').textContent = item.email || '—';
            document.getElementById('fbModalSource').textContent = item.source_label || '—';
            document.getElementById('fbModalRating').textContent = item.rating || 'No rating';
            document.getElementById('fbModalStatus').textContent = item.status || '—';
            document.getElementById('fbModalCategory').textContent = item.category_label || '';
            document.getElementById('fbModalReason').textContent = item.reason || '';
            document.getElementById('fbModalText').textContent = item.feedback_text || '';

            var compWrap = document.getElementById('fbModalComplaintWrap');
            var compLink = document.getElementById('fbModalComplaintLink');
            if (item.reference_no && item.complaint_url) {
                compLink.textContent = 'Complaint #' + item.reference_no;
                compLink.href = item.complaint_url;
                compWrap.style.display = 'block';
            } else {
                compWrap.style.display = 'none';
            }

            modalInstance.show();
        });
    });
});
</script>
<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
