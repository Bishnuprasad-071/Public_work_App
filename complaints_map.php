<?php
require_once __DIR__ . '/includes/auth.php';

$pdo = getDB();
$wards = $pdo->query('SELECT id, ward_number, ward_name FROM wards ORDER BY ward_number ASC')->fetchAll();

$wardFilter = (int) ($_GET['ward_id'] ?? 0);
$statusFilter = $_GET['status'] ?? '';

$where = ['cm.latitude IS NOT NULL', 'cm.longitude IS NOT NULL'];
$params = [];
if ($wardFilter > 0) {
    $where[] = 'cm.ward_id = ?';
    $params[] = $wardFilter;
}
$validStatuses = ['Submitted', 'Under Review', 'In Progress', 'Resolved', 'Rejected'];
if (in_array($statusFilter, $validStatuses, true)) {
    $where[] = 'cm.status = ?';
    $params[] = $statusFilter;
}

$sql = 'SELECT cm.id, cm.complaint_code, cm.category, cm.subject, cm.location_text, cm.status,
               cm.latitude, cm.longitude, cm.created_at, w.ward_number, p.project_code
        FROM complaints cm
        JOIN wards w ON cm.ward_id = w.id
        LEFT JOIN projects p ON cm.project_id = p.id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY cm.created_at DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$pins = $stmt->fetchAll();

$pageTitle = 'Complaints Map';
include __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">

<div class="card">
    <form method="get" class="form-grid" style="align-items: end;">
        <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label" for="ward_id">Filter by Ward</label>
            <select class="form-control" id="ward_id" name="ward_id">
                <option value="0">All Wards</option>
                <?php foreach ($wards as $w): ?>
                    <option value="<?= (int) $w['id'] ?>" <?= $wardFilter === (int) $w['id'] ? 'selected' : '' ?>>
                        <?= e($w['ward_number'] . ' — ' . $w['ward_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label" for="status">Filter by Status</label>
            <select class="form-control" id="status" name="status">
                <option value="">All Statuses</option>
                <?php foreach ($validStatuses as $st): ?>
                    <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= $st ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="display: flex; gap: 8px;">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            <a href="<?= e(url('complaints_map.php')) ?>" class="btn btn-outline btn-sm">Reset</a>
        </div>
    </form>
</div>

<div class="card">
    <div class="card-header">
        <h2 class="card-title">Mapped Citizen Complaints (<?= count($pins) ?>)</h2>
        <span class="small-muted">OpenStreetMap + Leaflet (no personal citizen info shown publicly)</span>
    </div>
    <div id="complaintsMap" style="height: 460px; width: 100%; border-radius: 8px; border: 1px solid var(--border);"></div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const pins = <?= json_encode($pins) ?>;
    const defaultLat = pins.length ? parseFloat(pins[0].latitude) : 28.6139;
    const defaultLng = pins.length ? parseFloat(pins[0].longitude) : 77.2090;

    const map = L.map('complaintsMap').setView([defaultLat, defaultLng], pins.length ? 12 : 5);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);

    function esc(str) {
        const d = document.createElement('div');
        d.textContent = str ?? '';
        return d.innerHTML;
    }

    const bounds = [];
    pins.forEach((p) => {
        const lat = parseFloat(p.latitude);
        const lng = parseFloat(p.longitude);
        if (isNaN(lat) || isNaN(lng)) return;
        const marker = L.marker([lat, lng]).addTo(map);
        marker.bindPopup(
            '<strong>' + esc(p.complaint_code) + '</strong><br>' +
            esc(p.subject) + '<br>' +
            '<small>' + esc(p.ward_number) + ' • ' + esc(p.category) + ' • <b>' + esc(p.status) + '</b></small>' +
            (p.location_text ? '<br><small>' + esc(p.location_text) + '</small>' : '')
        );
        bounds.push([lat, lng]);
    });

    if (bounds.length > 1) {
        map.fitBounds(bounds, { padding: [30, 30] });
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
