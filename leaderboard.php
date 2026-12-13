<?php
require_once __DIR__ . '/includes/auth.php';

$pdo = getDB();

/**
 * Calculates Transparency Score (0-100):
 * - On-time completion rate: 50% weight
 * - Low complaint ratio (1 - min(1, complaints/projects)): 25% weight
 * - Citizen verification ratio (verified / total votes): 25% weight
 */
function computeTransparencyScore(int $totalProjects, int $onTimeCompleted, int $completedCount, int $complaintCount, int $verifiedVotes, int $totalVotes): array
{
    $onTimePct = $completedCount > 0 ? ($onTimeCompleted / $completedCount) * 100 : ($totalProjects > 0 ? 70 : 0);
    $complaintPenalty = $totalProjects > 0 ? min(1.0, $complaintCount / max(1, $totalProjects)) : 0;
    $complaintScore = (1 - $complaintPenalty) * 100;
    $verificationPct = $totalVotes > 0 ? ($verifiedVotes / $totalVotes) * 100 : 75;

    $score = round(($onTimePct * 0.50) + ($complaintScore * 0.25) + ($verificationPct * 0.25), 1);

    return [
        'score'            => $score,
        'on_time_pct'      => round($onTimePct, 1),
        'complaint_score'  => round($complaintScore, 1),
        'verification_pct' => round($verificationPct, 1),
    ];
}

// Ward scores
$wardRows = $pdo->query(
    'SELECT w.id, w.ward_number, w.ward_name,
            (SELECT COUNT(*) FROM projects p WHERE p.ward_id = w.id) AS total_projects,
            (SELECT COUNT(*) FROM projects p WHERE p.ward_id = w.id AND p.status = "Completed") AS completed_cnt,
            (SELECT COUNT(*) FROM projects p WHERE p.ward_id = w.id AND p.status = "Completed"
                AND (p.expected_completion_date IS NULL OR p.actual_completion_date IS NULL OR p.actual_completion_date <= p.expected_completion_date)) AS ontime_cnt,
            (SELECT COUNT(*) FROM complaints cm WHERE cm.ward_id = w.id) AS complaint_cnt,
            (SELECT COUNT(*) FROM project_verifications pv JOIN projects p2 ON pv.project_id = p2.id WHERE p2.ward_id = w.id AND pv.verdict = "Verified") AS verified_votes,
            (SELECT COUNT(*) FROM project_verifications pv JOIN projects p2 ON pv.project_id = p2.id WHERE p2.ward_id = w.id) AS total_votes
     FROM wards w'
)->fetchAll();

foreach ($wardRows as &$wr) {
    $wr['metrics'] = computeTransparencyScore(
        (int) $wr['total_projects'],
        (int) $wr['ontime_cnt'],
        (int) $wr['completed_cnt'],
        (int) $wr['complaint_cnt'],
        (int) $wr['verified_votes'],
        (int) $wr['total_votes']
    );
}
unset($wr);
usort($wardRows, fn ($a, $b) => $b['metrics']['score'] <=> $a['metrics']['score']);

// Contractor scores
$contractorRows = $pdo->query(
    'SELECT c.id, c.company_name, c.specialization,
            (SELECT COUNT(*) FROM projects p WHERE p.contractor_id = c.id) AS total_projects,
            (SELECT COUNT(*) FROM projects p WHERE p.contractor_id = c.id AND p.status = "Completed") AS completed_cnt,
            (SELECT COUNT(*) FROM projects p WHERE p.contractor_id = c.id AND p.status = "Completed"
                AND (p.expected_completion_date IS NULL OR p.actual_completion_date IS NULL OR p.actual_completion_date <= p.expected_completion_date)) AS ontime_cnt,
            (SELECT COUNT(*) FROM complaints cm JOIN projects p2 ON cm.project_id = p2.id WHERE p2.contractor_id = c.id) AS complaint_cnt,
            (SELECT COUNT(*) FROM project_verifications pv JOIN projects p3 ON pv.project_id = p3.id WHERE p3.contractor_id = c.id AND pv.verdict = "Verified") AS verified_votes,
            (SELECT COUNT(*) FROM project_verifications pv JOIN projects p3 ON pv.project_id = p3.id WHERE p3.contractor_id = c.id) AS total_votes
     FROM contractors c
     WHERE c.status = "active"'
)->fetchAll();

foreach ($contractorRows as &$cr) {
    $cr['metrics'] = computeTransparencyScore(
        (int) $cr['total_projects'],
        (int) $cr['ontime_cnt'],
        (int) $cr['completed_cnt'],
        (int) $cr['complaint_cnt'],
        (int) $cr['verified_votes'],
        (int) $cr['total_votes']
    );
}
unset($cr);
usort($contractorRows, fn ($a, $b) => $b['metrics']['score'] <=> $a['metrics']['score']);

$pageTitle = 'Transparency Leaderboard';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">How the Transparency Score is Calculated</h2>
    </div>
    <p class="small-muted" style="margin: 0;">
        <strong>Score (0–100)</strong> = <code>(On-time Completion % × 0.50)</code> + <code>(Low Complaint Score × 0.25)</code> + <code>(Citizen Verification % × 0.25)</code>.
        Neutral baselines are applied when a ward or contractor has no completed projects (70%) or no citizen verification votes yet (75%).
    </p>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Ward Transparency Leaderboard</h2>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Rank</th>
                    <th>Ward</th>
                    <th>Projects</th>
                    <th>On-Time %</th>
                    <th>Complaints</th>
                    <th>Verified Votes</th>
                    <th>Score</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($wardRows as $i => $w): ?>
                    <?php $s = $w['metrics']['score']; $cls = $s >= 80 ? 'badge-success' : ($s >= 60 ? 'badge-warning' : 'badge-danger'); ?>
                    <tr>
                        <td><strong>#<?= $i + 1 ?></strong></td>
                        <td><strong><?= e($w['ward_number'] . ' — ' . $w['ward_name']) ?></strong></td>
                        <td><?= (int) $w['total_projects'] ?> (<?= (int) $w['completed_cnt'] ?> done)</td>
                        <td><?= $w['metrics']['on_time_pct'] ?>%</td>
                        <td><?= (int) $w['complaint_cnt'] ?></td>
                        <td><?= (int) $w['verified_votes'] ?> / <?= (int) $w['total_votes'] ?></td>
                        <td><span class="badge <?= $cls ?>" style="font-size: 13px;"><?= $s ?> / 100</span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Contractor Transparency Leaderboard</h2>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Rank</th>
                    <th>Contractor</th>
                    <th>Projects</th>
                    <th>On-Time %</th>
                    <th>Complaints</th>
                    <th>Verified Votes</th>
                    <th>Score</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($contractorRows as $i => $c): ?>
                    <?php $s = $c['metrics']['score']; $cls = $s >= 80 ? 'badge-success' : ($s >= 60 ? 'badge-warning' : 'badge-danger'); ?>
                    <tr>
                        <td><strong>#<?= $i + 1 ?></strong></td>
                        <td>
                            <strong><?= e($c['company_name']) ?></strong>
                            <div class="small-muted"><?= e($c['specialization'] ?? 'General') ?></div>
                        </td>
                        <td><?= (int) $c['total_projects'] ?> (<?= (int) $c['completed_cnt'] ?> done)</td>
                        <td><?= $c['metrics']['on_time_pct'] ?>%</td>
                        <td><?= (int) $c['complaint_cnt'] ?></td>
                        <td><?= (int) $c['verified_votes'] ?> / <?= (int) $c['total_votes'] ?></td>
                        <td><span class="badge <?= $cls ?>" style="font-size: 13px;"><?= $s ?> / 100</span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
