<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

if (isLoggedIn()) {
    redirect(dashboardPathForRole(currentUser()['role']));
}

$pdo = getDB();
$wards = $pdo->query('SELECT id, ward_number, ward_name FROM wards ORDER BY ward_number ASC')->fetchAll();

$errors = [];
$form = [
    'full_name'   => '',
    'email'       => '',
    'phone'       => '',
    'role'        => 'citizen',
    'ward_id'     => '',
    'employee_id' => '',
    'designation' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();

    $form['full_name']   = trim($_POST['full_name'] ?? '');
    $form['email']       = trim(strtolower($_POST['email'] ?? ''));
    $form['phone']       = trim($_POST['phone'] ?? '');
    $form['role']        = ($_POST['role'] ?? 'citizen') === 'officer' ? 'officer' : 'citizen';
    $form['ward_id']     = $_POST['ward_id'] ?? '';
    $form['employee_id'] = trim($_POST['employee_id'] ?? '');
    $form['designation'] = trim($_POST['designation'] ?? '');
    $password            = $_POST['password'] ?? '';
    $confirm             = $_POST['confirm_password'] ?? '';

    if (strlen($form['full_name']) < 2) {
        $errors[] = 'Full name must be at least 2 characters.';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters.';
    }
    if ($password !== $confirm) {
        $errors[] = 'Passwords do not match.';
    }
    if ($form['role'] === 'officer' && $form['employee_id'] === '') {
        $errors[] = 'Employee ID is required for Ward Officer registration.';
    }

    if (empty($errors)) {
        $chk = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $chk->execute([$form['email']]);
        if ($chk->fetch()) {
            $errors[] = 'An account with this email already exists.';
        }
    }

    if (empty($errors)) {
        $status = $form['role'] === 'officer' ? 'pending' : 'active';
        $wardId = $form['ward_id'] !== '' ? (int) $form['ward_id'] : null;

        $stmt = $pdo->prepare(
            'INSERT INTO users (full_name, email, phone, password_hash, role, status, ward_id, employee_id, designation)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $form['full_name'],
            $form['email'],
            $form['phone'] !== '' ? $form['phone'] : null,
            password_hash($password, PASSWORD_DEFAULT),
            $form['role'],
            $status,
            $wardId,
            $form['role'] === 'officer' ? $form['employee_id'] : null,
            $form['role'] === 'officer' && $form['designation'] !== '' ? $form['designation'] : null,
        ]);

        $newId = (int) $pdo->lastInsertId();
        logActivity($pdo, $newId, $form['role'], 'REGISTER', 'user', $newId, "Registered as {$form['role']} ({$status})");

        if ($status === 'pending') {
            setFlash('info', 'Officer registration submitted! An administrator must approve your account before you can sign in.');
        } else {
            setFlash('success', 'Registration successful! You may now sign in.');
        }
        redirect('login.php');
    }
}

$pageTitle = 'Create Account';
include __DIR__ . '/includes/header.php';
?>

<div class="card auth-card" style="max-width: 560px;">
    <div class="card-header">
        <h2 class="card-title">Register for CivicWorks</h2>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
            <div>
                <?php foreach ($errors as $err): ?>
                    <div>• <?= e($err) ?></div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="">
        <?= csrfField() ?>
        <div class="form-group">
            <label class="form-label" for="role">Account Type</label>
            <select class="form-control" id="role" name="role" onchange="toggleOfficerFields(this.value)">
                <option value="citizen" <?= $form['role'] === 'citizen' ? 'selected' : '' ?>>Citizen (Instant Access)</option>
                <option value="officer" <?= $form['role'] === 'officer' ? 'selected' : '' ?>>Ward Officer / Engineer (Requires Admin Approval)</option>
            </select>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="full_name">Full Name</label>
                <input class="form-control" type="text" id="full_name" name="full_name" value="<?= e($form['full_name']) ?>" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="phone">Phone Number</label>
                <input class="form-control" type="text" id="phone" name="phone" value="<?= e($form['phone']) ?>">
            </div>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="email">Email Address</label>
                <input class="form-control" type="email" id="email" name="email" value="<?= e($form['email']) ?>" required>
            </div>
            <div class="form-group">
                <label class="form-label" for="ward_id">Ward</label>
                <select class="form-control" id="ward_id" name="ward_id">
                    <option value="">-- Select Ward (Optional) --</option>
                    <?php foreach ($wards as $w): ?>
                        <option value="<?= (int) $w['id'] ?>" <?= (string) $form['ward_id'] === (string) $w['id'] ? 'selected' : '' ?>>
                            <?= e($w['ward_number'] . ' — ' . $w['ward_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div id="officerFields" class="form-grid" style="display: <?= $form['role'] === 'officer' ? 'grid' : 'none' ?>;">
            <div class="form-group">
                <label class="form-label" for="employee_id">Employee ID</label>
                <input class="form-control" type="text" id="employee_id" name="employee_id" value="<?= e($form['employee_id']) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="designation">Designation</label>
                <input class="form-control" type="text" id="designation" name="designation" value="<?= e($form['designation']) ?>" placeholder="e.g. Assistant Engineer">
            </div>
        </div>

        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="password">Password (min 8 chars)</label>
                <input class="form-control" type="password" id="password" name="password" required minlength="8">
            </div>
            <div class="form-group">
                <label class="form-label" for="confirm_password">Confirm Password</label>
                <input class="form-control" type="password" id="confirm_password" name="confirm_password" required minlength="8">
            </div>
        </div>

        <button type="submit" class="btn btn-primary" style="width: 100%;">Create Account</button>
    </form>

    <p class="small-muted" style="margin-top: 14px; text-align: center;">
        Already registered? <a href="<?= e(url('login.php')) ?>">Sign in here</a>
    </p>
</div>

<script>
function toggleOfficerFields(role) {
    document.getElementById('officerFields').style.display = role === 'officer' ? 'grid' : 'none';
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
