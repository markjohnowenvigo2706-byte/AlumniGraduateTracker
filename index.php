<?php
declare(strict_types=1);

session_start();
require __DIR__ . '/config.php';

function h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url = 'index.php'): never
{
    header('Location: ' . $url);
    exit;
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrfIsValid(): bool
{
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], (string) $_POST['csrf_token']);
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function postString(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) || is_numeric($value) ? trim((string) $value) : '';
}

function isWithinLength(string $value, int $maximum): bool
{
    return mb_strlen($value, 'UTF-8') <= $maximum;
}

$error = '';
$activeTab = 'login';
$user = null;
$profile = null;
$survey = null;
$flashMessage = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if ($pdo instanceof PDO && isset($_SESSION['user_id'])) {
    $statement = $pdo->prepare(
        'SELECT u.id, u.full_name, u.email, u.role,
                p.graduation_year, p.school, p.strand, p.course_or_training,
                p.employment_status, p.city, p.is_public
         FROM users u
         LEFT JOIN alumni_profiles p ON p.user_id = u.id
         WHERE u.id = ?'
    );
    $statement->execute([(int) $_SESSION['user_id']]);
    $user = $statement->fetch() ?: null;
    if ($user === null) {
        unset($_SESSION['user_id']);
    } elseif ($user['role'] === 'alumni') {
        $profile = $user;
        $statement = $pdo->prepare(
            'SELECT survey_year, current_status, field_related, notes
             FROM tracer_surveys WHERE user_id = ? ORDER BY survey_year DESC LIMIT 1'
        );
        $statement->execute([(int) $user['id']]);
        $survey = $statement->fetch() ?: null;
    }
}

if ($pdo instanceof PDO && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfIsValid()) {
        $error = 'Your form session expired. Refresh the page and try again.';
    } else {
        $action = postString('action');
        if ($action === 'register') {
            $activeTab = 'register';
        } elseif ($action === 'create_admin') {
            $activeTab = 'admin';
        }

        if ($action === 'login') {
            $email = strtolower(postString('email'));
            $statement = $pdo->prepare('SELECT id, password_hash FROM users WHERE email = ?');
            $statement->execute([$email]);
            $account = $statement->fetch();
            if ($account && password_verify(postString('password'), $account['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $account['id'];
                flash('Welcome back.');
                redirect();
            }
            $error = 'Email or password is incorrect.';
        } elseif ($action === 'register' || $action === 'create_admin') {
            $isAdminSetup = $action === 'create_admin';
            $name = postString('full_name');
            $email = strtolower(postString('email'));
            $password = postString('password');
            $confirmPassword = postString('confirm_password');

            if ($isAdminSetup && (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0) {
                $error = 'An administrator account already exists. Ask the administrator to create your account.';
            } elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter your name and a valid email address.';
            } elseif (!isWithinLength($name, 150) || !isWithinLength($email, 190)) {
                $error = 'Your name or email address is too long.';
            } elseif (strlen($password) < 10) {
                $error = 'Use a password with at least 10 characters.';
            } elseif (strlen($password) > 72) {
                $error = 'Use a password that is no longer than 72 bytes.';
            } elseif ($password !== $confirmPassword) {
                $error = 'The passwords do not match.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $statement = $pdo->prepare(
                        'INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, ?)'
                    );
                    $statement->execute([
                        $name,
                        $email,
                        password_hash($password, PASSWORD_DEFAULT),
                        $isAdminSetup ? 'admin' : 'alumni',
                    ]);
                    $userId = (int) $pdo->lastInsertId();
                    if (!$isAdminSetup) {
                        $pdo->prepare('INSERT INTO alumni_profiles (user_id) VALUES (?)')->execute([$userId]);
                    }
                    $pdo->commit();
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $userId;
                    flash($isAdminSetup ? 'Administrator account created.' : 'Your alumni account is ready.');
                    redirect();
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($exception->getCode() === '23000') {
                        $error = 'That email address is already registered.';
                    } else {
                        throw $exception;
                    }
                }
            }
        } elseif ($action === 'save_profile' && $user && $user['role'] === 'alumni') {
            $yearValue = postString('graduation_year');
            $currentYear = (int) date('Y');
            $year = $yearValue === '' ? null : filter_var($yearValue, FILTER_VALIDATE_INT);
            $statuses = ['employed', 'self_employed', 'studying', 'seeking', 'other'];
            $status = postString('employment_status');
            $school = postString('school');
            $strand = postString('strand');
            $course = postString('course_or_training');
            $city = postString('city');
            if ($yearValue !== '' && ($year === false || $year < 1950 || $year > $currentYear + 1)) {
                $error = 'Enter a valid graduation year.';
            } elseif (
                !isWithinLength($school, 150)
                || !isWithinLength($strand, 100)
                || !isWithinLength($course, 150)
                || !isWithinLength($city, 100)
            ) {
                $error = 'One or more profile fields exceed the allowed length.';
            } elseif (!in_array($status, $statuses, true)) {
                $error = 'Choose a valid current status.';
            } else {
                $statement = $pdo->prepare(
                    'UPDATE alumni_profiles
                     SET graduation_year = ?, school = ?, strand = ?, course_or_training = ?,
                         employment_status = ?, city = ?, is_public = ?
                     WHERE user_id = ?'
                );
                $statement->execute([
                    $year === false ? null : $year,
                    $school ?: null,
                    $strand ?: null,
                    $course ?: null,
                    $status,
                    $city ?: null,
                    postString('is_public') === '1' ? 1 : 0,
                    (int) $user['id'],
                ]);
                flash('Your profile has been updated.');
                redirect();
            }
        } elseif ($action === 'save_survey' && $user && $user['role'] === 'alumni') {
            $surveyYear = filter_var(postString('survey_year'), FILTER_VALIDATE_INT);
            $currentStatus = postString('current_status');
            $statuses = ['employed', 'self_employed', 'studying', 'seeking', 'other'];
            if ($surveyYear === false || $surveyYear < 2000 || $surveyYear > (int) date('Y') + 1) {
                $error = 'Choose a valid survey year.';
            } elseif (!in_array($currentStatus, $statuses, true)) {
                $error = 'Choose a valid current status.';
            } else {
                $statement = $pdo->prepare(
                    'INSERT INTO tracer_surveys (user_id, survey_year, current_status, field_related, notes)
                     VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE current_status = VALUES(current_status),
                         field_related = VALUES(field_related), notes = VALUES(notes), submitted_at = CURRENT_TIMESTAMP'
                );
                $statement->execute([
                    (int) $user['id'],
                    $surveyYear,
                    $currentStatus,
                    postString('field_related') === '1' ? 1 : 0,
                    substr(postString('notes'), 0, 1000) ?: null,
                ]);
                flash('Your tracer survey has been saved.');
                redirect();
            }
        } elseif ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            redirect();
        } else {
            $error = 'That action is not available for your account.';
        }
    }
}

$directory = [];
$counts = ['alumni' => 0, 'surveys' => 0, 'employed' => 0];
$surveyBreakdown = [];
$search = trim((string) ($_GET['q'] ?? ''));

if ($pdo instanceof PDO && $user) {
    $isStaff = in_array($user['role'], ['admin', 'guidance'], true);
    if ($isStaff) {
        $counts['alumni'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'alumni'")->fetchColumn();
        $counts['surveys'] = (int) $pdo->query('SELECT COUNT(*) FROM tracer_surveys')->fetchColumn();
        $counts['employed'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM alumni_profiles WHERE employment_status IN ('employed', 'self_employed')"
        )->fetchColumn();
        $surveyBreakdown = $pdo->query(
            'SELECT current_status, COUNT(*) AS total FROM tracer_surveys
             GROUP BY current_status ORDER BY total DESC'
        )->fetchAll();
    }

    $query = 'SELECT u.full_name, p.graduation_year, p.school, p.strand,
                     p.course_or_training, p.employment_status, p.city
              FROM users u JOIN alumni_profiles p ON p.user_id = u.id
              WHERE u.role = "alumni"';
    $parameters = [];
    if (!$isStaff) {
        $query .= ' AND p.is_public = 1';
    }
    if ($search !== '') {
        $query .= ' AND (u.full_name LIKE ? OR p.school LIKE ? OR p.strand LIKE ? OR p.city LIKE ?)';
        $term = '%' . $search . '%';
        $parameters = [$term, $term, $term, $term];
    }
    $query .= ' ORDER BY p.graduation_year DESC, u.full_name LIMIT 100';
    $statement = $pdo->prepare($query);
    $statement->execute($parameters);
    $directory = $statement->fetchAll();
}

$adminCount = $pdo instanceof PDO
    ? (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn()
    : 0;
$token = csrfToken();
$statusLabels = [
    'employed' => 'Employed',
    'self_employed' => 'Self-employed',
    'studying' => 'Studying',
    'seeking' => 'Seeking work',
    'other' => 'Other',
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Alumni &amp; Graduate Tracker</title>
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('alumni-theme');
                var theme = saved === 'dark' || saved === 'light'
                    ? saved
                    : (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
                document.documentElement.dataset.theme = theme;
            } catch (error) {
                document.documentElement.dataset.theme = 'light';
            }
        })();
    </script>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php" aria-label="Alumni Tracker home">
        <img class="brand-logo" src="Dtect.png" alt="">
        <span class="brand-copy">Alumni <span class="brand-light">Tracker</span></span>
    </a>
    <div class="topbar-actions">
        <button class="theme-toggle" type="button" data-theme-toggle aria-label="Switch to dark mode" title="Switch theme">
            <span class="theme-icon theme-icon-light" aria-hidden="true">☀</span>
            <span class="theme-icon theme-icon-dark" aria-hidden="true">◐</span>
            <span class="theme-label">Theme</span>
        </button>
        <?php if ($user): ?>
            <div class="topbar-user">
                <span><?= h($user['full_name']) ?> <small><?= h(ucfirst($user['role'])) ?></small></span>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button class="button button-quiet" type="submit">Sign out</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</header>

<main class="page">
    <?php if (!$pdo): ?>
        <section class="setup-card">
            <span class="eyebrow">DATABASE SETUP NEEDED</span>
            <h1>Connect the tracker to MySQL</h1>
            <p>Import <code>database.sql</code> in phpMyAdmin, then refresh this page.</p>
            <ol>
                <li>Start Apache and MySQL in the XAMPP Control Panel.</li>
                <li>Open <a href="http://localhost/phpmyadmin/">phpMyAdmin</a> and import <code>database.sql</code>.</li>
                <li>Check the database settings in <code>config.php</code> if your MySQL port or password differs.</li>
            </ol>
            <p class="error-detail">Connection failed. The details are recorded in the PHP error log.</p>
        </section>
    <?php elseif (!$user): ?>
        <section class="auth-layout">
            <div class="hero">
                <span class="eyebrow">JHS COMPLETERS · SHS GRADUATES</span>
                <h1>Stay connected.<br><span>Keep moving forward.</span></h1>
                <p>A simple place for graduates to update their journey and for schools to understand what happens after graduation.</p>
                <div class="hero-points"><span>01 &nbsp; Update your profile</span><span>02 &nbsp; Share your next step</span><span>03 &nbsp; Stay part of the community</span></div>
            </div>
            <section class="card auth-card">
                <div class="tabs" role="tablist">
                    <button class="tab <?= $activeTab === 'login' ? 'active' : '' ?>" type="button" data-tab="login">Sign in</button>
                    <button class="tab <?= $activeTab === 'register' ? 'active' : '' ?>" type="button" data-tab="register">Alumni registration</button>
                    <?php if ($adminCount === 0): ?><button class="tab <?= $activeTab === 'admin' ? 'active' : '' ?>" type="button" data-tab="admin">First admin</button><?php endif; ?>
                </div>
                <?php if ($error): ?><p class="notice error"><?= h($error) ?></p><?php endif; ?>
                <form class="tab-panel <?= $activeTab === 'login' ? '' : 'hidden' ?>" data-panel="login" method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="action" value="login">
                    <h2>Welcome back</h2><p class="muted">Sign in to your graduate account.</p>
                    <label>Email address<input name="email" type="email" autocomplete="email" required></label>
                    <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
                    <button class="button button-primary full" type="submit">Sign in <span>→</span></button>
                </form>
                <form class="tab-panel <?= $activeTab === 'register' ? '' : 'hidden' ?>" data-panel="register" method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="action" value="register">
                    <h2>Create alumni account</h2><p class="muted">Use an email address you can access.</p>
                    <label>Full name<input name="full_name" autocomplete="name" maxlength="150" required></label>
                    <label>Email address<input name="email" type="email" autocomplete="email" maxlength="190" required></label>
                    <label>Password <small>At least 10 characters</small><input name="password" type="password" minlength="10" autocomplete="new-password" required></label>
                    <label>Confirm password<input name="confirm_password" type="password" minlength="10" autocomplete="new-password" required></label>
                    <button class="button button-primary full" type="submit">Register <span>→</span></button>
                </form>
                <?php if ($adminCount === 0): ?>
                    <form class="tab-panel <?= $activeTab === 'admin' ? '' : 'hidden' ?>" data-panel="admin" method="post">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="action" value="create_admin">
                        <h2>Create the first admin</h2><p class="muted">This option disappears after the first administrator is created.</p>
                        <label>Full name<input name="full_name" autocomplete="name" maxlength="150" required></label>
                        <label>Email address<input name="email" type="email" autocomplete="email" maxlength="190" required></label>
                        <label>Password <small>At least 10 characters</small><input name="password" type="password" minlength="10" autocomplete="new-password" required></label>
                        <label>Confirm password<input name="confirm_password" type="password" minlength="10" autocomplete="new-password" required></label>
                        <button class="button button-primary full" type="submit">Create admin <span>→</span></button>
                    </form>
                <?php endif; ?>
            </section>
        </section>
    <?php else: ?>
        <section class="welcome-row">
            <div><span class="eyebrow"><?= h(strtoupper($user['role'])) ?> PORTAL</span><h1>Hello, <?= h(explode(' ', $user['full_name'])[0]) ?>.</h1><p class="muted"><?= $user['role'] === 'alumni' ? 'Keep your details current and share your latest step.' : 'Here is the latest alumni tracking overview.' ?></p></div>
            <div class="date-chip"><?= date('F j, Y') ?></div>
        </section>
        <?php if ($flashMessage): ?><p class="notice <?= h($flashMessage['type']) ?>"><?= h($flashMessage['message']) ?></p><?php endif; ?>
        <?php if ($error): ?><p class="notice error"><?= h($error) ?></p><?php endif; ?>

        <?php if (in_array($user['role'], ['admin', 'guidance'], true)): ?>
            <section class="stats-grid">
                <article class="stat-card"><span class="stat-icon">01</span><span class="stat-label">Registered alumni</span><strong><?= number_format($counts['alumni']) ?></strong><small>Graduate accounts</small></article>
                <article class="stat-card"><span class="stat-icon icon-gold">02</span><span class="stat-label">Tracer responses</span><strong><?= number_format($counts['surveys']) ?></strong><small>Submissions received</small></article>
                <article class="stat-card"><span class="stat-icon icon-green">03</span><span class="stat-label">Working alumni</span><strong><?= number_format($counts['employed']) ?></strong><small>Employed or self-employed</small></article>
            </section>
            <section class="content-card">
                <div class="section-heading"><div><span class="eyebrow">GRADUATE RECORDS</span><h2>Alumni directory</h2></div><form class="search-form" method="get"><input name="q" value="<?= h($search) ?>" placeholder="Search name, school, city"><button class="button button-outline" type="submit">Search</button></form></div>
                <div class="table-wrap"><table><thead><tr><th>Graduate</th><th>Year</th><th>School / strand</th><th>Next step</th><th>Location</th></tr></thead><tbody>
                    <?php foreach ($directory as $graduate): ?><tr><td class="person-cell"><span class="avatar"><?= h(strtoupper(substr($graduate['full_name'], 0, 1))) ?></span><?= h($graduate['full_name']) ?></td><td><?= h((string) ($graduate['graduation_year'] ?? '—')) ?></td><td><?= h($graduate['school'] ?: '—') ?><small><?= h($graduate['strand'] ?: '') ?></small></td><td><span class="status"><?= h($statusLabels[$graduate['employment_status']] ?? 'Other') ?></span></td><td><?= h($graduate['city'] ?: '—') ?></td></tr><?php endforeach; ?>
                    <?php if (!$directory): ?><tr><td colspan="5" class="empty">No alumni records match your search yet.</td></tr><?php endif; ?>
                </tbody></table></div>
            </section>
            <section class="content-card breakdown-card"><div class="section-heading"><div><span class="eyebrow">TRACER SURVEY</span><h2>Current graduate status</h2></div><span class="muted">All submitted surveys</span></div>
                <div class="breakdown-grid"><?php foreach ($surveyBreakdown as $item): ?><div class="breakdown-item"><span><?= h($statusLabels[$item['current_status']] ?? 'Other') ?></span><strong><?= number_format((int) $item['total']) ?></strong></div><?php endforeach; ?><?php if (!$surveyBreakdown): ?><p class="empty">Survey results will appear here after alumni submit responses.</p><?php endif; ?></div>
            </section>
        <?php else: ?>
            <section class="alumni-grid">
                <article class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">YOUR DETAILS</span><h2>Graduate profile</h2></div><span class="profile-state"><?= $profile['is_public'] ? 'Public in directory' : 'Private profile' ?></span></div>
                    <form method="post" class="form-grid">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="action" value="save_profile">
                        <label>Full name<input value="<?= h($user['full_name']) ?>" disabled></label>
                        <label>Email<input value="<?= h($user['email']) ?>" disabled></label>
                        <label>Graduation year<input type="number" name="graduation_year" min="1950" max="<?= (int) date('Y') + 1 ?>" value="<?= h((string) ($profile['graduation_year'] ?? '')) ?>"></label>
                        <label>School<input name="school" maxlength="150" value="<?= h($profile['school']) ?>" placeholder="High school"></label>
                        <label>SHS strand<input name="strand" maxlength="100" value="<?= h($profile['strand']) ?>" placeholder="e.g. STEM, HUMSS"></label>
                        <label>Course / training<input name="course_or_training" maxlength="150" value="<?= h($profile['course_or_training']) ?>"></label>
                        <label>Current status<select name="employment_status"><?php foreach ($statusLabels as $value => $label): ?><option value="<?= h($value) ?>" <?= $profile['employment_status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
                        <label>City / municipality<input name="city" maxlength="100" value="<?= h($profile['city']) ?>"></label>
                        <label class="check-label wide"><input type="checkbox" name="is_public" value="1" <?= $profile['is_public'] ? 'checked' : '' ?>> Show my name and graduate details in the alumni directory.</label>
                        <div class="wide form-actions"><button class="button button-primary" type="submit">Save profile <span>→</span></button></div>
                    </form>
                </article>
                <article class="content-card survey-card">
                    <div class="section-heading"><div><span class="eyebrow">ANNUAL CHECK-IN</span><h2>Tracer survey</h2></div><span class="survey-icon">↗</span></div>
                    <p class="muted">Tell us what you are doing now. Your response helps improve future programs.</p>
                    <form method="post" class="stack-form">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>"><input type="hidden" name="action" value="save_survey">
                        <label>Survey year<select name="survey_year"><?php for ($year = (int) date('Y'); $year >= (int) date('Y') - 5; $year--): ?><option value="<?= $year ?>" <?= (int) ($survey['survey_year'] ?? date('Y')) === $year ? 'selected' : '' ?>><?= $year ?></option><?php endfor; ?></select></label>
                        <label>What best describes your current situation?<select name="current_status" required><?php foreach ($statusLabels as $value => $label): ?><option value="<?= h($value) ?>" <?= ($survey['current_status'] ?? $profile['employment_status']) === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
                        <label class="check-label"><input type="checkbox" name="field_related" value="1" <?= !empty($survey['field_related']) ? 'checked' : '' ?>> My work or studies relate to my SHS strand.</label>
                        <label>Anything else you would like to share?<textarea name="notes" rows="4" maxlength="1000" placeholder="Optional"><?= h($survey['notes'] ?? '') ?></textarea></label>
                        <button class="button button-primary full" type="submit">Submit survey <span>→</span></button>
                    </form>
                </article>
            </section>
            <section class="content-card directory-card">
                <div class="section-heading"><div><span class="eyebrow">YOUR COMMUNITY</span><h2>Alumni directory</h2></div><form class="search-form" method="get"><input name="q" value="<?= h($search) ?>" placeholder="Search public profiles"><button class="button button-outline" type="submit">Search</button></form></div>
                <div class="directory-grid"><?php foreach ($directory as $graduate): ?><div class="directory-person"><span class="avatar"><?= h(strtoupper(substr($graduate['full_name'], 0, 1))) ?></span><div><strong><?= h($graduate['full_name']) ?></strong><span><?= h($graduate['school'] ?: 'Graduate') ?><?= $graduate['graduation_year'] ? ' · ' . h((string) $graduate['graduation_year']) : '' ?></span></div></div><?php endforeach; ?><?php if (!$directory): ?><p class="empty">No public profiles yet. Alumni can opt in using the profile form.</p><?php endif; ?></div>
            </section>
        <?php endif; ?>
        <footer class="footer">Alumni &amp; Graduate Tracker <span>·</span> Keep in touch, keep growing.</footer>
    <?php endif; ?>
</main>
<script src="app.js"></script>
</body>
</html>
