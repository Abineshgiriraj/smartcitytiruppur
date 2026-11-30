<?php
/**
 * Historical Attachment Import Report
 * Shows comprehensive audit of imported attachments, matches, skipped files, and errors.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/HistoricalAttachmentImporter.php';

$currentUser = require_roles(['Super Admin', 'Admin']);
require_permission('users.view');

$pageTitle = 'Historical Attachment Import Report';
$pdo = db();
$importer = new HistoricalAttachmentImporter($pdo);
$stats = $importer->getStats();

// Filter options
$filterStatus = trim((string)($_GET['status'] ?? ''));
$searchQ = trim((string)($_GET['q'] ?? ''));

$where = ['1=1'];
$params = [];

if ($filterStatus !== '') {
    $where[] = 'hai.status = ?';
    $params[] = $filterStatus;
}
if ($searchQ !== '') {
    $where[] = '(hai.filename LIKE ? OR hai.reference_no LIKE ? OR CAST(hai.complaint_id AS CHAR) = ?)';
    $params[] = "%{$searchQ}%";
    $params[] = "%{$searchQ}%";
    $params[] = $searchQ;
}

$whereClause = implode(' AND ', $where);

// Pagination
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM historical_attachment_imports hai WHERE {$whereClause}");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));

$listStmt = $pdo->prepare("SELECT hai.*, c.status as complaint_status, c.citizen_name, c.created_at as complaint_date 
    FROM historical_attachment_imports hai
    LEFT JOIN complaints c ON c.id = hai.complaint_id
    WHERE {$whereClause}
    ORDER BY hai.id DESC
    LIMIT {$perPage} OFFSET {$offset}");
$listStmt->execute($params);
$rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// Export CSV if requested
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="historical_attachment_import_report_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Filename', 'Size (Bytes)', 'Reference No', 'Complaint ID', 'Match Type', 'Status', 'Imported Path', 'Error Message', 'Created At', 'Updated At']);
    
    $exportStmt = $pdo->prepare("SELECT hai.* FROM historical_attachment_imports hai WHERE {$whereClause} ORDER BY hai.id DESC");
    $exportStmt->execute($params);
    while ($r = $exportStmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [
            $r['id'],
            $r['filename'],
            $r['file_size'],
            $r['reference_no'],
            $r['complaint_id'],
            $r['match_type'],
            $r['status'],
            $r['imported_path'],
            $r['error_message'],
            $r['created_at'],
            $r['updated_at']
        ]);
    }
    fclose($out);
    exit;
}

include __DIR__ . '/../includes/employee-header.php';
?>

<div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
    <div>
        <div class="d-flex align-items-center gap-2 mb-1">
            <a href="users.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back to Users &amp; Roles</a>
            <span class="badge bg-primary">Admin Only</span>
        </div>
        <h1 class="h3 fw-bold mb-1">Historical Attachment Import Report</h1>
        <p class="text-muted mb-0">Detailed audit log of municipal complaint proofs scanned and attached from <code>Downloads\proofs</code></p>
    </div>
    <div class="d-flex gap-2">
        <a href="?<?php echo http_build_query(array_merge($_GET, ['export' => 'csv'])); ?>" class="btn btn-outline-success">
            <i class="bi bi-file-earmark-spreadsheet me-1"></i> Export CSV
        </a>
    </div>
</div>

<!-- KPI Cards -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3">
            <span class="text-muted small fw-semibold">Total Detected</span>
            <div class="h3 fw-bold mb-0 text-dark"><?php echo number_format($stats['total_detected']); ?></div>
            <div class="text-muted small mt-1">Files found in proofs</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3 border-start border-4 border-success">
            <span class="text-muted small fw-semibold">Successfully Attached</span>
            <div class="h3 fw-bold mb-0 text-success"><?php echo number_format($stats['successfully_attached']); ?></div>
            <div class="text-muted small mt-1">Linked to complaints</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3 border-start border-4 border-warning">
            <span class="text-muted small fw-semibold">Duplicate Files</span>
            <div class="h3 fw-bold mb-0 text-warning"><?php echo number_format($stats['duplicate_files']); ?></div>
            <div class="text-muted small mt-1">Already attached / identical</div>
        </div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3 border-start border-4 border-secondary">
            <span class="text-muted small fw-semibold">Unmatched / Skipped</span>
            <div class="h3 fw-bold mb-0 text-secondary"><?php echo number_format($stats['unmatched_files']); ?></div>
            <div class="text-muted small mt-1">Corrupt or no matching complaint</div>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="card content-card border-0 shadow-sm mb-4 p-3">
    <form method="get" class="row g-2 align-items-center">
        <div class="col-md-4">
            <input type="text" name="q" class="form-control" placeholder="Search by filename, reference or ID..." value="<?php echo e($searchQ); ?>">
        </div>
        <div class="col-md-3">
            <select name="status" class="form-select">
                <option value="">-- All Statuses --</option>
                <option value="attached" <?php echo $filterStatus === 'attached' ? 'selected' : ''; ?>>Attached</option>
                <option value="pending" <?php echo $filterStatus === 'pending' ? 'selected' : ''; ?>>Pending</option>
                <option value="duplicate" <?php echo $filterStatus === 'duplicate' ? 'selected' : ''; ?>>Duplicate</option>
                <option value="unmatched" <?php echo $filterStatus === 'unmatched' ? 'selected' : ''; ?>>Unmatched</option>
                <option value="skipped" <?php echo $filterStatus === 'skipped' ? 'selected' : ''; ?>>Skipped / Corrupt</option>
            </select>
        </div>
        <div class="col-md-2">
            <button type="submit" class="btn btn-primary w-100"><i class="bi bi-filter me-1"></i> Filter</button>
        </div>
        <?php if ($searchQ !== '' || $filterStatus !== ''): ?>
            <div class="col-md-2">
                <a href="historical-attachment-report.php" class="btn btn-outline-secondary w-100">Reset</a>
            </div>
        <?php endif; ?>
    </form>
</div>

<!-- Table -->
<div class="card content-card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>File Name</th>
                        <th>Size</th>
                        <th>Reference / ID</th>
                        <th>Citizen / Complaint</th>
                        <th>Status</th>
                        <th>Match Type</th>
                        <th>Linked Attachment</th>
                        <th>Timestamp</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-4 text-muted">No attachment records found matching your filters.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <tr>
                                <td><?php echo $r['id']; ?></td>
                                <td>
                                    <span class="fw-semibold text-break"><?php echo e($r['filename']); ?></span>
                                    <?php if ($r['error_message']): ?>
                                        <div class="small text-danger"><?php echo e($r['error_message']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo round($r['file_size'] / 1024, 1); ?> KB</td>
                                <td>
                                    <?php if ($r['reference_no']): ?>
                                        <a href="complaint-view.php?id=<?php echo $r['complaint_id']; ?>" class="fw-bold text-decoration-none">
                                            #<?php echo e($r['reference_no']); ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($r['citizen_name']): ?>
                                        <div><?php echo e($r['citizen_name']); ?></div>
                                        <div class="small text-muted"><?php echo e($r['complaint_status']); ?> &bull; <?php echo substr($r['complaint_date'] ?? '', 0, 10); ?></div>
                                    <?php else: ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($r['status'] === 'attached'): ?>
                                        <span class="badge bg-success-subtle text-success">Attached</span>
                                    <?php elseif ($r['status'] === 'pending'): ?>
                                        <span class="badge bg-warning-subtle text-warning">Pending</span>
                                    <?php elseif ($r['status'] === 'duplicate'): ?>
                                        <span class="badge bg-info-subtle text-info">Duplicate</span>
                                    <?php elseif ($r['status'] === 'unmatched'): ?>
                                        <span class="badge bg-secondary-subtle text-secondary">Unmatched</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger-subtle text-danger"><?php echo e($r['status']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-light text-dark"><?php echo e($r['match_type']); ?></span></td>
                                <td>
                                    <?php if ($r['attachment_id']): ?>
                                        <a href="download-attachment.php?id=<?php echo $r['attachment_id']; ?>&view=inline" target="_blank" class="btn btn-sm btn-outline-primary py-0 px-2">
                                            <i class="bi bi-eye"></i> View
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-muted"><?php echo e($r['updated_at']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($totalPages > 1): ?>
        <div class="card-footer bg-white border-0 py-3">
            <nav>
                <ul class="pagination justify-content-center mb-0">
                    <?php for ($p = max(1, $page - 3); $p <= min($totalPages, $page + 3); $p++): ?>
                        <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                            <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $p])); ?>"><?php echo $p; ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
