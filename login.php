<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

if (isLoggedIn()) {
    $u = currentUser();
    redirect(dashboardPathForRole($u['role']));
}

$error = null;
$emailInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $emailInput = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($emailInput === '' || $password === '') {
        $error = 'Please enter both email and password.';
    } else {
        $result = attemptLogin($emailInput, $password);
        if ($result['ok']) {
            setFlash('success', 'Welcome back, ' . $result['user']['full_name'] . '!');
            redirect(dashboardPathForRole($result['user']['role']));
        }
        $error = $result['error'];
    }
}

$pageTitle = 'Sign In';
include __DIR__ . '/includes/header.php';
?>

<div class="card auth-card">
    <div class="card-header">
        <h2 class="card-title">Portal Sign In</h2>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="">
        <?= csrfField() ?>
        <div class="form-group">
            <label class="form-label" for="email">Email Address</label>
            <input class="form-control" type="email" id="email" name="email" value="<?= e($emailInput) ?>" required autofocus>
        </div>
        <div class="form-group">
            <label class="form-label" for="password">Password</label>
            <input class="form-control" type="password" id="password" name="password" required>
        </div>
        <button type="submit" class="btn btn-primary" style="width: 100%;">Sign In</button>
    </form>

    <p class="small-muted" style="margin-top: 14px; text-align: center;">
        New here? <a href="<?= e(url('register.php')) ?>">Create a Citizen or Officer account</a>
    </p>

    <div class="demo-box">
        <strong>Demo Credentials (Seed Data):</strong><br>
        Admin: <code>admin@civicworks.demo</code> / <code>Admin@123</code><br>
        Officer (Ward 1): <code>officer.w1@civicworks.demo</code> / <code>Officer@123</code><br>
        Citizen: <code>citizen@civicworks.demo</code> / <code>Citizen@123</code>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
