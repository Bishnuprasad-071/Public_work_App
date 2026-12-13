<?php
require_once __DIR__ . '/includes/auth.php';

$pdo = getDB();

// Public dataset: strictly NO personal information (no citizen or officer names/emails/phones)
$rows = $pdo->query(
    'SELECT p.project_code, p.title, p.category, w.ward_number, w.ward_name, p.location,
            p.sanctioned_budget, p.allocated_budget, p.released_budget, p.amount_spent,
            p.start_date, p.expected_completion_date, p.actual_completion_date,
            p.status, p.progress_percentage
     FROM projects p
     JOIN wards w ON p.ward_id = w.id
     ORDER BY w.ward_number ASC, p.project_code ASC'
)->fetchAll();

$pageTitle = 'Open Data Portal';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-header">
        <div>
            <h2 class="card-title">Public Works &amp; Budget Open Dataset</h2>
            <div class="small-muted">Strictly anonymized — contains zero personal information (no citizen or officer details).</div>
        </div>
        <a href="<?= e(url('reports/open_data_csv.php')) ?>" class="btn btn-primary btn-sm">⬇ Download CSV</a>
    </div>

    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Title</th>
                    <th>Category</th>
                    <th>Ward</th>
                    <th>Sanctioned (₹)</th>
                    <th>Spent (₹)</th>
                    <th>Progress %</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="8" class="small-muted">No project records available.</td></tr>
                <?php else: ?>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><code><?= e($r['project_code']) ?></code></td>
                            <td><?= e($r['title']) ?></td>
                            <td><?= e($r['category']) ?></td>
                            <td><?= e($r['ward_number']) ?></td>
                            <td><?= e(number_format((float) $r['sanctioned_budget'], 2)) ?></td>
                            <td><?= e(number_format((float) $r['amount_spent'], 2)) ?></td>
                            <td><?= (int) $r['progress_percentage'] ?>%</td>
                            <td><span class="badge <?= e(statusBadgeClass($r['status'])) ?>"><?= e($r['status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
