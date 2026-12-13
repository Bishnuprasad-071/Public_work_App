<?php
/**
 * Public Front Page — CivicWorks Transparency Website
 * Connects to ward_transparency_db via PDO and links across all public & role portals.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/health_score.php';
require_once __DIR__ . '/includes/lang.php';

$user = currentUser();
$flashes = getFlashes();
$dbError = null;

// Filter parameters (GET)
$searchQuery    = trim($_GET['q'] ?? '');
$wardFilter     = (int) ($_GET['ward_id'] ?? 0);
$categoryFilter = $_GET['category'] ?? '';
$statusFilter   = $_GET['status'] ?? '';

$allowedCategories = ['Road', 'Drainage', 'Other'];
$allowedStatuses   = ['Pending', 'Approved', 'Ongoing', 'Completed', 'Delayed', 'Cancelled'];

if (!in_array($categoryFilter, $allowedCategories, true)) {
    $categoryFilter = '';
}
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$summary = [
    'total_projects'     => 0,
    'ongoing_projects'   => 0,
    'completed_projects' => 0,
    'delayed_projects'   => 0,
    'total_sanctioned'   => 0.0,
    'total_allocated'    => 0.0,
    'total_released'     => 0.0,
    'total_spent'        => 0.0,
];
$openComplaintsCount = 0;
$totalWardsCount = 0;
$redFlagCount = 0;
$wards = [];
$wardSummaries = [];
$projects = [];
$recentComplaints = [];

try {
    $pdo = getDB();

    $summaryRow = $pdo->query(
        'SELECT
            COUNT(*) AS total_projects,
            SUM(status = "Ongoing") AS ongoing_projects,
            SUM(status = "Completed") AS completed_projects,
            SUM(status = "Delayed") AS delayed_projects,
            COALESCE(SUM(sanctioned_budget), 0) AS total_sanctioned,
            COALESCE(SUM(allocated_budget), 0) AS total_allocated,
            COALESCE(SUM(released_budget), 0) AS total_released,
            COALESCE(SUM(amount_spent), 0) AS total_spent
         FROM projects'
    )->fetch();

    if ($summaryRow) {
        $summary = [
            'total_projects'     => (int) $summaryRow['total_projects'],
            'ongoing_projects'   => (int) ($summaryRow['ongoing_projects'] ?? 0),
            'completed_projects' => (int) ($summaryRow['completed_projects'] ?? 0),
            'delayed_projects'   => (int) ($summaryRow['delayed_projects'] ?? 0),
            'total_sanctioned'   => (float) $summaryRow['total_sanctioned'],
            'total_allocated'    => (float) $summaryRow['total_allocated'],
            'total_released'     => (float) $summaryRow['total_released'],
            'total_spent'        => (float) $summaryRow['total_spent'],
        ];
    }

    $openComplaintsCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM complaints WHERE status IN ("Submitted", "Under Review", "In Progress")'
    )->fetchColumn();

    $wards = $pdo->query(
        'SELECT id, ward_number, ward_name, zone FROM wards ORDER BY ward_number ASC'
    )->fetchAll();
    $totalWardsCount = count($wards);

    $allProjectsForFlags = $pdo->query(
        'SELECT sanctioned_budget, amount_spent, progress_percentage, start_date, expected_completion_date, actual_completion_date, status
         FROM projects'
    )->fetchAll();
    foreach ($allProjectsForFlags as $pf) {
        $h = calculateProjectHealth($pf);
        if ($h['red_flag']) {
            $redFlagCount++;
        }
    }

    $wardSummaries = $pdo->query(
        'SELECT w.id, w.ward_number, w.ward_name, w.zone,
                COUNT(p.id) AS project_count,
                SUM(p.status = "Completed") AS completed_count,
                COALESCE(SUM(p.sanctioned_budget), 0) AS sanctioned_sum,
                COALESCE(SUM(p.amount_spent), 0) AS spent_sum
         FROM wards w
         LEFT JOIN projects p ON p.ward_id = w.id
         GROUP BY w.id, w.ward_number, w.ward_name, w.zone
         ORDER BY w.ward_number ASC'
    )->fetchAll();

    $where = [];
    $params = [];

    if ($searchQuery !== '') {
        $where[] = '(p.title LIKE ? OR p.project_code LIKE ? OR p.location LIKE ?)';
        $like = '%' . $searchQuery . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    if ($wardFilter > 0) {
        $where[] = 'p.ward_id = ?';
        $params[] = $wardFilter;
    }
    if ($categoryFilter !== '') {
        $where[] = 'p.category = ?';
        $params[] = $categoryFilter;
    }
    if ($statusFilter !== '') {
        $where[] = 'p.status = ?';
        $params[] = $statusFilter;
    }

    $sql = 'SELECT p.*, w.ward_number, w.ward_name, c.company_name, u.full_name AS officer_name
            FROM projects p
            JOIN wards w ON p.ward_id = w.id
            LEFT JOIN contractors c ON p.contractor_id = c.id
            LEFT JOIN users u ON p.officer_id = u.id';

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY FIELD(p.status, "Delayed", "Ongoing", "Approved", "Pending", "Completed", "Cancelled"), p.updated_at DESC';

    $stmtProjects = $pdo->prepare($sql);
    $stmtProjects->execute($params);
    $projects = $stmtProjects->fetchAll();

    $recentComplaints = $pdo->query(
        'SELECT cm.complaint_code, cm.category, cm.subject, cm.status, cm.created_at,
                w.ward_number, w.ward_name, p.id AS project_id, p.project_code
         FROM complaints cm
         JOIN wards w ON cm.ward_id = w.id
         LEFT JOIN projects p ON cm.project_id = p.id
         ORDER BY cm.created_at DESC
         LIMIT 4'
    )->fetchAll();
} catch (Throwable $e) {
    $dbError = 'Unable to connect to the database or load portal data. Please verify MySQL is running and the schema is imported.';
}

$spentPctTotal = $summary['total_sanctioned'] > 0
    ? min(100, round(($summary['total_spent'] / $summary['total_sanctioned']) * 100, 1))
    : 0.0;
$hasActiveFilter = ($searchQuery !== '' || $wardFilter > 0 || $categoryFilter !== '' || $statusFilter !== '');
?>
<!DOCTYPE html>
<html lang="<?= e(currentLang()) ?>" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(APP_NAME) ?> — <?= e(__('app_subtitle')) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/frontpage.css')) ?>">
    <script>
        (function () {
            const saved = localStorage.getItem('civicworks_theme');
            if (saved === 'dark' || saved === 'light') {
                document.documentElement.setAttribute('data-theme', saved);
            }
        })();
    </script>
</head>
<body class="front-body">

<!-- Website Top Navigation -->
<header class="site-header">
    <div class="front-container site-header-inner">
        <a href="<?= e(url('index.php')) ?>" class="site-brand">
            <div class="site-brand-mark">🏛️</div>
            <div>
                <div class="site-brand-title">CivicWorks</div>
                <div class="site-brand-sub">Ward Transparency</div>
            </div>
        </a>

        <nav class="site-nav" id="frontNav">
            <a href="#projects">Projects</a>
            <a href="#wards">Wards &amp; Budgets</a>
            <a href="<?= e(url('complaints_map.php')) ?>"><?= e(__('complaints_map')) ?></a>
            <a href="<?= e(url('leaderboard.php')) ?>"><?= e(__('leaderboard')) ?></a>
            <a href="<?= e(url('open_data.php')) ?>"><?= e(__('open_data')) ?></a>
        </nav>

        <div class="site-actions">
            <a href="<?= e(langSwitchUrl(currentLang() === 'en' ? 'hi' : 'en')) ?>" class="btn btn-outline btn-sm" title="Switch language">
                <?= currentLang() === 'en' ? 'हिंदी' : 'EN' ?>
            </a>
            <button type="button" class="btn btn-outline btn-sm" id="themeToggle" title="Toggle theme">
                <span id="themeIcon">🌙</span>
            </button>

            <?php if ($user): ?>
                <a href="<?= e(url(dashboardPathForRole($user['role']))) ?>" class="btn btn-primary btn-sm">
                    Dashboard
                </a>
                <form method="post" action="<?= e(url('logout.php')) ?>" class="inline-form hide-sm">
                    <?= csrfField() ?>
                    <button type="submit" class="btn btn-outline btn-sm">Logout</button>
                </form>
            <?php else: ?>
                <a href="<?= e(url('login.php')) ?>" class="btn btn-outline btn-sm hide-sm"><?= e(__('sign_in')) ?></a>
                <a href="<?= e(url('register.php')) ?>" class="btn btn-primary btn-sm"><?= e(__('register')) ?></a>
            <?php endif; ?>

            <button type="button" class="btn-icon mobile-menu-btn" id="frontMenuBtn" aria-label="Toggle menu">☰</button>
        </div>
    </div>
</header>

<?php if (!empty($flashes) || $dbError !== null): ?>
    <div class="front-container" style="padding-top: 16px;">
        <?php if ($dbError !== null): ?>
            <div class="alert alert-danger" role="alert">
                <span><?= e($dbError) ?></span>
            </div>
        <?php endif; ?>
        <?php foreach ($flashes as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?>" role="alert">
                <span><?= e($f['message']) ?></span>
                <button type="button" class="alert-close" onclick="this.parentElement.remove()">×</button>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- Hero Banner -->
<section class="hero-band">
    <div class="hero-grid-bg"></div>
    <div class="front-container hero-layout">
        <div>
            <div class="hero-pill">
                <span class="pulse-dot"></span>
                Live Civic Ledger • <?= $totalWardsCount ?> Active Wards
            </div>
            <h1 class="hero-title">
                Public Money.<br>
                <span>Visible Progress.</span><br>
                Zero Guesswork.
            </h1>
            <p class="hero-desc">
                Follow every rupee from ward budget sanction to on-site completion. Inspect road and drainage works, check automated spending-vs-progress health flags, and verify projects in your neighborhood.
            </p>
            <div class="hero-cta">
                <a href="#projects" class="btn btn-primary btn-lg">Explore Live Projects ↓</a>
                <?php if ($user): ?>
                    <a href="<?= e(url(dashboardPathForRole($user['role']))) ?>" class="btn btn-outline btn-lg">
                        Open <?= e(ucfirst($user['role'])) ?> Portal
                    </a>
                <?php else: ?>
                    <a href="<?= e(url('register.php')) ?>" class="btn btn-outline btn-lg">Join as Citizen</a>
                <?php endif; ?>
                <a href="<?= e(url('complaints_map.php')) ?>" class="btn btn-outline btn-lg">📍 Complaints Map</a>
            </div>
        </div>

        <!-- Live Civic Pulse Visual Card -->
        <div class="pulse-card">
            <div class="pulse-card-top">
                <span class="pulse-card-label">Live Budget Pulse</span>
                <span class="badge <?= $redFlagCount > 0 ? 'badge-danger' : 'badge-success' ?>">
                    <?= $redFlagCount > 0 ? '🚩 ' . $redFlagCount . ' Red Flag' . ($redFlagCount > 1 ? 's' : '') : '✓ All Healthy' ?>
                </span>
            </div>

            <div class="pulse-big-num"><?= e(formatCurrency($summary['total_sanctioned'])) ?></div>
            <div style="font-size: 13px; color: #94a3b8;">
                Total Sanctioned across <?= $summary['total_projects'] ?> public works
            </div>

            <div class="pulse-bar">
                <div class="pulse-bar-fill" style="width: <?= $spentPctTotal ?>%;"></div>
            </div>

            <div style="display: flex; justify-content: space-between; font-size: 12px; color: #cbd5e1; margin-bottom: 18px;">
                <span>Spent: <strong><?= e(formatCurrency($summary['total_spent'])) ?></strong></span>
                <span><strong><?= $spentPctTotal ?>%</strong> Utilized</span>
            </div>

            <div class="pulse-mini-grid">
                <div class="pulse-mini">
                    <div class="pulse-mini-k">Completed Works</div>
                    <div class="pulse-mini-v" style="color: #4ade80;"><?= $summary['completed_projects'] ?></div>
                </div>
                <div class="pulse-mini">
                    <div class="pulse-mini-k">Ongoing Works</div>
                    <div class="pulse-mini-v" style="color: #38bdf8;"><?= $summary['ongoing_projects'] ?></div>
                </div>
                <div class="pulse-mini">
                    <div class="pulse-mini-k">Delayed Works</div>
                    <div class="pulse-mini-v" style="color: #fbbf24;"><?= $summary['delayed_projects'] ?></div>
                </div>
                <div class="pulse-mini">
                    <div class="pulse-mini-k">Open Complaints</div>
                    <div class="pulse-mini-v" style="color: #f87171;"><?= $openComplaintsCount ?></div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Floating 4-Card Impact Strip -->
<div class="front-container impact-strip-wrap">
    <div class="impact-strip">
        <div class="impact-card">
            <div class="stat-label">Total Projects</div>
            <div class="stat-value"><?= $summary['total_projects'] ?></div>
            <div class="stat-sub">Across <?= $totalWardsCount ?> municipal wards</div>
        </div>
        <div class="impact-card">
            <div class="stat-label">Released Funds</div>
            <div class="stat-value"><?= e(formatCurrency($summary['total_released'])) ?></div>
            <div class="stat-sub">Allocated: <?= e(formatCurrency($summary['total_allocated'])) ?></div>
        </div>
        <div class="impact-card">
            <div class="stat-label">Citizen Watch</div>
            <div class="stat-value"><?= $openComplaintsCount ?></div>
            <div class="stat-sub">Active feedback &amp; SLA tickets</div>
        </div>
        <div class="impact-card">
            <div class="stat-label">Transparency Audit</div>
            <div class="stat-value" style="color: <?= $redFlagCount > 0 ? 'var(--danger)' : 'var(--success)' ?>;">
                <?= $redFlagCount ?> Flags
            </div>
            <div class="stat-sub">Spending vs. progress checks</div>
        </div>
    </div>
</div>

<!-- 3-Step Transparency Pillars -->
<section class="front-container section-block">
    <div class="section-head">
        <div>
            <div class="section-kicker">How It Works</div>
            <h2 class="section-title">Built for Radical Civic Accountability</h2>
        </div>
        <a href="<?= e(url('leaderboard.php')) ?>" class="btn btn-outline btn-sm">View Ward Leaderboard →</a>
    </div>

    <div class="pillars-grid">
        <div class="pillar-card">
            <div class="pillar-num">01</div>
            <h3>Follow Every Budget Rupee</h3>
            <p>Each project publishes sanctioned, allocated, released, and spent ledgers in real time so citizens see exactly where ward funds go.</p>
            <a href="#wards" style="font-weight: 600; font-size: 14px;">Explore Ward Budgets →</a>
        </div>
        <div class="pillar-card">
            <div class="pillar-num">02</div>
            <h3>Automated Health &amp; QR Site Boards</h3>
            <p>Projects are scored Green, Amber, or Red by comparing spending and elapsed time against physical progress, with printable QR boards on-site.</p>
            <a href="#projects" style="font-weight: 600; font-size: 14px;">Inspect Project Health →</a>
        </div>
        <div class="pillar-card">
            <div class="pillar-num">03</div>
            <h3>Citizen Verification &amp; Feedback</h3>
            <p>Residents can verify completed works with site photos, report delays or poor construction, and track SLA resolution on the complaints map.</p>
            <a href="<?= e(url('complaints_map.php')) ?>" style="font-weight: 600; font-size: 14px;">Open Complaints Map →</a>
        </div>
    </div>
</section>

<!-- Filterable Featured Projects Showcase -->
<section class="front-container section-block" id="projects">
    <div class="section-head">
        <div>
            <div class="section-kicker">Live Directory</div>
            <h2 class="section-title">Public Works Projects (<?= count($projects) ?>)</h2>
        </div>
        <a href="<?= e(url('open_data.php')) ?>" class="btn btn-outline btn-sm">⬇ Download Open Data CSV</a>
    </div>

    <!-- Filter Bar -->
    <div class="card">
        <form method="get" action="<?= e(url('index.php')) ?>#projects" class="form-grid" style="align-items: end;">
            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="filter-q">Keyword / Code / Location</label>
                <input type="text" id="filter-q" name="q" class="form-control"
                       value="<?= e($searchQuery) ?>" placeholder="e.g. PRJ-001, Main Road">
            </div>

            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="filter-ward">Ward</label>
                <select id="filter-ward" name="ward_id" class="form-control">
                    <option value="0">All Wards</option>
                    <?php foreach ($wards as $w): ?>
                        <option value="<?= (int) $w['id'] ?>" <?= $wardFilter === (int) $w['id'] ? 'selected' : '' ?>>
                            <?= e($w['ward_number'] . ' — ' . $w['ward_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="filter-category">Category</label>
                <select id="filter-category" name="category" class="form-control">
                    <option value="">All Categories</option>
                    <?php foreach ($allowedCategories as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>>
                            <?= e($cat) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="filter-status">Status</label>
                <select id="filter-status" name="status" class="form-control">
                    <option value="">All Statuses</option>
                    <?php foreach ($allowedStatuses as $st): ?>
                        <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>>
                            <?= e($st) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display: flex; gap: 8px;">
                <button type="submit" class="btn btn-primary">Filter</button>
                <?php if ($hasActiveFilter): ?>
                    <a href="<?= e(url('index.php')) ?>#projects" class="btn btn-outline">Reset</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Project Cards Grid -->
    <?php if (empty($projects)): ?>
        <div class="card">
            <p class="small-muted" style="margin: 0;">No public works projects match your current filters.</p>
        </div>
    <?php else: ?>
        <div class="projects-grid">
            <?php foreach ($projects as $p): ?>
                <?php $health = calculateProjectHealth($p); ?>
                <article class="project-card">
                    <div>
                        <div class="project-card-top">
                            <span class="badge badge-neutral"><?= e($p['category']) ?></span>
                            <div style="display: flex; gap: 6px; align-items: center;">
                                <span class="badge <?= e($health['badge_class']) ?>" title="<?= e(implode(' ', $health['reasons'])) ?>">
                                    <?= e($health['label']) ?>
                                </span>
                                <span class="badge <?= e(statusBadgeClass($p['status'])) ?>">
                                    <?= e($p['status']) ?>
                                </span>
                            </div>
                        </div>

                        <h3 class="project-card-title">
                            <a href="<?= e(url('project.php?id=' . (int) $p['id'])) ?>">
                                <?= e($p['title']) ?>
                            </a>
                        </h3>
                        <div class="small-muted">
                            <code><?= e($p['project_code']) ?></code> • <?= e($p['ward_number'] . ' (' . $p['ward_name'] . ')') ?>
                        </div>
                        <div class="small-muted" style="margin-top: 2px;">
                            📍 <?= e($p['location']) ?>
                        </div>
                    </div>

                    <div>
                        <div class="project-budget-row">
                            <div>
                                <div class="small-muted">Sanctioned</div>
                                <strong><?= e(formatCurrency((float) $p['sanctioned_budget'])) ?></strong>
                            </div>
                            <div style="text-align: right;">
                                <div class="small-muted">Spent (<?= $health['spent_pct'] ?>%)</div>
                                <strong><?= e(formatCurrency((float) $p['amount_spent'])) ?></strong>
                            </div>
                        </div>

                        <div style="margin-top: 12px;">
                            <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 5px;">
                                <span class="small-muted">Physical Progress</span>
                                <strong><?= (int) $p['progress_percentage'] ?>%</strong>
                            </div>
                            <div class="progress-bar">
                                <div class="progress-fill" style="width: <?= min(100, max(0, (int) $p['progress_percentage'])) ?>%;"></div>
                            </div>
                        </div>

                        <?php if ($health['red_flag']): ?>
                            <div style="font-size: 12px; color: var(--danger); font-weight: 600; margin-top: 8px;">
                                🚩 Transparency Alert: Spending ahead of progress
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="project-card-foot">
                        <a href="<?= e(url('project.php?id=' . (int) $p['id'])) ?>" class="btn btn-primary btn-sm">
                            Inspect Details →
                        </a>
                        <a href="<?= e(url('project_board.php?id=' . (int) $p['id'])) ?>" class="btn btn-outline btn-sm">
                            QR Board
                        </a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<!-- Ward Budgets & Recent Citizen Feedback Split -->
<section class="front-container section-block" id="wards">
    <div class="split-grid">
        <div class="card" style="margin-bottom: 0;">
            <div class="card-header">
                <div>
                    <div class="section-kicker">Ward Allocation</div>
                    <h2 class="card-title">Ward-Wise Budget Utilization</h2>
                </div>
                <a href="<?= e(url('leaderboard.php')) ?>" class="btn btn-outline btn-sm">Scorecard</a>
            </div>

            <?php if (empty($wardSummaries)): ?>
                <p class="small-muted" style="margin: 0;">No wards configured yet.</p>
            <?php else: ?>
                <?php foreach ($wardSummaries as $ws): ?>
                    <?php
                    $wSanctioned = (float) $ws['sanctioned_sum'];
                    $wSpent = (float) $ws['spent_sum'];
                    $wPct = $wSanctioned > 0 ? min(100, round(($wSpent / $wSanctioned) * 100, 1)) : 0;
                    ?>
                    <div class="ward-item">
                        <div style="display: flex; justify-content: space-between; align-items: baseline; gap: 12px; margin-bottom: 6px;">
                            <div>
                                <a href="<?= e(url('index.php?ward_id=' . (int) $ws['id'])) ?>#projects" style="font-weight: 700;">
                                    <?= e($ws['ward_number'] . ' — ' . $ws['ward_name']) ?>
                                </a>
                                <span class="small-muted"> • <?= (int) $ws['project_count'] ?> projects (<?= (int) ($ws['completed_count'] ?? 0) ?> done)</span>
                            </div>
                            <div style="font-size: 13px; white-space: nowrap;">
                                <strong><?= e(formatCurrency($wSpent)) ?></strong>
                                <span class="small-muted">/ <?= e(formatCurrency($wSanctioned)) ?></span>
                            </div>
                        </div>
                        <div class="progress-bar">
                            <div class="progress-fill" style="width: <?= $wPct ?>%;"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="card" style="margin-bottom: 0;">
            <div class="card-header">
                <div>
                    <div class="section-kicker">Citizen Voice</div>
                    <h2 class="card-title">Recent Feedback &amp; Complaints</h2>
                </div>
                <a href="<?= e(url('complaints_map.php')) ?>" class="btn btn-outline btn-sm">Map View</a>
            </div>

            <?php if (empty($recentComplaints)): ?>
                <p class="small-muted" style="margin: 0;">No citizen feedback recorded yet.</p>
            <?php else: ?>
                <?php foreach ($recentComplaints as $cm): ?>
                    <div class="feedback-item">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 4px;">
                            <span class="badge badge-neutral"><?= e($cm['category']) ?></span>
                            <span class="badge <?= e(statusBadgeClass($cm['status'])) ?>"><?= e($cm['status']) ?></span>
                        </div>
                        <div style="font-weight: 700; font-size: 14px; margin-bottom: 4px;">
                            <?= e($cm['subject']) ?>
                        </div>
                        <div class="small-muted">
                            <code><?= e($cm['complaint_code']) ?></code> • <?= e($cm['ward_number'] . ' — ' . $cm['ward_name']) ?>
                            <?php if (!empty($cm['project_id'])): ?>
                                • <a href="<?= e(url('project.php?id=' . (int) $cm['project_id'])) ?>"><?= e($cm['project_code']) ?></a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- Call-to-Action Banner -->
<section class="front-container">
    <div class="cta-band">
        <div>
            <h2>See a road or drainage issue in your ward?</h2>
            <p>Sign in to verify ongoing public works, upload site photos, or submit a tracked complaint with SLA accountability.</p>
        </div>
        <div style="display: flex; flex-wrap: wrap; gap: 10px;">
            <?php if ($user): ?>
                <a href="<?= e(url(dashboardPathForRole($user['role']))) ?>" class="btn btn-primary btn-lg">Open My Dashboard</a>
            <?php else: ?>
                <a href="<?= e(url('register.php')) ?>" class="btn btn-primary btn-lg">Create Citizen Account</a>
                <a href="<?= e(url('login.php')) ?>" class="btn btn-outline btn-lg" style="color: #fff; border-color: rgba(255,255,255,0.35); background: transparent;">Sign In</a>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- Website Footer -->
<footer class="site-footer">
    <div class="front-container">
        <div class="footer-grid">
            <div>
                <div class="site-brand" style="margin-bottom: 10px;">
                    <div class="site-brand-mark">🏛️</div>
                    <div>
                        <div class="site-brand-title"><?= e(APP_NAME) ?></div>
                        <div class="site-brand-sub"><?= e(__('app_subtitle')) ?></div>
                    </div>
                </div>
                <p style="margin: 0; max-width: 380px;">
                    An open municipal transparency platform tracking ward budgets, public works progress, contractor performance, and citizen feedback.
                </p>
            </div>

            <div>
                <h4 class="footer-heading">Public Portal</h4>
                <ul class="footer-links">
                    <li><a href="#projects">Public Works Directory</a></li>
                    <li><a href="#wards">Ward Budget Utilization</a></li>
                    <li><a href="<?= e(url('complaints_map.php')) ?>"><?= e(__('complaints_map')) ?></a></li>
                    <li><a href="<?= e(url('leaderboard.php')) ?>"><?= e(__('leaderboard')) ?></a></li>
                    <li><a href="<?= e(url('open_data.php')) ?>"><?= e(__('open_data')) ?></a></li>
                </ul>
            </div>

            <div>
                <h4 class="footer-heading">Portals &amp; Access</h4>
                <ul class="footer-links">
                    <?php if ($user): ?>
                        <li><a href="<?= e(url(dashboardPathForRole($user['role']))) ?>">My <?= e(ucfirst($user['role'])) ?> Dashboard</a></li>
                    <?php else: ?>
                        <li><a href="<?= e(url('login.php')) ?>"><?= e(__('sign_in')) ?></a></li>
                        <li><a href="<?= e(url('register.php')) ?>"><?= e(__('register')) ?></a></li>
                    <?php endif; ?>
                    <li><a href="<?= e(url('reports/open_data_csv.php')) ?>">Export Open Data (CSV)</a></li>
                </ul>
            </div>
        </div>

        <div class="footer-bottom">
            <span>&copy; <?= date('Y') ?> <?= e(APP_NAME) ?>. Public Works &amp; Ward Budget Transparency System.</span>
            <span>Core PHP • MySQL • SHA-256 Audit Trail</span>
        </div>
    </div>
</footer>

<script src="<?= e(url('assets/js/app.js')) ?>"></script>
<script>
    (function () {
        const menuBtn = document.getElementById('frontMenuBtn');
        const nav = document.getElementById('frontNav');
        if (menuBtn && nav) {
            menuBtn.addEventListener('click', function () {
                nav.classList.toggle('open');
            });
        }
    })();
</script>
</body>
</html>
