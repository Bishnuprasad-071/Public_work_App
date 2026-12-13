<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/health_score.php';
require_once __DIR__ . '/includes/upload.php';

$pdo = getDB();
$projectId = (int) ($_GET['id'] ?? 0);
$viewer = currentUser();

// Handle Citizen Verification submission (1 vote per citizen per project)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'citizen_verify') {
    requireCsrf();
    if (!$viewer || $viewer['role'] !== 'citizen') {
        setFlash('warning', 'Please sign in as a citizen to verify project progress.');
        redirect('login.php');
    }

    $verdict = in_array($_POST['verdict'] ?? '', ['Verified', 'Disputed'], true) ? $_POST['verdict'] : '';
    $comment = trim($_POST['comment'] ?? '');

    if ($verdict === '' || $projectId <= 0) {
        setFlash('danger', 'Please select Verified or Disputed.');
        redirect('project.php?id=' . $projectId);
    }

    $photoPath = null;
    if (!empty($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $res = handleImageUpload($_FILES['photo'], 'verifications');
        if (!$res['ok']) {
            setFlash('danger', $res['error']);
            redirect('project.php?id=' . $projectId);
        }
        $photoPath = $res['path'];
    }

    $stmtVer = $pdo->prepare(
        'INSERT INTO project_verifications (project_id, citizen_id, verdict, comment, photo_path)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            verdict = VALUES(verdict),
            comment = VALUES(comment),
            photo_path = COALESCE(VALUES(photo_path), photo_path)'
    );
    $stmtVer->execute([$projectId, (int) $viewer['id'], $verdict, $comment !== '' ? $comment : null, $photoPath]);
    logActivity($pdo, (int) $viewer['id'], 'citizen', 'PROJECT_VERIFIED', 'project', $projectId, "Voted: {$verdict}");
    setFlash('success', "Your verification vote ({$verdict}) has been recorded.");
    redirect('project.php?id=' . $projectId);
}

$stmt = $pdo->prepare(
    'SELECT p.*, w.ward_number, w.ward_name, c.company_name, c.contact_person, c.phone AS contractor_phone,
            u.full_name AS officer_name
     FROM projects p
     JOIN wards w ON p.ward_id = w.id
     LEFT JOIN contractors c ON p.contractor_id = c.id
     LEFT JOIN users u ON p.officer_id = u.id
     WHERE p.id = ? LIMIT 1'
);
$stmt->execute([$projectId]);
$project = $stmt->fetch();

if (!$project) {
    http_response_code(404);
    $pageTitle = 'Project Not Found';
    include __DIR__ . '/includes/header.php';
    echo '<div class="card"><p>Project not found.</p><a href="' . e(url('index.php')) . '" class="btn btn-primary btn-sm">Back to Overview</a></div>';
    include __DIR__ . '/includes/footer.php';
    exit;
}

$stmtTx = $pdo->prepare('SELECT * FROM budget_transactions WHERE project_id = ? ORDER BY transaction_date DESC, id DESC');
$stmtTx->execute([$projectId]);
$transactions = $stmtTx->fetchAll();

$stmtProg = $pdo->prepare(
    'SELECT pp.*, u.full_name AS officer_name
     FROM project_progress pp
     LEFT JOIN users u ON pp.officer_id = u.id
     WHERE pp.project_id = ?
     ORDER BY pp.recorded_date DESC, pp.id DESC'
);
$stmtProg->execute([$projectId]);
$progressLogs = $stmtProg->fetchAll();

$stmtPhotos = $pdo->prepare('SELECT * FROM project_photos WHERE project_id = ? ORDER BY taken_at DESC, id DESC');
$stmtPhotos->execute([$projectId]);
$photos = $stmtPhotos->fetchAll();

// Citizen verification counts & current citizen vote
$stmtVerCounts = $pdo->prepare(
    'SELECT SUM(verdict = "Verified") AS verified_cnt, SUM(verdict = "Disputed") AS disputed_cnt
     FROM project_verifications WHERE project_id = ?'
);
$stmtVerCounts->execute([$projectId]);
$verCounts = $stmtVerCounts->fetch();
$verifiedCnt = (int) ($verCounts['verified_cnt'] ?? 0);
$disputedCnt = (int) ($verCounts['disputed_cnt'] ?? 0);

$myVote = null;
if ($viewer && $viewer['role'] === 'citizen') {
    $stmtMyVote = $pdo->prepare('SELECT * FROM project_verifications WHERE project_id = ? AND citizen_id = ? LIMIT 1');
    $stmtMyVote->execute([$projectId, (int) $viewer['id']]);
    $myVote = $stmtMyVote->fetch() ?: null;
}

$stmtRecentVer = $pdo->prepare(
    'SELECT pv.verdict, pv.comment, pv.photo_path, pv.updated_at, u.full_name
     FROM project_verifications pv
     JOIN users u ON pv.citizen_id = u.id
     WHERE pv.project_id = ?
     ORDER BY pv.updated_at DESC
     LIMIT 10'
);
$stmtRecentVer->execute([$projectId]);
$recentVerifications = $stmtRecentVer->fetchAll();

$remaining = (float) $project['sanctioned_budget'] - (float) $project['amount_spent'];
$utilPct = (float) $project['sanctioned_budget'] > 0 ? round(((float) $project['amount_spent'] / (float) $project['sanctioned_budget']) * 100, 1) : 0.0;
$health = calculateProjectHealth($project);
$viewer = currentUser();
$isStaff = $viewer && in_array($viewer['role'], ['admin', 'officer'], true);

$beforePhoto = null;
$afterPhoto = null;
foreach ($photos as $ph) {
    if ($ph['photo_type'] === 'Before' && !$beforePhoto) {
        $beforePhoto = $ph;
    } elseif ($ph['photo_type'] === 'After' && !$afterPhoto) {
        $afterPhoto = $ph;
    }
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$projectPublicUrl = $scheme . '://' . $host . url('project.php?id=' . (int) $project['id']);

$pageTitle = $project['project_code'] . ' — ' . $project['title'];
include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/css/slider.css')) ?>">

<div class="card">
    <div class="card-header">
        <div>
            <code style="font-size: 13px;"><?= e($project['project_code']) ?></code>
            <h2 class="card-title" style="margin-top: 4px;"><?= e($project['title']) ?></h2>
        </div>
        <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
            <span class="badge <?= e($health['badge_class']) ?>">Health: <?= e($health['label']) ?></span>
            <?php if ($health['red_flag']): ?>
                <span class="badge badge-danger">🚩 Red Flag</span>
            <?php endif; ?>
            <span class="badge <?= e(statusBadgeClass($project['status'])) ?>"><?= e($project['status']) ?></span>
            <a href="<?= e(url('project_board.php?id=' . (int) $project['id'])) ?>" class="btn btn-outline btn-sm" target="_blank">🖨 Printable Board &amp; QR</a>
        </div>
    </div>

    <?php if ($health['red_flag']): ?>
        <div class="alert alert-danger" style="margin-bottom: 14px;">
            <div>
                <strong>Transparency Red Flag:</strong>
                <?php if ($isStaff): ?>
                    <?= e(implode(' ', $health['reasons'])) ?>
                <?php else: ?>
                    This project's spending pace is currently flagged as ahead of reported physical progress. Under review by officials.
                <?php endif; ?>
            </div>
        </div>
    <?php elseif ($isStaff): ?>
        <div class="alert <?= $health['label'] === 'Green' ? 'alert-success' : ($health['label'] === 'Amber' ? 'alert-warning' : 'alert-danger') ?>" style="margin-bottom: 14px;">
            <div><strong>Health Check (<?= e($health['label']) ?>):</strong> <?= e(implode(' ', $health['reasons'])) ?></div>
        </div>
    <?php endif; ?>

    <p><?= e($project['description']) ?></p>
    <div class="form-grid" style="margin-top: 14px;">
        <div><strong>Ward:</strong> <?= e($project['ward_number'] . ' — ' . $project['ward_name']) ?></div>
        <div><strong>Category:</strong> <?= e($project['category']) ?></div>
        <div><strong>Location:</strong> <?= e($project['location']) ?></div>
        <div><strong>Contractor:</strong> <?= e($project['company_name'] ?? 'Unassigned') ?></div>
        <div><strong>Officer:</strong> <?= e($project['officer_name'] ?? 'Unassigned') ?></div>
        <div><strong>Timeline:</strong> <?= e($project['start_date'] ?? 'TBD') ?> → <?= e($project['expected_completion_date'] ?? 'TBD') ?></div>
    </div>
    <div style="margin-top: 16px;">
        <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px;">
            <div>
                <div style="display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 6px;">
                    <strong>Time Elapsed</strong>
                    <span><?= $health['time_elapsed_pct'] ?>%</span>
                </div>
                <div class="progress-bar" style="height: 10px;"><div class="progress-fill" style="width: <?= min(100, $health['time_elapsed_pct']) ?>%; background: #64748b;"></div></div>
            </div>
            <div>
                <div style="display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 6px;">
                    <strong>Physical Progress</strong>
                    <span><?= (int) $project['progress_percentage'] ?>%</span>
                </div>
                <div class="progress-bar" style="height: 10px;"><div class="progress-fill" style="width: <?= (int) $project['progress_percentage'] ?>%;"></div></div>
            </div>
            <div>
                <div style="display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 6px;">
                    <strong>Budget Spent</strong>
                    <span><?= $health['spent_pct'] ?>%</span>
                </div>
                <div class="progress-bar" style="height: 10px;"><div class="progress-fill" style="width: <?= min(100, $health['spent_pct']) ?>%; background: <?= $health['red_flag'] ? '#dc2626' : '#16a34a' ?>;"></div></div>
            </div>
        </div>
    </div>
</div>

<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-label">Sanctioned Budget</div>
        <div class="stat-value"><?= e(formatCurrency((float) $project['sanctioned_budget'])) ?></div>
        <div class="stat-sub">Allocated: <?= e(formatCurrency((float) $project['allocated_budget'])) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Released Funds</div>
        <div class="stat-value"><?= e(formatCurrency((float) $project['released_budget'])) ?></div>
        <div class="stat-sub">Public treasury release</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Amount Spent</div>
        <div class="stat-value"><?= e(formatCurrency((float) $project['amount_spent'])) ?></div>
        <div class="stat-sub">Utilization: <?= $utilPct ?>%</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Remaining Balance</div>
        <div class="stat-value"><?= e(formatCurrency($remaining)) ?></div>
        <div class="stat-sub">Read-only public view</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Project Photo Gallery (<?= count($photos) ?>)</h2>
    </div>

    <?php if ($beforePhoto && $afterPhoto): ?>
        <div style="margin-bottom: 20px;">
            <p class="small-muted" style="text-align: center; margin-bottom: 8px;">Drag the slider (mouse or touch) to compare <strong>Before</strong> vs <strong>After</strong></p>
            <div class="ba-slider">
                <img src="<?= e(url($beforePhoto['file_path'])) ?>" alt="Before">
                <div class="ba-after-wrap">
                    <img src="<?= e(url($afterPhoto['file_path'])) ?>" alt="After">
                </div>
                <span class="ba-label ba-label-after">After</span>
                <span class="ba-label ba-label-before">Before</span>
                <div class="ba-handle"><div class="ba-knob">↔</div></div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (empty($photos)): ?>
        <p class="small-muted">No photographs uploaded yet for this project.</p>
    <?php else: ?>
        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 16px;">
            <?php foreach ($photos as $ph): ?>
                <div style="border: 1px solid var(--border); border-radius: 8px; overflow: hidden; background: var(--surface-alt);">
                    <img src="<?= e(url($ph['file_path'])) ?>" alt="<?= e($ph['caption'] ?? $ph['photo_type']) ?>" style="width: 100%; height: 170px; object-fit: cover; display: block;">
                    <div style="padding: 10px;">
                        <span class="badge badge-info"><?= e($ph['photo_type']) ?></span>
                        <div class="small-muted" style="margin-top: 6px;"><?= e($ph['caption'] ?? '') ?></div>
                        <div class="small-muted"><?= e($ph['taken_at'] ?? '') ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Progress Update History</h2>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Progress</th>
                    <th>Status</th>
                    <th>Notes</th>
                    <th>Updated By</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($progressLogs)): ?>
                    <tr><td colspan="5" class="small-muted">No progress updates recorded yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($progressLogs as $pl): ?>
                        <tr>
                            <td><?= e($pl['recorded_date']) ?></td>
                            <td><?= (int) $pl['progress_percentage'] ?>%</td>
                            <td><span class="badge <?= e(statusBadgeClass($pl['status_at_update'])) ?>"><?= e($pl['status_at_update']) ?></span></td>
                            <td><?= e($pl['notes']) ?></td>
                            <td><?= e($pl['officer_name'] ?? 'System') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Financial History (Public Read-Only)</h2>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Amount</th>
                    <th>Reference</th>
                    <th>Description</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($transactions)): ?>
                    <tr><td colspan="5" class="small-muted">No financial transactions recorded yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($transactions as $t): ?>
                        <tr>
                            <td><?= e($t['transaction_date']) ?></td>
                            <td><span class="badge badge-info"><?= e($t['transaction_type']) ?></span></td>
                            <td><strong><?= e(formatCurrency((float) $t['amount'])) ?></strong></td>
                            <td><code><?= e($t['reference_no'] ?? '—') ?></code></td>
                            <td><?= e($t['description'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Citizen Verification</h2>
        <div style="display: flex; gap: 8px;">
            <span class="badge badge-success">✓ Verified: <?= $verifiedCnt ?></span>
            <span class="badge badge-danger">⚠ Disputed: <?= $disputedCnt ?></span>
        </div>
    </div>

    <?php if ($viewer && $viewer['role'] === 'citizen'): ?>
        <form method="post" action="" enctype="multipart/form-data" style="margin-bottom: 18px; padding-bottom: 16px; border-bottom: 1px solid var(--border);">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="citizen_verify">
            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label">Your Verdict <?= $myVote ? '(Current: ' . e($myVote['verdict']) . ')' : '' ?></label>
                    <select class="form-control" name="verdict" required>
                        <option value="Verified" <?= ($myVote['verdict'] ?? '') === 'Verified' ? 'selected' : '' ?>>✓ Verified — Matches reported progress</option>
                        <option value="Disputed" <?= ($myVote['verdict'] ?? '') === 'Disputed' ? 'selected' : '' ?>>⚠ Disputed — Work differs from report</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Optional Photo Evidence (JPEG/PNG/WebP)</label>
                    <input class="form-control" type="file" name="photo" accept="image/jpeg,image/png,image/webp">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label">Comment (Optional)</label>
                <input class="form-control" type="text" name="comment" value="<?= e($myVote['comment'] ?? '') ?>" placeholder="Share what you observed on site...">
            </div>
            <button type="submit" class="btn btn-primary btn-sm"><?= $myVote ? 'Update My Verification' : 'Submit Verification' ?></button>
        </form>
    <?php elseif (!$viewer): ?>
        <p class="small-muted" style="margin-bottom: 14px;"><a href="<?= e(url('login.php')) ?>">Sign in as a citizen</a> to verify or dispute this project's reported progress (one vote per citizen).</p>
    <?php endif; ?>

    <?php if (!empty($recentVerifications)): ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Citizen</th><th>Verdict</th><th>Comment</th><th>Date</th></tr></thead>
                <tbody>
                    <?php foreach ($recentVerifications as $rv): ?>
                        <tr>
                            <td><?= e($rv['full_name']) ?></td>
                            <td><span class="badge <?= $rv['verdict'] === 'Verified' ? 'badge-success' : 'badge-danger' ?>"><?= e($rv['verdict']) ?></span></td>
                            <td>
                                <?= e($rv['comment'] ?? '—') ?>
                                <?php if ($rv['photo_path']): ?>
                                    <a href="<?= e(url($rv['photo_path'])) ?>" target="_blank" class="small-muted">Photo ↗</a>
                                <?php endif; ?>
                            </td>
                            <td class="small-muted"><?= e(date('Y-m-d', strtotime($rv['updated_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="small-muted">No citizen verifications submitted yet.</p>
    <?php endif; ?>
</div>

<div class="card" style="display: flex; align-items: center; justify-content: space-between; gap: 20px; flex-wrap: wrap;">
    <div>
        <h2 class="card-title">Public QR Code</h2>
        <p class="small-muted" style="margin: 6px 0 10px;">Scan to open this project's public transparency page directly on mobile.</p>
        <a href="<?= e(url('project_board.php?id=' . (int) $project['id'])) ?>" class="btn btn-primary btn-sm" target="_blank">Open Printable Site Board (PDF)</a>
    </div>
    <div id="projectQr" style="padding: 8px; background: #fff; border: 1px solid var(--border); border-radius: 8px;"></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script src="<?= e(url('assets/js/slider.js')) ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const el = document.getElementById('projectQr');
    if (el && typeof QRCode !== 'undefined') {
        new QRCode(el, { text: <?= json_encode($projectPublicUrl) ?>, width: 110, height: 110 });
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
