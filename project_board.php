<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/health_score.php';

$pdo = getDB();
$projectId = (int) ($_GET['id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT p.*, w.ward_number, w.ward_name, c.company_name, c.phone AS contractor_phone
     FROM projects p
     JOIN wards w ON p.ward_id = w.id
     LEFT JOIN contractors c ON p.contractor_id = c.id
     WHERE p.id = ? LIMIT 1'
);
$stmt->execute([$projectId]);
$project = $stmt->fetch();

if (!$project) {
    http_response_code(404);
    exit('Project not found.');
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$publicUrl = $scheme . '://' . $host . url('project.php?id=' . (int) $project['id']);
$health = calculateProjectHealth($project);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project Board — <?= e($project['project_code']) ?></title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', system-ui, Arial, sans-serif;
            background: #e2e8f0;
            margin: 0;
            padding: 24px;
            color: #0f172a;
        }
        .toolbar {
            max-width: 820px;
            margin: 0 auto 14px;
            display: flex;
            justify-content: space-between;
            gap: 10px;
        }
        .btn {
            padding: 8px 16px;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            background: #fff;
            color: #0f172a;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
        }
        .btn-primary {
            background: #1d4ed8;
            border-color: #1d4ed8;
            color: #fff;
        }
        .board {
            max-width: 820px;
            margin: 0 auto;
            background: #ffffff;
            border: 6px solid #0f172a;
            padding: 28px;
        }
        .board-header {
            background: #0f172a;
            color: #fff;
            padding: 18px 22px;
            margin: -28px -28px 22px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 14px;
        }
        .board-header h1 { margin: 0; font-size: 22px; letter-spacing: 0.02em; }
        .board-header p { margin: 4px 0 0; font-size: 13px; color: #cbd5e1; }
        .project-title { font-size: 24px; margin: 4px 0 18px; }
        .grid {
            display: grid;
            grid-template-columns: 1fr 220px;
            gap: 24px;
            align-items: start;
        }
        table.info {
            width: 100%;
            border-collapse: collapse;
        }
        table.info td {
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            font-size: 15px;
        }
        table.info td.lbl {
            background: #f1f5f9;
            font-weight: 700;
            width: 42%;
        }
        .qr-panel {
            border: 2px solid #0f172a;
            padding: 14px;
            text-align: center;
            border-radius: 6px;
        }
        #qrcode { display: flex; justify-content: center; margin: 8px 0; }
        .qr-caption { font-size: 12px; color: #334155; font-weight: 600; }
        .board-footer {
            margin-top: 22px;
            padding-top: 12px;
            border-top: 2px dashed #94a3b8;
            font-size: 12px;
            color: #475569;
            display: flex;
            justify-content: space-between;
            gap: 12px;
        }
        @media (max-width: 700px) {
            .grid { grid-template-columns: 1fr; }
        }
        @media print {
            body { background: #fff; padding: 0; }
            .toolbar { display: none !important; }
            .board { border-width: 4px; max-width: 100%; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <a href="<?= e(url('project.php?id=' . (int) $project['id'])) ?>" class="btn">← Back to Project</a>
        <button type="button" onclick="window.print()" class="btn btn-primary">🖨 Print / Save PDF Board</button>
    </div>

    <div class="board">
        <div class="board-header">
            <div>
                <h1>PUBLIC WORKS INFORMATION BOARD</h1>
                <p><?= e(APP_NAME) ?> • Ward Budget Transparency Initiative</p>
            </div>
            <div style="text-align: right;">
                <div style="font-size: 12px; color: #94a3b8;">PROJECT CODE</div>
                <div style="font-size: 18px; font-weight: 700;"><?= e($project['project_code']) ?></div>
            </div>
        </div>

        <h2 class="project-title"><?= e($project['title']) ?></h2>

        <div class="grid">
            <table class="info">
                <tr><td class="lbl">Ward &amp; Location</td><td><?= e($project['ward_number'] . ' — ' . $project['ward_name']) ?><br><small><?= e($project['location']) ?></small></td></tr>
                <tr><td class="lbl">Category</td><td><?= e($project['category']) ?></td></tr>
                <tr><td class="lbl">Sanctioned Budget</td><td><strong><?= e(formatCurrency((float) $project['sanctioned_budget'])) ?></strong></td></tr>
                <tr><td class="lbl">Amount Spent</td><td><?= e(formatCurrency((float) $project['amount_spent'])) ?> (<?= $health['spent_pct'] ?>%)</td></tr>
                <tr><td class="lbl">Contractor</td><td><?= e($project['company_name'] ?? 'Departmental / TBD') ?><?= $project['contractor_phone'] ? '<br><small>Tel: ' . e($project['contractor_phone']) . '</small>' : '' ?></td></tr>
                <tr><td class="lbl">Start Date</td><td><?= e($project['start_date'] ?? 'TBD') ?></td></tr>
                <tr><td class="lbl">Expected Completion</td><td><?= e($project['expected_completion_date'] ?? 'TBD') ?></td></tr>
                <tr><td class="lbl">Current Status</td><td><strong><?= e($project['status']) ?></strong> (<?= (int) $project['progress_percentage'] ?>% complete)</td></tr>
            </table>

            <div class="qr-panel">
                <div class="qr-caption">SCAN TO VIEW LIVE PROGRESS &amp; BUDGET</div>
                <div id="qrcode"></div>
                <div class="qr-caption" style="word-break: break-all; font-size: 10px; font-weight: 400;"><?= e($publicUrl) ?></div>
            </div>
        </div>

        <div class="board-footer">
            <span>Notice: Citizens may scan the QR code to inspect budgets, photos, and submit feedback.</span>
            <span>Generated: <?= date('Y-m-d') ?></span>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <script>
        if (typeof QRCode !== 'undefined') {
            new QRCode(document.getElementById('qrcode'), {
                text: <?= json_encode($publicUrl) ?>,
                width: 170,
                height: 170,
                colorDark: '#0f172a',
                colorLight: '#ffffff'
            });
        }
    </script>
</body>
</html>
