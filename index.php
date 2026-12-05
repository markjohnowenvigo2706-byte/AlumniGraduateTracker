<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');
session_start();
require __DIR__ . '/config.php';

function h(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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

function postPassword(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? $value : '';
}

function isWithinLength(string $value, int $maximum): bool
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8') <= $maximum
        : strlen($value) <= $maximum;
}

function hasValidPasswordLength(string $value, int $minimumCharacters, int $maximumBytes): bool
{
    $characterCount = function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);

    return $characterCount >= $minimumCharacters && strlen($value) <= $maximumBytes;
}

function alumniProfileCompletion(array $profile): array
{
    $name = trim((string) ($profile['full_name'] ?? ''));
    $email = strtolower(trim((string) ($profile['email'] ?? '')));
    $lrn = trim((string) ($profile['lrn'] ?? ''));
    $batchYear = filter_var(trim((string) ($profile['batch_year'] ?? '')), FILTER_VALIDATE_INT);
    $exitLevel = trim((string) ($profile['exit_level'] ?? ''));
    $school = trim((string) ($profile['school'] ?? ''));
    $strand = trim((string) ($profile['shs_strand'] ?? ''));
    $contactNo = trim((string) ($profile['contact_no'] ?? ''));
    $city = trim((string) ($profile['city'] ?? ''));

    $requiredFields = [
        'Full name' => $name !== '' && isWithinLength($name, 150),
        'Email' => (bool) filter_var($email, FILTER_VALIDATE_EMAIL) && isWithinLength($email, 190),
        '12-digit LRN' => preg_match('/^\d{12}$/', $lrn) === 1,
        'Batch year' => $batchYear !== false && $batchYear >= 1950 && $batchYear <= (int) date('Y') + 1,
        'Exit level' => in_array($exitLevel, ['JHS_Completer', 'SHS_Graduate'], true),
        'School' => $school !== '' && isWithinLength($school, 150),
        'Contact number' => $contactNo !== '' && isWithinLength($contactNo, 40),
        'City / municipality' => $city !== '' && isWithinLength($city, 100),
    ];
    if ($exitLevel === 'SHS_Graduate') {
        $requiredFields['SHS strand'] = $strand !== '' && isWithinLength($strand, 100);
    }

    $missingFields = array_keys($requiredFields, false, true);
    $requiredFieldCount = count($requiredFields);

    return [
        'complete' => !$missingFields,
        'percentage' => (int) round(
            ($requiredFieldCount - count($missingFields)) * 100 / $requiredFieldCount
        ),
        'missing_fields' => $missingFields,
    ];
}

function csvCell(mixed $value): string
{
    $value = (string) ($value ?? '');

    return preg_match('/^[\t\r\n ]*[=+\-@]/', $value) ? "'" . $value : $value;
}

function isStaff(?array $user): bool
{
    return $user !== null && in_array($user['role'], ['admin', 'guidance'], true);
}

function getString(string $key): string
{
    return isset($_GET[$key]) && is_string($_GET[$key]) ? trim($_GET[$key]) : '';
}

function pageUrl(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    unset($params['export'], $params['download']);
    foreach ($params as $key => $value) {
        if ($value === '' || $value === null) {
            unset($params[$key]);
        }
    }

    return '?' . http_build_query($params);
}

function generateTemporaryPassword(): string
{
    return bin2hex(random_bytes(12));
}

function importRoster(PDO $pdo): array
{
    $file = $_FILES['roster_csv'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Choose a valid CSV file to import.');
    }
    if ((int) $file['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException('The roster file must be no larger than 2 MB.');
    }

    $handle = fopen((string) $file['tmp_name'], 'rb');
    if ($handle === false) {
        throw new RuntimeException('The uploaded roster could not be read.');
    }

    $headers = fgetcsv($handle);
    if (!is_array($headers)) {
        fclose($handle);
        throw new RuntimeException('The CSV file is empty.');
    }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
    $headerMap = [];
    foreach ($headers as $index => $header) {
        $headerMap[strtolower(trim((string) $header))] = $index;
    }

    $required = ['lrn', 'full_name', 'email', 'batch_year', 'exit_level'];
    foreach ($required as $column) {
        if (!array_key_exists($column, $headerMap)) {
            fclose($handle);
            throw new RuntimeException('The CSV must include these headers: lrn, full_name, email, batch_year, exit_level. shs_strand and contact_no are optional.');
        }
    }

    $rows = [];
    $errors = [];
    $seenEmails = [];
    $seenLrns = [];
    $lineNumber = 1;
    $maximumYear = (int) date('Y') + 1;

    while (($record = fgetcsv($handle)) !== false) {
        $lineNumber++;
        if ($record === [null] || count(array_filter($record, static fn($cell): bool => trim((string) $cell) !== '')) === 0) {
            continue;
        }
        if (count($rows) + count($errors) >= 1000) {
            $errors[] = 'Import stopped at 1,000 data rows.';
            break;
        }

        $value = static function (string $column) use ($headerMap, $record): string {
            return isset($headerMap[$column])
                ? trim((string) ($record[$headerMap[$column]] ?? ''))
                : '';
        };
        $lrn = $value('lrn');
        $name = $value('full_name');
        $email = strtolower($value('email'));
        $batchYear = filter_var($value('batch_year'), FILTER_VALIDATE_INT);
        $exitLevel = $value('exit_level');
        $strand = $value('shs_strand');
        $contact = $value('contact_no');

        if (!preg_match('/^\d{12}$/', $lrn)) {
            $errors[] = "Row $lineNumber: LRN must contain exactly 12 digits.";
        } elseif ($name === '' || !isWithinLength($name, 150)) {
            $errors[] = "Row $lineNumber: enter a name of at most 150 characters.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !isWithinLength($email, 190)) {
            $errors[] = "Row $lineNumber: enter a valid email address.";
        } elseif ($batchYear === false || $batchYear < 1950 || $batchYear > $maximumYear) {
            $errors[] = "Row $lineNumber: enter a valid batch year.";
        } elseif (!in_array($exitLevel, ['JHS_Completer', 'SHS_Graduate'], true)) {
            $errors[] = "Row $lineNumber: exit_level must be JHS_Completer or SHS_Graduate.";
        } elseif (!isWithinLength($strand, 100) || !isWithinLength($contact, 40)) {
            $errors[] = "Row $lineNumber: strand or contact number is too long.";
        } elseif (isset($seenEmails[$email]) || isset($seenLrns[$lrn])) {
            $errors[] = "Row $lineNumber: duplicate email or LRN in this file.";
        } else {
            $seenEmails[$email] = true;
            $seenLrns[$lrn] = true;
            $rows[] = [
                'lrn' => $lrn,
                'name' => $name,
                'email' => $email,
                'batch_year' => (int) $batchYear,
                'exit_level' => $exitLevel,
                'shs_strand' => $exitLevel === 'SHS_Graduate' ? ($strand ?: null) : null,
                'contact_no' => $contact ?: null,
                'line' => $lineNumber,
            ];
        }
    }
    fclose($handle);

    if (!$rows) {
        if (!$errors) {
            $errors[] = 'The CSV contains no alumni data rows.';
        }
        return ['created' => 0, 'updated' => 0, 'errors' => $errors, 'credentials' => []];
    }

    $created = 0;
    $updated = 0;
    $credentials = [];
    $pdo->beginTransaction();
    try {
        $find = $pdo->prepare(
            'SELECT u.id, u.email, u.role, p.lrn
             FROM users u
             LEFT JOIN alumni_profiles p ON p.alumni_id = u.id
             WHERE u.email = ? OR p.lrn = ?
             FOR UPDATE'
        );
        $updateUser = $pdo->prepare('UPDATE users SET full_name = ? WHERE id = ?');
        $upsertProfile = $pdo->prepare(
            'INSERT INTO alumni_profiles
                (alumni_id, lrn, batch_year, exit_level, shs_strand, contact_no, is_public, directory_approved)
             VALUES (?, ?, ?, ?, ?, ?, 0, 0)
             ON DUPLICATE KEY UPDATE lrn = VALUES(lrn),
                 batch_year = VALUES(batch_year), exit_level = VALUES(exit_level),
                 shs_strand = VALUES(shs_strand), contact_no = VALUES(contact_no)'
        );
        $insertUser = $pdo->prepare(
            'INSERT INTO users (full_name, email, password_hash, role, must_change_password)
             VALUES (?, ?, ?, "alumni", 1)'
        );

        foreach ($rows as $row) {
            $find->execute([$row['email'], $row['lrn']]);
            $matches = $find->fetchAll(PDO::FETCH_ASSOC);
            if (count($matches) > 1) {
                $errors[] = 'Row ' . $row['line'] . ': email and LRN belong to different accounts.';
                continue;
            }

            if ($matches) {
                $existing = $matches[0];
                if (
                    $existing['role'] !== 'alumni'
                    || $existing['email'] !== $row['email']
                    || ($existing['lrn'] !== null && $existing['lrn'] !== $row['lrn'])
                ) {
                    $errors[] = 'Row ' . $row['line'] . ': the email or LRN is already assigned to another account.';
                    continue;
                }
                $userId = (int) $existing['id'];
                if ($existing['lrn'] === null) {
                    $updateUser->execute([$row['name'], $userId]);
                }
                $updated++;
            } else {
                $temporaryPassword = bin2hex(random_bytes(12));
                $insertUser->execute([
                    $row['name'],
                    $row['email'],
                    password_hash($temporaryPassword, PASSWORD_DEFAULT),
                ]);
                $userId = (int) $pdo->lastInsertId();
                $credentials[] = [
                    'lrn' => $row['lrn'],
                    'name' => $row['name'],
                    'email' => $row['email'],
                    'temporary_password' => $temporaryPassword,
                ];
                $created++;
            }

            $upsertProfile->execute([
                $userId,
                $row['lrn'],
                $row['batch_year'],
                $row['exit_level'],
                $row['shs_strand'],
                $row['contact_no'],
            ]);
        }
        $pdo->commit();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Roster import failed: ' . $exception->getMessage());
        throw new RuntimeException('The roster could not be imported. Check for duplicate email addresses or LRNs, then try again.');
    }

    return [
        'created' => $created,
        'updated' => $updated,
        'errors' => $errors,
        'credentials' => $credentials,
    ];
}

$error = '';
$activeTab = 'login';
$user = null;
$profile = null;
$survey = null;
$flashMessage = $_SESSION['flash'] ?? null;
$importResult = $_SESSION['import_result'] ?? null;
$resetResult = $_SESSION['reset_result'] ?? null;
unset($_SESSION['flash'], $_SESSION['import_result'], $_SESSION['reset_result']);

if ($pdo instanceof PDO && isset($_SESSION['user_id'])) {
    $statement = $pdo->prepare(
        'SELECT u.id, u.full_name, u.email, u.password_hash, u.role, u.must_change_password,
                p.lrn, p.batch_year, p.exit_level, p.school, p.shs_strand,
                p.contact_no, p.course_or_training, p.employment_status, p.city,
                p.is_public, p.directory_approved
         FROM users u
         LEFT JOIN alumni_profiles p ON p.alumni_id = u.id
         WHERE u.id = ?'
    );
    $statement->execute([(int) $_SESSION['user_id']]);
    $user = $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($user === null) {
        unset($_SESSION['user_id']);
    } elseif ($user['role'] === 'alumni') {
        $profile = $user;
        $statement = $pdo->prepare(
            'SELECT survey_year, k12_exit, institution_or_company, course_or_job_title,
                    is_strand_aligned, notes
             FROM tracer_responses
             WHERE alumni_id = ?
             ORDER BY survey_year DESC
             LIMIT 1'
        );
        $statement->execute([(int) $user['id']]);
        $survey = $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

$exitOptions = [
    'Higher_Education' => 'Higher Education',
    'Employment' => 'Employment',
    'Entrepreneurship' => 'Entrepreneurship',
    'Middle_Level_Skills' => 'Middle-Level Skills / TESDA',
    'Unemployed' => 'Unemployed / Seeking work',
];
$exitEmploymentMap = [
    'Higher_Education' => 'studying',
    'Employment' => 'employed',
    'Entrepreneurship' => 'self_employed',
    'Middle_Level_Skills' => 'studying',
    'Unemployed' => 'seeking',
];

if ($pdo instanceof PDO && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = postString('action');
    if ($action === 'register') {
        $activeTab = 'register';
    } elseif ($action === 'create_admin') {
        $activeTab = 'admin';
    }

    if (!csrfIsValid()) {
        $error = 'Your form session expired. Refresh the page and try again.';
    } else {
        $mustChangePassword = $user !== null && (int) $user['must_change_password'] === 1;
        if ($mustChangePassword && !in_array($action, ['change_password', 'logout'], true)) {
            $error = 'Set a new password before using the tracker.';
        } elseif ($action === 'login') {
            $identifier = strtolower(postString('identifier'));
            $password = postPassword('password');
            $isEmail = filter_var($identifier, FILTER_VALIDATE_EMAIL)
                && isWithinLength($identifier, 190);
            $isLrn = preg_match('/^\d{12}$/', $identifier) === 1;

            if ($identifier === '' || $password === '') {
                $error = 'Enter your email address or 12-digit LRN and password.';
            } elseif (!$isEmail && !$isLrn) {
                $error = 'Enter a valid email address or 12-digit LRN.';
            } else {
                $statement = $pdo->prepare(
                    'SELECT u.id, u.password_hash
                     FROM users u
                     LEFT JOIN alumni_profiles p ON p.alumni_id = u.id
                     WHERE u.email = ? OR p.lrn = ?
                     LIMIT 1'
                );
                $statement->execute([$identifier, $identifier]);
                $account = $statement->fetch(PDO::FETCH_ASSOC);
                if ($account && password_verify($password, $account['password_hash'])) {
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int) $account['id'];
                    flash('Welcome back.');
                    redirect();
                }
                $error = 'Email/LRN or password is incorrect.';
            }
        } elseif ($action === 'register' || $action === 'create_admin') {
            $isAdminSetup = $action === 'create_admin';
            $name = postString('full_name');
            $email = strtolower(postString('email'));
            $lrn = postString('lrn');
            $password = postPassword('password');
            $confirmPassword = postPassword('confirm_password');
            $batchYear = filter_var(postString('batch_year'), FILTER_VALIDATE_INT);
            $exitLevel = postString('exit_level');
            $validExitLevels = ['JHS_Completer', 'SHS_Graduate'];
            $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();

            if ($isAdminSetup && $adminCount > 0) {
                $error = 'An administrator account already exists. Ask the administrator to create your account.';
            } elseif ($name === '') {
                $error = 'Enter your full name.';
            } elseif (!isWithinLength($name, 150)) {
                $error = 'Your name must be 150 characters or fewer.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter a valid email address.';
            } elseif (!isWithinLength($email, 190)) {
                $error = 'Your email address must be 190 characters or fewer.';
            } elseif (!$isAdminSetup && !preg_match('/^\d{12}$/', $lrn)) {
                $error = 'Enter the 12-digit LRN shown on your DepEd learner record.';
            } elseif (
                !$isAdminSetup
                && ($batchYear === false
                    || $batchYear < 1950
                    || $batchYear > (int) date('Y') + 1)
            ) {
                $error = 'Enter a valid batch year between 1950 and ' . ((int) date('Y') + 1) . '.';
            } elseif (!$isAdminSetup && !in_array($exitLevel, $validExitLevels, true)) {
                $error = 'Choose JHS completer or SHS graduate as your exit level.';
            } elseif (!hasValidPasswordLength($password, 10, 72)) {
                $error = 'Use a password with at least 10 characters and no more than 72 bytes.';
            } elseif ($confirmPassword === '') {
                $error = 'Confirm your password.';
            } elseif ($password !== $confirmPassword) {
                $error = 'The passwords do not match.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $statement = $pdo->prepare(
                        'INSERT INTO users (full_name, email, password_hash, role)
                         VALUES (?, ?, ?, ?)'
                    );
                    $statement->execute([
                        $name,
                        $email,
                        password_hash($password, PASSWORD_DEFAULT),
                        $isAdminSetup ? 'admin' : 'alumni',
                    ]);
                    $userId = (int) $pdo->lastInsertId();
                    if (!$isAdminSetup) {
                        $statement = $pdo->prepare(
                            'INSERT INTO alumni_profiles
                                (alumni_id, lrn, batch_year, exit_level, directory_approved)
                             VALUES (?, ?, ?, ?, 0)'
                        );
                        $statement->execute([$userId, $lrn, $batchYear, $exitLevel]);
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
                        $error = 'That email address or LRN is already registered.';
                    } else {
                        throw $exception;
                    }
                }
            }
        } elseif ($action === 'change_password' && $user) {
            $currentPassword = postPassword('current_password');
            $newPassword = postPassword('new_password');
            $confirmPassword = postPassword('confirm_password');
            if (!password_verify($currentPassword, $user['password_hash'])) {
                $error = 'The current password is incorrect.';
            } elseif (!hasValidPasswordLength($newPassword, 12, 72)) {
                $error = 'Use a new password with at least 12 characters and no more than 72 bytes.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'The new passwords do not match.';
            } else {
                $statement = $pdo->prepare(
                    'UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?'
                );
                $statement->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int) $user['id']]);
                session_regenerate_id(true);
                flash('Your password has been updated.');
                redirect();
            }
        } elseif ($action === 'save_profile' && $user && $user['role'] === 'alumni') {
            $name = postString('full_name');
            $email = strtolower(postString('email'));
            $lrn = postString('lrn');
            $yearValue = postString('batch_year');
            $batchYear = filter_var($yearValue, FILTER_VALIDATE_INT);
            $exitLevel = postString('exit_level');
            $school = postString('school');
            $strand = $exitLevel === 'SHS_Graduate' ? postString('shs_strand') : '';
            $contactNo = postString('contact_no');
            $course = postString('course_or_training');
            $city = postString('city');
            $completion = alumniProfileCompletion([
                'full_name' => $name,
                'email' => $email,
                'lrn' => $lrn,
                'batch_year' => $yearValue,
                'exit_level' => $exitLevel,
                'school' => $school,
                'shs_strand' => $strand,
                'contact_no' => $contactNo,
                'city' => $city,
            ]);

            if (!$completion['complete']) {
                $error = 'Complete or correct these required profile fields: '
                    . implode(', ', $completion['missing_fields']) . '.';
            } elseif (!isWithinLength($course, 150)) {
                $error = 'Current course / training must be 150 characters or fewer.';
            } else {
                $collision = $pdo->prepare(
                    'SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?'
                );
                $collision->execute([$email, (int) $user['id']]);
                $lrnCollision = $pdo->prepare(
                    'SELECT COUNT(*) FROM alumni_profiles WHERE lrn = ? AND alumni_id <> ?'
                );
                $lrnCollision->execute([$lrn, (int) $user['id']]);
                if ((int) $collision->fetchColumn() > 0 || (int) $lrnCollision->fetchColumn() > 0) {
                    $error = 'That email address or LRN is already assigned to another account.';
                } else {
                    $pdo->beginTransaction();
                    $statement = $pdo->prepare('UPDATE users SET full_name = ?, email = ? WHERE id = ?');
                    $statement->execute([$name, $email, (int) $user['id']]);
                    $statement = $pdo->prepare(
                        'UPDATE alumni_profiles
                         SET lrn = ?, batch_year = ?, exit_level = ?,
                             school = ?, shs_strand = ?, contact_no = ?, course_or_training = ?,
                             city = ?, directory_approved = CASE
                                 WHEN is_public = 0 AND ? = 1 THEN 0
                                 ELSE directory_approved
                             END,
                             is_public = ?
                         WHERE alumni_id = ?'
                    );
                    $publicRequested = postString('is_public') === '1' ? 1 : 0;
                    $statement->execute([
                        $lrn,
                        $batchYear,
                        $exitLevel,
                        $school,
                        $strand ?: null,
                        $contactNo,
                        $course ?: null,
                        $city,
                        $publicRequested,
                        $publicRequested,
                        (int) $user['id'],
                    ]);
                    $pdo->commit();
                    flash('Your profile has been updated. Public visibility may require admin approval.');
                    redirect();
                }
            }
        } elseif ($action === 'save_survey' && $user && $user['role'] === 'alumni') {
            $surveyYear = filter_var(postString('survey_year'), FILTER_VALIDATE_INT);
            $k12Exit = postString('k12_exit');
            $institution = postString('institution_or_company');
            $title = postString('course_or_job_title');
            $notes = postString('notes');
            $validExits = array_keys($exitOptions);
            $requiresDetails = $k12Exit !== 'Unemployed';
            $canAlign = $requiresDetails && ($user['exit_level'] ?? '') === 'SHS_Graduate'
                && trim((string) ($user['shs_strand'] ?? '')) !== '';
            if (!$requiresDetails) {
                $institution = '';
                $title = '';
            }

            if ($surveyYear === false || $surveyYear < 2000 || $surveyYear > (int) date('Y')) {
                $error = 'Choose a valid survey year.';
            } elseif (!in_array($k12Exit, $validExits, true)) {
                $error = 'Choose a valid K–12 exit.';
            } elseif (
                ($requiresDetails && ($institution === '' || $title === ''))
                || !isWithinLength($institution, 255)
                || !isWithinLength($title, 180)
                || !isWithinLength($notes, 1000)
            ) {
                $error = 'Provide the institution/company and course/job details for this exit, and keep fields within their limits.';
            } else {
                $statement = $pdo->prepare(
                    'INSERT INTO tracer_responses
                        (alumni_id, survey_year, k12_exit, institution_or_company,
                         course_or_job_title, is_strand_aligned, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        k12_exit = VALUES(k12_exit),
                        institution_or_company = VALUES(institution_or_company),
                        course_or_job_title = VALUES(course_or_job_title),
                        is_strand_aligned = VALUES(is_strand_aligned),
                        notes = VALUES(notes),
                        updated_at = CURRENT_TIMESTAMP'
                );
                $statement->execute([
                    (int) $user['id'],
                    $surveyYear,
                    $k12Exit,
                    $institution ?: null,
                    $title ?: null,
                    $canAlign && postString('is_strand_aligned') === '1' ? 1 : 0,
                    $notes ?: null,
                ]);
                flash('Your annual tracer response has been saved.');
                redirect();
            }
        } elseif ($action === 'post_opportunity' && isStaff($user)) {
            $title = postString('title');
            $category = postString('category');
            $description = postString('description');
            if (
                $title === ''
                || !isWithinLength($title, 180)
                || !in_array($category, ['Scholarship', 'Job_Opening', 'Reunion'], true)
                || $description === ''
                || !isWithinLength($description, 2000)
            ) {
                $error = 'Enter a title, valid opportunity category, and description (maximum 2,000 characters).';
            } else {
                $statement = $pdo->prepare(
                    'INSERT INTO alumni_opportunities (title, category, description, posted_by)
                     VALUES (?, ?, ?, ?)'
                );
                $statement->execute([$title, $category, $description, (int) $user['id']]);
                flash('The bulletin was published.');
                redirect();
            }
        } elseif ($action === 'delete_opportunity' && isStaff($user)) {
            $opportunityId = filter_var(postString('opp_id'), FILTER_VALIDATE_INT);
            if ($opportunityId === false || $opportunityId < 1) {
                $error = 'Choose a valid bulletin item.';
            } else {
                $statement = $pdo->prepare(
                    'DELETE FROM alumni_opportunities
                     WHERE opp_id = ? AND (? = "admin" OR posted_by = ?)'
                );
                $statement->execute([
                    $opportunityId,
                    $user['role'],
                    (int) $user['id'],
                ]);
                flash($statement->rowCount() === 1 ? 'The bulletin was removed.' : 'That bulletin is not available to remove.', $statement->rowCount() === 1 ? 'success' : 'error');
                redirect();
            }
        } elseif ($action === 'moderate_visibility' && $user && $user['role'] === 'admin') {
            $alumniId = filter_var(postString('alumni_id'), FILTER_VALIDATE_INT);
            $approved = postString('approved');
            if ($alumniId === false || $alumniId < 1 || !in_array($approved, ['0', '1'], true)) {
                $error = 'Choose a valid directory moderation action.';
            } else {
                $lookup = $pdo->prepare(
                    'SELECT u.full_name, u.email, p.lrn, p.batch_year, p.exit_level,
                            p.school, p.shs_strand, p.contact_no, p.city, p.is_public
                     FROM users u
                     INNER JOIN alumni_profiles p ON p.alumni_id = u.id
                     WHERE p.alumni_id = ? AND u.role = "alumni"'
                );
                $lookup->execute([$alumniId]);
                $target = $lookup->fetch(PDO::FETCH_ASSOC);
                $completion = $target ? alumniProfileCompletion($target) : null;
                if (!$target) {
                    $error = 'That alumni profile was not found.';
                } elseif (!(int) $target['is_public']) {
                    $error = 'This alumnus has not opted into the public directory.';
                } elseif ($approved === '1' && !$completion['complete']) {
                    $error = 'Cannot approve this profile. Missing or invalid required fields: '
                        . implode(', ', $completion['missing_fields']) . '.';
                } else {
                    $statement = $pdo->prepare(
                        'UPDATE alumni_profiles p
                         INNER JOIN users u ON u.id = p.alumni_id
                         SET p.directory_approved = ?
                         WHERE p.alumni_id = ? AND u.role = "alumni" AND p.is_public = 1'
                    );
                    $statement->execute([(int) $approved, $alumniId]);
                    if ($statement->rowCount() === 1) {
                        flash($approved === '1' ? 'Directory profile approved.' : 'Directory profile unpublished.');
                        redirect();
                    }
                    $error = 'The directory status could not be updated. Check that the alumnus is still opted in.';
                }
            }
        } elseif ($action === 'create_guidance' && $user && $user['role'] === 'admin') {
            $name = postString('full_name');
            $email = strtolower(postString('email'));
            $password = postPassword('password');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter a name and a valid email address.';
            } elseif (!isWithinLength($name, 150) || !isWithinLength($email, 190)) {
                $error = 'The name or email address is too long.';
            } elseif (!hasValidPasswordLength($password, 12, 72)) {
                $error = 'Use a guidance password with at least 12 characters and no more than 72 bytes.';
            } else {
                try {
                    $statement = $pdo->prepare(
                        'INSERT INTO users (full_name, email, password_hash, role, must_change_password)
                         VALUES (?, ?, ?, "guidance", 1)'
                    );
                    $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                    flash('Guidance account created.');
                    redirect();
                } catch (PDOException $exception) {
                    if ($exception->getCode() === '23000') {
                        $error = 'That email address is already registered.';
                    } else {
                        throw $exception;
                    }
                }
            }
        } elseif ($action === 'import_roster' && $user && $user['role'] === 'admin') {
            try {
                $_SESSION['import_result'] = importRoster($pdo);
                redirect();
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();
            }
        } elseif ($action === 'reset_alumni_password' && $user && $user['role'] === 'admin') {
            $alumniId = filter_var(postString('alumni_id'), FILTER_VALIDATE_INT);
            if ($alumniId === false || $alumniId < 1) {
                $error = 'Choose a valid alumni account.';
            } else {
                $lookup = $pdo->prepare('SELECT id, full_name, email FROM users WHERE id = ? AND role = "alumni"');
                $lookup->execute([$alumniId]);
                $target = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!$target) {
                    flash('That alumni account was not found.', 'error');
                } else {
                    $temporaryPassword = generateTemporaryPassword();
                    $statement = $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?');
                    $statement->execute([password_hash($temporaryPassword, PASSWORD_DEFAULT), $alumniId]);
                    $_SESSION['reset_result'] = [
                        'name' => $target['full_name'],
                        'email' => $target['email'],
                        'temporary_password' => $temporaryPassword,
                    ];
                    flash('A temporary password was generated for ' . $target['full_name'] . '.');
                }
                redirect();
            }
        } elseif ($action === 'approve_all_pending' && $user && $user['role'] === 'admin') {
            $approvedCount = 0;
            $skippedCount = 0;
            $pdo->beginTransaction();
            try {
                $pending = $pdo->query(
                    'SELECT u.id, u.full_name, u.email, p.lrn, p.batch_year, p.exit_level,
                            p.school, p.shs_strand, p.contact_no, p.city
                     FROM users u
                     INNER JOIN alumni_profiles p ON p.alumni_id = u.id
                     WHERE u.role = "alumni" AND p.is_public = 1 AND p.directory_approved = 0
                     FOR UPDATE'
                )->fetchAll(PDO::FETCH_ASSOC);
                $approve = $pdo->prepare(
                    'UPDATE alumni_profiles
                     SET directory_approved = 1
                     WHERE alumni_id = ? AND is_public = 1 AND directory_approved = 0'
                );
                foreach ($pending as $candidate) {
                    if (!alumniProfileCompletion($candidate)['complete']) {
                        $skippedCount++;
                        continue;
                    }
                    $approve->execute([(int) $candidate['id']]);
                    $approvedCount += $approve->rowCount();
                }
                $pdo->commit();
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            flash(
                $approvedCount . ' directory request(s) approved; '
                . $skippedCount . ' skipped because required profile fields are incomplete or invalid.'
            );
            redirect();
        } elseif ($action === 'logout' && $user) {
            $_SESSION = [];
            session_destroy();
            redirect();
        } else {
            $error = 'That action is not available for your account.';
        }
    }
}

if ($pdo instanceof PDO && isStaff($user) && isset($_GET['download']) && $_GET['download'] === 'roster-template') {
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('Only administrators can download the roster template.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="alumni-roster-template.csv"');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'wb');
    fputcsv($output, ['lrn', 'full_name', 'email', 'batch_year', 'exit_level', 'shs_strand', 'contact_no']);
    fclose($output);
    exit;
}

$currentYear = (int) date('Y');
$selectedYear = filter_var($_GET['year'] ?? $currentYear, FILTER_VALIDATE_INT);
if ($selectedYear === false || $selectedYear < 2000 || $selectedYear > $currentYear) {
    $selectedYear = $currentYear;
}
$search = isset($_GET['q']) && is_scalar($_GET['q']) ? trim((string) $_GET['q']) : '';
$directory = [];
$opportunities = [];
$counts = ['alumni' => 0, 'responses' => 0, 'response_rate' => 0, 'aligned' => 0];
$exitCounts = array_fill_keys(array_keys($exitOptions), 0);
$rateRows = [];
$alignmentRows = [];
$summaryRows = [];
$availableYears = [$currentYear];
$filterBatch = null;
$filterLevel = '';
$filterResponse = '';
$filterDirectory = '';
$sort = 'batch';
$order = 'desc';
$perPage = 20;
$pageNumber = 1;
$totalPages = 1;
$registryTotal = 0;
$batchOptions = [];
$pendingApprovals = 0;
$pendingProfiles = [];
$nonRespondents = [];
$recentResponses = [];
$trendRows = [];
$isAdmin = $user !== null && $user['role'] === 'admin';
$staff = isStaff($user);

if ($pdo instanceof PDO && $user && (int) $user['must_change_password'] === 0) {
    $statement = $pdo->query('SELECT DISTINCT survey_year FROM tracer_responses ORDER BY survey_year DESC');
    $availableYears = array_unique(array_merge(
        [$currentYear],
        array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN))
    ));
    if (!in_array((int) $selectedYear, $availableYears, true)) {
        $availableYears[] = (int) $selectedYear;
    }

    if ($staff) {
        $counts['alumni'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'alumni'")->fetchColumn();
        $statement = $pdo->prepare('SELECT COUNT(DISTINCT alumni_id) FROM tracer_responses WHERE survey_year = ?');
        $statement->execute([(int) $selectedYear]);
        $counts['responses'] = (int) $statement->fetchColumn();
        $counts['response_rate'] = $counts['alumni'] > 0
            ? (int) round($counts['responses'] * 100 / $counts['alumni'])
            : 0;

        $statement = $pdo->prepare(
            'SELECT k12_exit, COUNT(*) AS total,
                    SUM(is_strand_aligned) AS aligned
             FROM tracer_responses
             WHERE survey_year = ? AND k12_exit IS NOT NULL
             GROUP BY k12_exit'
        );
        $statement->execute([(int) $selectedYear]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($exitCounts[$row['k12_exit']])) {
                $exitCounts[$row['k12_exit']] = (int) $row['total'];
            }
            $counts['aligned'] += (int) $row['aligned'];
        }
        $counts['aligned'] = $counts['responses'] > 0
            ? (int) round($counts['aligned'] * 100 / $counts['responses'])
            : 0;

        $statement = $pdo->prepare(
            'SELECT p.batch_year, p.exit_level, COALESCE(NULLIF(p.shs_strand, ""), "Not specified") AS shs_strand,
                    COUNT(DISTINCT u.id) AS cohort_count,
                    COUNT(DISTINCT r.alumni_id) AS respondent_count
             FROM users u
             INNER JOIN alumni_profiles p ON p.alumni_id = u.id
             LEFT JOIN tracer_responses r ON r.alumni_id = u.id AND r.survey_year = ?
             WHERE u.role = "alumni"
             GROUP BY p.batch_year, p.exit_level, p.shs_strand
             ORDER BY p.batch_year DESC, p.exit_level, p.shs_strand'
        );
        $statement->execute([(int) $selectedYear]);
        $rateRows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $statement = $pdo->prepare(
            'SELECT COALESCE(NULLIF(p.shs_strand, ""), "Not specified") AS shs_strand,
                    COUNT(r.tracer_id) AS response_count,
                    SUM(r.is_strand_aligned) AS aligned_count
             FROM tracer_responses r
             INNER JOIN alumni_profiles p ON p.alumni_id = r.alumni_id
             WHERE r.survey_year = ?
             GROUP BY p.shs_strand
             ORDER BY response_count DESC, shs_strand'
        );
        $statement->execute([(int) $selectedYear]);
        $alignmentRows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $statement = $pdo->prepare(
            'SELECT batch_year, shs_strand, k12_exit, graduate_count
             FROM vw_exit_summary
             WHERE survey_year = ?
             ORDER BY batch_year DESC, shs_strand, k12_exit'
        );
        $statement->execute([(int) $selectedYear]);
        $summaryRows = $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    $filterBatch = filter_var(getString('batch'), FILTER_VALIDATE_INT);
    $filterBatch = $filterBatch === false ? null : $filterBatch;
    $filterLevel = in_array(getString('level'), ['JHS_Completer', 'SHS_Graduate'], true) ? getString('level') : '';
    $filterResponse = in_array(getString('response'), ['responded', 'pending'], true) ? getString('response') : '';
    $filterDirectory = in_array(getString('dir'), ['approved', 'awaiting', 'private'], true) ? getString('dir') : '';
    $sortMap = ['name' => 'u.full_name', 'batch' => 'p.batch_year', 'strand' => 'p.shs_strand', 'level' => 'p.exit_level'];
    $sort = array_key_exists(getString('sort'), $sortMap) ? getString('sort') : 'batch';
    $order = getString('order') === 'asc' ? 'asc' : 'desc';
    $pageNumber = max(1, (int) getString('page'));

    $where = ['u.role = "alumni"'];
    $whereParams = [];
    if (!$staff) {
        $where[] = 'p.is_public = 1 AND p.directory_approved = 1';
    } else {
        if ($filterBatch !== null) {
            $where[] = 'p.batch_year = ?';
            $whereParams[] = $filterBatch;
        }
        if ($filterLevel !== '') {
            $where[] = 'p.exit_level = ?';
            $whereParams[] = $filterLevel;
        }
        if ($filterResponse !== '') {
            $where[] = ($filterResponse === 'pending' ? 'NOT ' : '')
                . 'EXISTS (SELECT 1 FROM tracer_responses rx WHERE rx.alumni_id = u.id AND rx.survey_year = ?)';
            $whereParams[] = (int) $selectedYear;
        }
        if ($filterDirectory === 'approved') {
            $where[] = 'p.is_public = 1 AND p.directory_approved = 1';
        } elseif ($filterDirectory === 'awaiting') {
            $where[] = 'p.is_public = 1 AND p.directory_approved = 0';
        } elseif ($filterDirectory === 'private') {
            $where[] = 'p.is_public = 0';
        }
    }
    if ($search !== '') {
        $term = '%' . $search . '%';
        if ($staff) {
            $where[] = '(u.full_name LIKE ? OR p.school LIKE ? OR p.shs_strand LIKE ? OR p.city LIKE ? OR u.email LIKE ? OR p.lrn LIKE ?)';
            array_push($whereParams, $term, $term, $term, $term, $term, $term);
        } else {
            $where[] = '(u.full_name LIKE ? OR p.school LIKE ? OR p.shs_strand LIKE ? OR p.city LIKE ?)';
            array_push($whereParams, $term, $term, $term, $term);
        }
    }
    $whereSql = implode(' AND ', $where);

    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM users u INNER JOIN alumni_profiles p ON p.alumni_id = u.id WHERE ' . $whereSql
    );
    $statement->execute($whereParams);
    $registryTotal = (int) $statement->fetchColumn();
    $totalPages = max(1, (int) ceil($registryTotal / $perPage));
    $pageNumber = min($pageNumber, $totalPages);

    $listSql = 'SELECT u.id, u.full_name, p.batch_year, p.exit_level, p.school, p.shs_strand, p.city,
                       p.is_public, p.directory_approved'
        . ($staff ? ', u.email, p.lrn, p.contact_no,
                       (SELECT COUNT(*) FROM tracer_responses r2 WHERE r2.alumni_id = u.id AND r2.survey_year = ?) AS has_response' : '')
        . ' FROM users u INNER JOIN alumni_profiles p ON p.alumni_id = u.id WHERE ' . $whereSql
        . ' ORDER BY ' . $sortMap[$sort] . ' ' . strtoupper($order) . ', u.full_name ASC'
        . ' LIMIT ' . $perPage . ' OFFSET ' . (($pageNumber - 1) * $perPage);
    $statement = $pdo->prepare($listSql);
    $statement->execute($staff ? array_merge([(int) $selectedYear], $whereParams) : $whereParams);
    $directory = $statement->fetchAll(PDO::FETCH_ASSOC);

    if ($staff) {
        $batchOptions = array_map(
            'intval',
            $pdo->query('SELECT DISTINCT batch_year FROM alumni_profiles WHERE batch_year IS NOT NULL ORDER BY batch_year DESC')
                ->fetchAll(PDO::FETCH_COLUMN)
        );
        $pendingApprovals = (int) $pdo->query(
            'SELECT COUNT(*) FROM alumni_profiles WHERE is_public = 1 AND directory_approved = 0'
        )->fetchColumn();

        $statement = $pdo->prepare(
            'SELECT u.full_name, r.k12_exit, r.institution_or_company, r.updated_at
             FROM tracer_responses r
             INNER JOIN users u ON u.id = r.alumni_id
             WHERE r.survey_year = ?
             ORDER BY r.updated_at DESC
             LIMIT 8'
        );
        $statement->execute([(int) $selectedYear]);
        $recentResponses = $statement->fetchAll(PDO::FETCH_ASSOC);

        $trendRows = $pdo->query(
            'SELECT survey_year, COUNT(DISTINCT alumni_id) AS responded
             FROM tracer_responses
             GROUP BY survey_year
             ORDER BY survey_year DESC
             LIMIT 6'
        )->fetchAll(PDO::FETCH_ASSOC);
        $trendRows = array_reverse($trendRows);

        $statement = $pdo->prepare(
            'SELECT u.id, u.full_name, u.email, p.lrn, p.batch_year, p.exit_level, p.shs_strand, p.contact_no
             FROM users u
             INNER JOIN alumni_profiles p ON p.alumni_id = u.id
             WHERE u.role = "alumni"
               AND NOT EXISTS (SELECT 1 FROM tracer_responses r WHERE r.alumni_id = u.id AND r.survey_year = ?)
             ORDER BY p.batch_year DESC, u.full_name
             LIMIT 200'
        );
        $statement->execute([(int) $selectedYear]);
        $nonRespondents = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($isAdmin) {
            $pendingProfiles = $pdo->query(
                'SELECT u.id, u.full_name, p.batch_year, p.exit_level, p.school, p.shs_strand, p.city
                 FROM users u INNER JOIN alumni_profiles p ON p.alumni_id = u.id
                 WHERE u.role = "alumni" AND p.is_public = 1 AND p.directory_approved = 0
                 ORDER BY p.updated_at DESC
                 LIMIT 50'
            )->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    $opportunities = $pdo->query(
        'SELECT o.opp_id, o.title, o.category, o.description, o.posted_by, o.created_at,
                u.full_name AS poster_name
         FROM alumni_opportunities o
         INNER JOIN users u ON u.id = o.posted_by
         ORDER BY o.created_at DESC
         LIMIT 50'
    )->fetchAll(PDO::FETCH_ASSOC);
}

if (
    $pdo instanceof PDO && isStaff($user) && (int) $user['must_change_password'] === 0
    && isset($_GET['export']) && $_GET['export'] === 'tracer'
) {
    $statement = $pdo->prepare(
        'SELECT r.survey_year, r.k12_exit, u.full_name, u.email, p.lrn, p.batch_year,
                p.exit_level, p.shs_strand, r.institution_or_company, r.course_or_job_title,
                r.is_strand_aligned, r.updated_at
         FROM tracer_responses r
         INNER JOIN users u ON u.id = r.alumni_id
         INNER JOIN alumni_profiles p ON p.alumni_id = r.alumni_id
         WHERE r.survey_year = ?
         ORDER BY p.batch_year DESC, p.shs_strand, u.full_name'
    );
    $statement->execute([(int) $selectedYear]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tracer-report-' . (int) $selectedYear . '.csv"');
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'wb');
    fputcsv($output, [
        'survey_year', 'k12_exit', 'full_name', 'email', 'lrn', 'batch_year',
        'exit_level', 'shs_strand', 'institution_or_company', 'course_or_job_title',
        'is_strand_aligned', 'updated_at',
    ]);
    while ($row = $statement->fetch(PDO::FETCH_NUM)) {
        fputcsv($output, array_map('csvCell', $row));
    }
    fclose($output);
    exit;
}

if (
    $pdo instanceof PDO && isStaff($user) && (int) $user['must_change_password'] === 0
    && isset($_GET['export']) && in_array($_GET['export'], ['registry', 'nonrespondents'], true)
) {
    $onlyPending = $_GET['export'] === 'nonrespondents';
    $statement = $pdo->prepare(
        'SELECT u.full_name, u.email, p.lrn, p.batch_year, p.exit_level, p.shs_strand, p.school,
                p.contact_no, p.city,
                CASE WHEN p.is_public = 1 AND p.directory_approved = 1 THEN "Approved"
                     WHEN p.is_public = 1 THEN "Awaiting approval" ELSE "Private" END AS directory_status,
                (SELECT r.k12_exit FROM tracer_responses r WHERE r.alumni_id = u.id AND r.survey_year = ?) AS k12_exit
         FROM users u
         INNER JOIN alumni_profiles p ON p.alumni_id = u.id
         WHERE u.role = "alumni"'
        . ($onlyPending ? ' AND NOT EXISTS (SELECT 1 FROM tracer_responses rn WHERE rn.alumni_id = u.id AND rn.survey_year = ?)' : '')
        . ' ORDER BY p.batch_year DESC, u.full_name'
    );
    $statement->execute($onlyPending ? [(int) $selectedYear, (int) $selectedYear] : [(int) $selectedYear]);
    $fileName = ($onlyPending ? 'no-response-' : 'alumni-registry-') . (int) $selectedYear . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'wb');
    fputcsv($output, [
        'full_name', 'email', 'lrn', 'batch_year', 'exit_level', 'shs_strand', 'school',
        'contact_no', 'city', 'directory_status', 'k12_exit_' . (int) $selectedYear,
    ]);
    while ($row = $statement->fetch(PDO::FETCH_NUM)) {
        fputcsv($output, array_map('csvCell', $row));
    }
    fclose($output);
    exit;
}

$adminCount = $pdo instanceof PDO
    ? (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn()
    : 0;
if ($adminCount > 0 && $activeTab === 'admin') {
    $activeTab = 'login';
}
$token = csrfToken();
$categoryLabels = [
    'Scholarship' => 'Scholarship',
    'Job_Opening' => 'Job opening',
    'Reunion' => 'Reunion',
];
$maxExitCount = max(1, max($exitCounts));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title> AlumniGraduateTracker</title>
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
        <span class="brand-copy">Dtech <span class="brand-light">Konek</span></span>
    </a>
    <div class="topbar-actions">
        <button class="theme-toggle" type="button" data-theme-toggle aria-label="Switch theme" title="Switch theme">
            <span class="theme-icon theme-icon-light" aria-hidden="true">☀</span>
            <span class="theme-icon theme-icon-dark" aria-hidden="true">◐</span>
            <span class="theme-label">Theme</span>
        </button>
        <?php if ($user): ?>
            <div class="topbar-user">
                <span><?= h($user['full_name']) ?><small><?= h(ucfirst($user['role'])) ?></small></span>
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
            <p>Start Apache and MySQL, then check the connection settings in <code>config.php</code>.</p>
            <p class="notice error" role="alert"><?= h($databaseError ?? 'The database connection is unavailable.') ?></p>
        </section>
    <?php elseif (!$user): ?>
        <section class="auth-layout">
            <div class="hero">
                <span class="eyebrow">JHS COMPLETERS · SHS GRADUATES</span>
                <h1>Stay connected.<br><span>Keep moving forward.</span></h1>
                <p>Track each graduate’s next step across higher education, employment, entrepreneurship, middle-level skills, and job seeking.</p>
                <div class="hero-points">
                    <span>01 &nbsp; Update your profile</span>
                    <span>02 &nbsp; Share your annual tracer response</span>
                    <span>03 &nbsp; Find scholarships and opportunities</span>
                </div>
            </div>
            <section class="card auth-card">
                <div class="tabs" role="tablist">
                    <button id="login-tab" class="tab <?= $activeTab === 'login' ? 'active' : '' ?>" type="button" role="tab" tabindex="<?= $activeTab === 'login' ? '0' : '-1' ?>" aria-selected="<?= $activeTab === 'login' ? 'true' : 'false' ?>" aria-controls="login-panel" data-tab="login">Sign in</button>
                    <button id="register-tab" class="tab <?= $activeTab === 'register' ? 'active' : '' ?>" type="button" role="tab" tabindex="<?= $activeTab === 'register' ? '0' : '-1' ?>" aria-selected="<?= $activeTab === 'register' ? 'true' : 'false' ?>" aria-controls="register-panel" data-tab="register">Create alumni account</button>
                    <?php if ($adminCount === 0): ?><button id="admin-tab" class="tab <?= $activeTab === 'admin' ? 'active' : '' ?>" type="button" role="tab" tabindex="<?= $activeTab === 'admin' ? '0' : '-1' ?>" aria-selected="<?= $activeTab === 'admin' ? 'true' : 'false' ?>" aria-controls="admin-panel" data-tab="admin">First admin setup</button><?php endif; ?>
                </div>
                <?php if ($error): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>
                <form id="login-panel" class="tab-panel <?= $activeTab === 'login' ? '' : 'hidden' ?>" role="tabpanel" aria-labelledby="login-tab" data-panel="login" method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="login">
                    <h2>Welcome back</h2>
                    <p class="muted">Sign in with your registered email or 12-digit LRN.</p>
                    <label>Email address or 12-digit LRN<input name="identifier" autocomplete="username" maxlength="190" value="<?= h(postString('identifier')) ?>" aria-describedby="login-identifier-help" required></label>
                    <small id="login-identifier-help" class="muted">Use the same email address or DepEd LRN you registered with.</small>
                    <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
                    <button class="button button-primary full" type="submit">Sign in <span>→</span></button>
                </form>
                <form id="register-panel" class="tab-panel <?= $activeTab === 'register' ? '' : 'hidden' ?>" role="tabpanel" aria-labelledby="register-tab" data-panel="register" method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="register">
                    <h2>Create your alumni account</h2>
                    <p class="muted">Enter the required details below. Use your own email address and 12-digit DepEd LRN.</p>
                    <label>Full name<input name="full_name" autocomplete="name" maxlength="150" pattern=".*\S.*" title="Enter a name, not only spaces." value="<?= h(postString('full_name')) ?>" required></label>
                    <label>Email address<input name="email" type="email" autocomplete="email" maxlength="190" value="<?= h(postString('email')) ?>" required></label>
                    <label>12-digit DepEd LRN<input name="lrn" inputmode="numeric" pattern="[0-9]{12}" maxlength="12" value="<?= h(postString('lrn')) ?>" required></label>
                    <div class="form-grid">
                        <label>Batch year<input name="batch_year" type="number" min="1950" max="<?= $currentYear + 1 ?>" value="<?= h(postString('batch_year')) ?>" aria-describedby="registration-batch-help" required><small id="registration-batch-help">Year you completed this school level.</small></label>
                        <label>Exit level<select name="exit_level" aria-describedby="registration-level-help" required>
                            <option value="">Choose your level</option>
                            <option value="SHS_Graduate" <?= postString('exit_level') === 'SHS_Graduate' ? 'selected' : '' ?>>SHS graduate</option>
                            <option value="JHS_Completer" <?= postString('exit_level') === 'JHS_Completer' ? 'selected' : '' ?>>JHS completer</option>
                        </select><small id="registration-level-help">Choose the highest level you completed at this school.</small></label>
                    </div>
                    <label>Password<input name="password" type="password" minlength="10" maxlength="72" autocomplete="new-password" aria-describedby="registration-password-help" required><small id="registration-password-help">Required. Use 10 or more characters (maximum 72 bytes).</small></label>
                    <label>Confirm password<input name="confirm_password" type="password" minlength="10" maxlength="72" autocomplete="new-password" required></label>
                    <button class="button button-primary full" type="submit">Register <span>→</span></button>
                </form>
                <?php if ($adminCount === 0): ?>
                    <form id="admin-panel" class="tab-panel <?= $activeTab === 'admin' ? '' : 'hidden' ?>" role="tabpanel" aria-labelledby="admin-tab" data-panel="admin" method="post">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="create_admin">
                        <h2>Create the first admin</h2>
                        <p class="muted">This setup option is removed after the first admin is created.</p>
                        <label>Full name<input name="full_name" maxlength="150" value="<?= h(postString('full_name')) ?>" required></label>
                        <label>Email address<input name="email" type="email" maxlength="190" value="<?= h(postString('email')) ?>" required></label>
                        <label>Password <small>At least 10 characters</small><input name="password" type="password" minlength="10" maxlength="72" required></label>
                        <label>Confirm password<input name="confirm_password" type="password" minlength="10" maxlength="72" required></label>
                        <button class="button button-primary full" type="submit">Create admin</button>
                    </form>
                <?php endif; ?>
            </section>
        </section>
    <?php else:
        $firstName = explode(' ', trim((string) $user['full_name']))[0];
        $hour = (int) date('G');
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
        $mustChange = (int) $user['must_change_password'] === 1;
        $profileProgressMessage = '';
        $requiredMissingFields = [];
        $filtersActive = $filterBatch !== null || $filterLevel !== '' || $filterResponse !== '' || $filterDirectory !== '';
        $registryRequested = isset($_GET['q']) || isset($_GET['sort']) || isset($_GET['page']) || $filtersActive;
        $totalExitResponses = array_sum($exitCounts);
        $notResponded = max(0, $counts['alumni'] - $counts['responses']);

        $lowCohorts = array_values(array_filter($rateRows, static fn(array $row): bool => (int) $row['cohort_count'] > 0));
        usort($lowCohorts, static function (array $a, array $b): int {
            $rateA = (int) $a['respondent_count'] / max(1, (int) $a['cohort_count']);
            $rateB = (int) $b['respondent_count'] / max(1, (int) $b['cohort_count']);
            return $rateA <=> $rateB ?: (int) $b['cohort_count'] <=> (int) $a['cohort_count'];
        });
        $lowCohorts = array_slice($lowCohorts, 0, 5);
        $maxTrend = 1;
        foreach ($trendRows as $trendRow) {
            $maxTrend = max($maxTrend, (int) $trendRow['responded']);
        }

        $myResponses = [];
        $completeness = 0;
        $missingFields = [];
        $surveyDone = false;
        if (!$staff && !$mustChange && $profile) {
            $statement = $pdo->prepare(
                'SELECT survey_year, k12_exit, institution_or_company, course_or_job_title,
                        is_strand_aligned, notes, updated_at
                 FROM tracer_responses WHERE alumni_id = ? ORDER BY survey_year DESC LIMIT 12'
            );
            $statement->execute([(int) $user['id']]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $myResponses[(int) $row['survey_year']] = $row;
            }
            $surveyDone = isset($myResponses[$currentYear]);
            $completion = alumniProfileCompletion($profile);
            $missingFields = $completion['missing_fields'];
            $requiredMissingFields = $missingFields;
            $completeness = $completion['percentage'];
            $profileProgressMessage = $missingFields
                ? 'Missing or invalid required fields: ' . implode(', ', $missingFields)
                : '';
        }
        $formResponse = $myResponses[$currentYear] ?? null;
        $directoryState = $profile
            ? ($profile['is_public'] ? ($profile['directory_approved'] ? 'approved' : 'awaiting') : 'private')
            : 'private';

        $sortLink = static function (string $key, string $label) use ($sort, $order): string {
            $nextOrder = ($sort === $key && $order === 'asc') ? 'desc' : 'asc';
            $arrow = $sort === $key ? ($order === 'asc' ? ' ↑' : ' ↓') : '';
            return '<a class="sort-link" href="' . h(pageUrl(['sort' => $key, 'order' => $nextOrder, 'page' => null])) . '">' . h($label) . $arrow . '</a>';
        };
        $renderPager = static function () use ($pageNumber, $totalPages, $registryTotal, $perPage): void {
            if ($registryTotal === 0) {
                return;
            }
            $from = (($pageNumber - 1) * $perPage) + 1;
            $to = min($registryTotal, $pageNumber * $perPage);
            echo '<nav class="pager" aria-label="Pagination"><span class="muted">Showing ' . $from . '–' . $to . ' of ' . number_format($registryTotal) . '</span><span class="pager-links">';
            if ($pageNumber > 1) {
                echo '<a class="button button-outline" href="' . h(pageUrl(['page' => $pageNumber - 1])) . '">← Previous</a>';
            }
            echo '<span class="pager-current">Page ' . $pageNumber . ' of ' . $totalPages . '</span>';
            if ($pageNumber < $totalPages) {
                echo '<a class="button button-outline" href="' . h(pageUrl(['page' => $pageNumber + 1])) . '">Next →</a>';
            }
            echo '</span></nav>';
        };
        $renderBulletin = static function (array $items, bool $allowDelete) use ($categoryLabels, $token, $user, $isAdmin, $staff): void {
            foreach ($items as $opportunity):
                $posted = strtotime((string) $opportunity['created_at']);
                $isNew = $posted !== false && $posted > time() - 7 * 86400;
        ?>
                <article class="opportunity-card" data-category="<?= h($opportunity['category']) ?>" data-search="<?= h(strtolower($opportunity['title'] . ' ' . $opportunity['description'])) ?>">
                    <div class="opportunity-top">
                        <span class="opportunity-category cat-<?= h($opportunity['category']) ?>"><?= h($categoryLabels[$opportunity['category']] ?? $opportunity['category']) ?></span>
                        <?php if ($isNew): ?><span class="badge badge-new">New</span><?php endif; ?>
                    </div>
                    <h3><?= h($opportunity['title']) ?></h3>
                    <p><?= nl2br(h($opportunity['description'])) ?></p>
                    <small>Posted by <?= h($opportunity['poster_name']) ?> · <?= h(date('M j, Y', $posted ?: time())) ?></small>
                    <?php if ($allowDelete && $staff && ($isAdmin || (int) $opportunity['posted_by'] === (int) $user['id'])): ?>
                        <form method="post" data-confirm="Remove this bulletin post?">
                            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                            <input type="hidden" name="action" value="delete_opportunity">
                            <input type="hidden" name="opp_id" value="<?= (int) $opportunity['opp_id'] ?>">
                            <button class="button button-outline button-danger" type="submit">Remove</button>
                        </form>
                    <?php endif; ?>
                </article>
        <?php
            endforeach;
        };
        $directoryBadge = static function (array $row): string {
            if (!(int) $row['is_public']) {
                return '<span class="badge badge-muted">Private</span>';
            }
            return (int) $row['directory_approved']
                ? '<span class="badge badge-ok">Approved</span>'
                : '<span class="badge badge-warn">Awaiting</span>';
        };
    ?>
        <section class="welcome-row">
            <div>
                <span class="eyebrow"><?= h(strtoupper($user['role'])) ?> PORTAL</span>
                <h1><span data-time-greeting><?= h($greeting) ?></span>, <?= h($firstName) ?>.</h1>
                <p class="muted"><?= $staff ? 'Monitor graduate outcomes, follow up on missing responses, and share opportunities.' : 'Keep your details current and share your latest step.' ?></p>
            </div>
            <div class="date-chip"><?= date('l, F j, Y') ?></div>
        </section>

        <?php if ($error): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>

        <?php if ($mustChange): ?>
            <section class="content-card password-reset-card">
                <span class="eyebrow">ACCOUNT SETUP</span>
                <h2>Set your own password</h2>
                <p class="muted">This account has a temporary password. Change it before continuing.</p>
                <form method="post" class="stack-form narrow-form">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="change_password">
                    <label>Temporary password<input name="current_password" type="password" autocomplete="current-password" required></label>
                    <label>New password <small>At least 12 characters</small><input name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" data-strength required></label>
                    <label>Confirm new password<input name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
                    <button class="button button-primary" type="submit">Set password</button>
                </form>
            </section>
        <?php elseif ($staff): ?>
            <div class="toolbar-row">
                <nav class="subnav" role="tablist" aria-label="Dashboard sections" data-views data-initial-view="<?= $registryRequested ? 'registry' : '' ?>">
                    <button type="button" class="subnav-tab" role="tab" data-view="overview">Overview</button>
                    <button type="button" class="subnav-tab" role="tab" data-view="reports">Reports</button>
                    <button type="button" class="subnav-tab" role="tab" data-view="registry">Registry <span class="count-pill"><?= number_format($counts['alumni']) ?></span></button>
                    <button type="button" class="subnav-tab" role="tab" data-view="followup">Follow-up <?php if ($notResponded > 0): ?><span class="count-pill pill-warn"><?= number_format($notResponded) ?></span><?php endif; ?></button>
                    <button type="button" class="subnav-tab" role="tab" data-view="bulletin">Bulletin <span class="count-pill"><?= count($opportunities) ?></span></button>
                    <?php if ($isAdmin): ?><button type="button" class="subnav-tab" role="tab" data-view="admin">Admin tools <?php if ($pendingApprovals > 0): ?><span class="count-pill pill-warn"><?= $pendingApprovals ?></span><?php endif; ?></button><?php endif; ?>
                    <button type="button" class="subnav-tab" role="tab" data-view="account">Account</button>
                </nav>
                <form method="get" class="year-filter year-inline">
                    <label for="year-filter">Survey year</label>
                    <select id="year-filter" name="year" data-auto-submit>
                        <?php foreach ($availableYears as $year): ?><option value="<?= (int) $year ?>" <?= (int) $selectedYear === (int) $year ? 'selected' : '' ?>><?= (int) $year ?></option><?php endforeach; ?>
                    </select>
                </form>
            </div>

            <!-- OVERVIEW -->
            <div data-view-panel="overview">
                <?php if ($pendingApprovals > 0 && $isAdmin || $notResponded > 0): ?>
                    <section class="action-strip">
                        <strong>Needs attention</strong>
                        <?php if ($notResponded > 0): ?><button type="button" class="chip-action" data-view-link="followup"><?= number_format($notResponded) ?> alumni have not responded for <?= (int) $selectedYear ?> →</button><?php endif; ?>
                        <?php if ($isAdmin && $pendingApprovals > 0): ?><button type="button" class="chip-action" data-view-link="admin"><?= $pendingApprovals ?> directory request(s) awaiting approval →</button><?php endif; ?>
                    </section>
                <?php endif; ?>
                <section class="stats-grid">
                    <article class="stat-card"><span class="stat-icon">01</span><span class="stat-label">Alumni registry</span><strong><?= number_format($counts['alumni']) ?></strong><small>JHS completers and SHS graduates</small></article>
                    <article class="stat-card"><span class="stat-icon icon-gold">02</span><span class="stat-label">Responses · <?= (int) $selectedYear ?></span><strong><?= number_format($counts['responses']) ?></strong><div class="meter" aria-hidden="true"><span style="width: <?= (int) $counts['response_rate'] ?>%"></span></div><small><?= $counts['response_rate'] ?>% response rate</small></article>
                    <article class="stat-card"><span class="stat-icon icon-green">03</span><span class="stat-label">Strand aligned</span><strong><?= $counts['aligned'] ?>%</strong><small>Of submitted tracer responses</small></article>
                    <article class="stat-card"><span class="stat-icon icon-purple">04</span><span class="stat-label">Directory requests</span><strong><?= number_format($pendingApprovals) ?></strong><small><?= $pendingApprovals === 1 ? 'Profile' : 'Profiles' ?> awaiting approval</small></article>
                </section>

                <section class="two-col">
                    <article class="content-card report-card" id="analytics">
                        <div class="section-heading"><div><span class="eyebrow">K–12 FOUR EXITS</span><h2>Outcomes · <?= (int) $selectedYear ?></h2></div><span class="muted"><?= number_format($totalExitResponses) ?> classified</span></div>
                        <svg class="exit-chart" viewBox="0 0 760 270" role="img" aria-labelledby="exit-chart-title exit-chart-description">
                            <title id="exit-chart-title">Graduate outcomes by K–12 exit</title>
                            <desc id="exit-chart-description">Number of tracer responses for each exit category in <?= (int) $selectedYear ?>.</desc>
                            <?php $chartY = 38; $barIndex = 0; foreach ($exitOptions as $exitKey => $exitLabel):
                                $barWidth = (int) round($exitCounts[$exitKey] * 400 / $maxExitCount);
                                $share = $totalExitResponses > 0 ? (int) round($exitCounts[$exitKey] * 100 / $totalExitResponses) : 0;
                            ?>
                                <g>
                                    <text class="chart-label" x="8" y="<?= $chartY + 18 ?>"><?= h($exitLabel) ?></text>
                                    <rect class="chart-track" x="272" y="<?= $chartY ?>" width="400" height="25" rx="6"></rect>
                                    <rect class="chart-bar bar-<?= $barIndex ?>" x="272" y="<?= $chartY ?>" width="<?= $barWidth ?>" height="25" rx="6"></rect>
                                    <text class="chart-value" x="684" y="<?= $chartY + 18 ?>"><?= number_format($exitCounts[$exitKey]) ?> · <?= $share ?>%</text>
                                </g>
                            <?php $chartY += 45; $barIndex++; endforeach; ?>
                        </svg>
                    </article>
                    <article class="content-card">
                        <div class="section-heading"><div><span class="eyebrow">LATEST ACTIVITY</span><h2>Recent responses</h2></div></div>
                        <?php if ($recentResponses): ?>
                            <ul class="activity-list">
                                <?php foreach ($recentResponses as $row): ?>
                                    <li>
                                        <span class="avatar"><?= h(strtoupper(substr((string) $row['full_name'], 0, 1))) ?></span>
                                        <div><strong><?= h($row['full_name']) ?></strong><small><?= h($exitOptions[$row['k12_exit']] ?? 'Unclassified') ?><?= $row['institution_or_company'] ? ' · ' . h($row['institution_or_company']) : '' ?></small></div>
                                        <time><?= h(date('M j', strtotime((string) $row['updated_at']))) ?></time>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?><p class="empty">No responses for <?= (int) $selectedYear ?> yet.</p><?php endif; ?>
                    </article>
                </section>

                <?php if (count($trendRows) > 1): ?>
                    <section class="content-card">
                        <div class="section-heading"><div><span class="eyebrow">YEAR OVER YEAR</span><h2>Responses by survey year</h2></div></div>
                        <div class="trend-bars">
                            <?php foreach ($trendRows as $trendRow): $height = (int) round((int) $trendRow['responded'] * 100 / $maxTrend); ?>
                                <div class="trend-col <?= (int) $trendRow['survey_year'] === (int) $selectedYear ? 'is-selected' : '' ?>">
                                    <span class="trend-value"><?= (int) $trendRow['responded'] ?></span>
                                    <span class="trend-bar" style="height: <?= max(4, $height) ?>%"></span>
                                    <span class="trend-year"><?= (int) $trendRow['survey_year'] ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endif; ?>
            </div>

            <!-- REPORTS -->
            <div data-view-panel="reports" class="view-panel-print">
                <div class="report-actions report-bar">
                    <a class="button button-outline" href="?export=tracer&amp;year=<?= (int) $selectedYear ?>">Export responses CSV</a>
                    <button class="button button-outline" type="button" data-print>Print report</button>
                </div>
                <section class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">FOLLOW-UP COVERAGE</span><h2>Response rates by batch and strand</h2></div><input class="table-filter" type="search" placeholder="Filter table…" aria-label="Filter response rates" data-table-filter="#rate-table"></div>
                    <div class="table-wrap">
                        <table id="rate-table"><thead><tr><th>Batch</th><th>Exit level</th><th>SHS strand</th><th>Alumni</th><th>Responded</th><th>Rate</th></tr></thead><tbody>
                            <?php foreach ($rateRows as $row): $rate = (int) $row['cohort_count'] > 0 ? (int) round((int) $row['respondent_count'] * 100 / (int) $row['cohort_count']) : 0; ?>
                                <tr><td><?= h($row['batch_year'] ?: 'Not set') ?></td><td><?= $row['exit_level'] === 'JHS_Completer' ? 'JHS completer' : 'SHS graduate' ?></td><td><?= h($row['shs_strand']) ?></td><td><?= (int) $row['cohort_count'] ?></td><td><?= (int) $row['respondent_count'] ?></td><td><div class="rate-cell"><div class="meter"><span style="width: <?= $rate ?>%"></span></div><span class="status"><?= $rate ?>%</span></div></td></tr>
                            <?php endforeach; ?>
                            <?php if (!$rateRows): ?><tr><td colspan="6" class="empty">Add batch and strand details to alumni profiles to see cohort response rates.</td></tr><?php endif; ?>
                        </tbody></table>
                    </div>
                </section>

                <section class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">STRAND ALIGNMENT</span><h2>Outcomes by SHS strand</h2></div></div>
                    <div class="table-wrap">
                        <table><thead><tr><th>SHS strand</th><th>Responses</th><th>Strand-aligned</th><th>Alignment rate</th></tr></thead><tbody>
                            <?php foreach ($alignmentRows as $row): $alignmentRate = (int) $row['response_count'] > 0 ? (int) round((int) $row['aligned_count'] * 100 / (int) $row['response_count']) : 0; ?>
                                <tr><td><?= h($row['shs_strand']) ?></td><td><?= (int) $row['response_count'] ?></td><td><?= (int) $row['aligned_count'] ?></td><td><div class="rate-cell"><div class="meter"><span style="width: <?= $alignmentRate ?>%"></span></div><span class="status"><?= $alignmentRate ?>%</span></div></td></tr>
                            <?php endforeach; ?>
                            <?php if (!$alignmentRows): ?><tr><td colspan="4" class="empty">Strand analytics will appear when tracer responses are submitted.</td></tr><?php endif; ?>
                        </tbody></table>
                    </div>
                </section>

                <section class="content-card report-table">
                    <div class="section-heading"><div><span class="eyebrow">SGC / DIVISION REPORT</span><h2>Exit summary by batch and strand</h2></div><span class="muted">Printable report for <?= (int) $selectedYear ?></span></div>
                    <div class="table-wrap">
                        <table><thead><tr><th>Batch year</th><th>SHS strand</th><th>K–12 exit</th><th>Graduates</th></tr></thead><tbody>
                            <?php foreach ($summaryRows as $row): ?><tr><td><?= h($row['batch_year'] ?: 'Not set') ?></td><td><?= h($row['shs_strand'] ?: 'Not specified') ?></td><td><?= h($exitOptions[$row['k12_exit']] ?? 'Legacy / unclassified') ?></td><td><?= (int) $row['graduate_count'] ?></td></tr><?php endforeach; ?>
                            <?php if (!$summaryRows): ?><tr><td colspan="4" class="empty">No classified exits to report for this year yet.</td></tr><?php endif; ?>
                        </tbody></table>
                    </div>
                    <p class="print-caption">JHS Completer &amp; SHS Graduate Alumni Tracking System · Generated <?= date('F j, Y') ?></p>
                </section>
            </div>

            <!-- REGISTRY -->
            <div data-view-panel="registry" class="no-print">
                <section class="content-card">
                    <div class="section-heading">
                        <div><span class="eyebrow">GRADUATE RECORDS</span><h2>Alumni registry<?= $isAdmin ? ' and moderation' : '' ?></h2></div>
                        <a class="button button-outline" href="?export=registry&amp;year=<?= (int) $selectedYear ?>">Export registry CSV</a>
                    </div>
                    <form class="filter-bar" method="get">
                        <input type="hidden" name="year" value="<?= (int) $selectedYear ?>">
                        <input name="q" value="<?= h($search) ?>" placeholder="Search name, email, LRN, school, city…" aria-label="Search alumni" data-search-input>
                        <select name="batch" aria-label="Batch year"><option value="">All batches</option><?php foreach ($batchOptions as $batch): ?><option value="<?= $batch ?>" <?= $filterBatch === $batch ? 'selected' : '' ?>><?= $batch ?></option><?php endforeach; ?></select>
                        <select name="level" aria-label="Exit level"><option value="">All levels</option><option value="SHS_Graduate" <?= $filterLevel === 'SHS_Graduate' ? 'selected' : '' ?>>SHS graduate</option><option value="JHS_Completer" <?= $filterLevel === 'JHS_Completer' ? 'selected' : '' ?>>JHS completer</option></select>
                        <select name="response" aria-label="Tracer status"><option value="">Any tracer status</option><option value="responded" <?= $filterResponse === 'responded' ? 'selected' : '' ?>>Responded <?= (int) $selectedYear ?></option><option value="pending" <?= $filterResponse === 'pending' ? 'selected' : '' ?>>Not responded <?= (int) $selectedYear ?></option></select>
                        <select name="dir" aria-label="Directory status"><option value="">Any directory status</option><option value="approved" <?= $filterDirectory === 'approved' ? 'selected' : '' ?>>Approved</option><option value="awaiting" <?= $filterDirectory === 'awaiting' ? 'selected' : '' ?>>Awaiting approval</option><option value="private" <?= $filterDirectory === 'private' ? 'selected' : '' ?>>Private</option></select>
                        <button class="button button-primary" type="submit">Apply</button>
                        <?php if ($filtersActive || $search !== ''): ?><a class="button button-outline" href="?year=<?= (int) $selectedYear ?>">Reset</a><?php endif; ?>
                    </form>
                    <?php if ($resetResult): ?>
                        <div class="notice success reveal-box">
                            <strong>Temporary password for <?= h($resetResult['name']) ?> (<?= h($resetResult['email']) ?>):</strong>
                            <code><?= h($resetResult['temporary_password']) ?></code>
                            <button class="button button-outline" type="button" data-copy="<?= h($resetResult['temporary_password']) ?>">Copy</button>
                            <small>Shown once. Share it privately — the alumnus must set a new password at next sign-in.</small>
                        </div>
                    <?php endif; ?>
                    <div class="table-wrap">
                        <table class="registry-table"><thead><tr>
                            <th><?= $sortLink('name', 'Graduate') ?></th><th>LRN / contact</th><th><?= $sortLink('batch', 'Batch') ?> / <?= $sortLink('level', 'level') ?></th><th><?= $sortLink('strand', 'Strand') ?></th><th>Tracer <?= (int) $selectedYear ?></th><th>Directory</th><?php if ($isAdmin): ?><th>Actions</th><?php endif; ?>
                        </tr></thead><tbody>
                            <?php foreach ($directory as $graduate): ?>
                                <tr>
                                    <td><div class="person-cell"><span class="avatar"><?= h(strtoupper(substr((string) $graduate['full_name'], 0, 1))) ?></span><span class="person-meta"><strong><?= h($graduate['full_name']) ?></strong><small><?= h($graduate['email']) ?></small></span></div></td>
                                    <td><?= h($graduate['lrn'] ?: 'LRN not set') ?><small><?= h($graduate['contact_no'] ?: 'No contact number') ?></small></td>
                                    <td><?= h($graduate['batch_year'] ?: '—') ?><small><?= $graduate['exit_level'] === 'JHS_Completer' ? 'JHS completer' : 'SHS graduate' ?></small></td>
                                    <td><?= h($graduate['shs_strand'] ?: '—') ?></td>
                                    <td><?= (int) $graduate['has_response'] > 0 ? '<span class="badge badge-ok">Responded</span>' : '<span class="badge badge-warn">Pending</span>' ?></td>
                                    <td><?= $directoryBadge($graduate) ?></td>
                                    <?php if ($isAdmin): ?>
                                        <td class="actions-cell">
                                            <?php if ($graduate['is_public']): ?>
                                                <form method="post" class="inline-form">
                                                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                                                    <input type="hidden" name="action" value="moderate_visibility">
                                                    <input type="hidden" name="alumni_id" value="<?= (int) $graduate['id'] ?>">
                                                    <input type="hidden" name="approved" value="<?= $graduate['directory_approved'] ? '0' : '1' ?>">
                                                    <button class="button button-outline" type="submit"><?= $graduate['directory_approved'] ? 'Unpublish' : 'Approve' ?></button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="post" class="inline-form" data-confirm="Generate a new temporary password for <?= h($graduate['full_name']) ?>? Their current password will stop working.">
                                                <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                                                <input type="hidden" name="action" value="reset_alumni_password">
                                                <input type="hidden" name="alumni_id" value="<?= (int) $graduate['id'] ?>">
                                                <button class="button button-outline" type="submit">Reset password</button>
                                            </form>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$directory): ?><tr><td colspan="<?= $isAdmin ? 7 : 6 ?>" class="empty">No alumni records match these filters.</td></tr><?php endif; ?>
                        </tbody></table>
                    </div>
                    <?php $renderPager(); ?>
                </section>
            </div>

            <!-- FOLLOW-UP -->
            <div data-view-panel="followup" class="no-print">
                <section class="two-col">
                    <article class="content-card">
                        <div class="section-heading"><div><span class="eyebrow">COVERAGE GAPS</span><h2>Lowest response cohorts</h2></div></div>
                        <?php if ($lowCohorts): ?>
                            <ul class="cohort-list">
                                <?php foreach ($lowCohorts as $row): $rate = (int) round((int) $row['respondent_count'] * 100 / max(1, (int) $row['cohort_count'])); ?>
                                    <li>
                                        <div><strong>Batch <?= h($row['batch_year'] ?: 'Not set') ?></strong><small><?= $row['exit_level'] === 'JHS_Completer' ? 'JHS completer' : h($row['shs_strand']) ?> · <?= (int) $row['respondent_count'] ?> of <?= (int) $row['cohort_count'] ?></small></div>
                                        <div class="rate-cell"><div class="meter"><span style="width: <?= $rate ?>%"></span></div><span class="status"><?= $rate ?>%</span></div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?><p class="empty">Cohort coverage appears once alumni are registered.</p><?php endif; ?>
                    </article>
                    <article class="content-card follow-summary">
                        <span class="eyebrow">FOLLOW-UP QUEUE · <?= (int) $selectedYear ?></span>
                        <strong class="big-number"><?= number_format($notResponded) ?></strong>
                        <p class="muted">alumni have not submitted a tracer response yet. Export the list, or copy their emails to send a reminder from your school mailbox.</p>
                        <div class="report-actions">
                            <a class="button button-primary" href="?export=nonrespondents&amp;year=<?= (int) $selectedYear ?>">Export list (CSV)</a>
                            <?php if ($nonRespondents): ?><button type="button" class="button button-outline" data-copy-emails="#followup-table">Copy all emails</button><?php endif; ?>
                        </div>
                    </article>
                </section>
                <section class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">NOT YET RESPONDED</span><h2>Alumni to follow up<?= count($nonRespondents) >= 200 ? ' (first 200)' : '' ?></h2></div><input class="table-filter" type="search" placeholder="Filter by name, batch, strand…" aria-label="Filter follow-up list" data-table-filter="#followup-table"></div>
                    <div class="table-wrap">
                        <table id="followup-table"><thead><tr><th>Graduate</th><th>Batch / level</th><th>Strand</th><th>Contact</th></tr></thead><tbody>
                            <?php foreach ($nonRespondents as $row): ?>
                                <tr>
                                    <td><div class="person-cell"><span class="avatar"><?= h(strtoupper(substr((string) $row['full_name'], 0, 1))) ?></span><span class="person-meta"><strong><?= h($row['full_name']) ?></strong><small data-email><?= h($row['email']) ?></small></span></div></td>
                                    <td><?= h($row['batch_year'] ?: '—') ?><small><?= $row['exit_level'] === 'JHS_Completer' ? 'JHS completer' : 'SHS graduate' ?></small></td>
                                    <td><?= h($row['shs_strand'] ?: '—') ?></td>
                                    <td><?= h($row['contact_no'] ?: 'No contact number') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$nonRespondents): ?><tr><td colspan="4" class="empty">Everyone has responded for <?= (int) $selectedYear ?>. 🎉</td></tr><?php endif; ?>
                        </tbody></table>
                    </div>
                </section>
            </div>

            <!-- BULLETIN -->
            <div data-view-panel="bulletin" class="no-print">
                <section class="content-card opportunities-section">
                    <div class="section-heading"><div><span class="eyebrow">SCHOOL BULLETIN</span><h2>Scholarships, jobs &amp; reunions</h2></div></div>
                    <details class="compose-box" <?= $opportunities ? '' : 'open' ?>>
                        <summary>＋ Publish a new bulletin</summary>
                        <form method="post" class="opportunity-form">
                            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                            <input type="hidden" name="action" value="post_opportunity">
                            <label>Title<input name="title" maxlength="180" required></label>
                            <label>Category<select name="category" required><option value="Scholarship">Scholarship</option><option value="Job_Opening">Job opening</option><option value="Reunion">Reunion</option></select></label>
                            <label class="wide">Details<textarea name="description" rows="3" maxlength="2000" required></textarea></label>
                            <div class="wide"><button class="button button-primary" type="submit">Publish bulletin</button></div>
                        </form>
                    </details>
                    <div class="filter-chips" data-chip-group>
                        <button type="button" class="chip active" data-chip="">All</button>
                        <button type="button" class="chip" data-chip="Scholarship">Scholarships</button>
                        <button type="button" class="chip" data-chip="Job_Opening">Jobs</button>
                        <button type="button" class="chip" data-chip="Reunion">Reunions</button>
                        <input class="table-filter" type="search" placeholder="Search bulletin…" aria-label="Search bulletin" data-card-filter>
                    </div>
                    <div class="opportunity-grid" data-card-list>
                        <?php $renderBulletin($opportunities, true); ?>
                        <?php if (!$opportunities): ?><p class="empty">There are no current bulletin posts.</p><?php endif; ?>
                    </div>
                    <p class="empty hidden" data-card-empty>No bulletin posts match your filter.</p>
                </section>
            </div>

            <?php if ($isAdmin): ?>
            <!-- ADMIN -->
            <div data-view-panel="admin" class="no-print">
                <section class="content-card">
                    <div class="section-heading">
                        <div><span class="eyebrow">DIRECTORY MODERATION</span><h2>Pending approvals</h2></div>
                        <?php if ($pendingProfiles): ?>
                            <form method="post" data-confirm="Approve all eligible directory requests? Incomplete profiles will remain pending.">
                                <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                                <input type="hidden" name="action" value="approve_all_pending">
                                <button class="button button-primary" type="submit">Approve all eligible</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <p class="muted">Only opted-in alumni with complete required profile information can be approved. Incomplete requests stay pending until their profile is updated.</p>
                    <?php if ($pendingProfiles): ?>
                        <div class="table-wrap"><table><thead><tr><th>Graduate</th><th>Batch / level</th><th>School</th><th>Strand</th><th>City</th><th>Action</th></tr></thead><tbody>
                            <?php foreach ($pendingProfiles as $row): ?>
                                <tr>
                                    <td><div class="person-cell"><span class="avatar"><?= h(strtoupper(substr((string) $row['full_name'], 0, 1))) ?></span><strong><?= h($row['full_name']) ?></strong></div></td>
                                    <td><?= h($row['batch_year'] ?: '—') ?><small><?= $row['exit_level'] === 'JHS_Completer' ? 'JHS completer' : 'SHS graduate' ?></small></td>
                                    <td><?= h($row['school'] ?: '—') ?></td><td><?= h($row['shs_strand'] ?: '—') ?></td><td><?= h($row['city'] ?: '—') ?></td>
                                    <td>
                                        <form method="post" class="inline-form">
                                            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                                            <input type="hidden" name="action" value="moderate_visibility">
                                            <input type="hidden" name="alumni_id" value="<?= (int) $row['id'] ?>">
                                            <input type="hidden" name="approved" value="1">
                                            <button class="button button-outline" type="submit">Approve</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody></table></div>
                    <?php else: ?><p class="empty">No directory requests are waiting for approval.</p><?php endif; ?>
                </section>

                <section class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">ADMIN TOOL</span><h2>Batch-import graduating rosters</h2></div><a class="button button-outline" href="?download=roster-template">Download CSV template</a></div>
                    <p class="muted">CSV headers: <code>lrn,full_name,email,batch_year,exit_level,shs_strand,contact_no</code>. Use a 12-digit LRN and exit_level <code>JHS_Completer</code> or <code>SHS_Graduate</code>. Maximum 1,000 rows and 2 MB.</p>
                    <form method="post" enctype="multipart/form-data" class="upload-form">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="import_roster">
                        <label>Roster CSV<input type="file" name="roster_csv" accept=".csv,text/csv" required></label>
                        <button class="button button-primary" type="submit">Import roster</button>
                    </form>
                    <?php if (is_array($importResult)): ?>
                        <div class="import-result">
                            <p class="notice <?= $importResult['errors'] ? 'error' : 'success' ?>">Created <?= (int) $importResult['created'] ?> accounts; updated <?= (int) $importResult['updated'] ?> existing alumni profiles.</p>
                            <?php if ($importResult['credentials']): ?>
                                <h3>Temporary credentials — copy and distribute privately</h3>
                                <p class="muted">These are shown once and are not stored in the database. Alumni must set a new password at first sign-in.</p>
                                <div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>LRN</th><th>Temporary password</th></tr></thead><tbody>
                                    <?php foreach ($importResult['credentials'] as $credential): ?><tr><td><?= h($credential['name']) ?></td><td><?= h($credential['email']) ?></td><td><?= h($credential['lrn']) ?></td><td><code><?= h($credential['temporary_password']) ?></code></td></tr><?php endforeach; ?>
                                </tbody></table></div>
                            <?php endif; ?>
                            <?php if ($importResult['errors']): ?><h3>Rows not imported</h3><ul class="import-errors"><?php foreach ($importResult['errors'] as $importError): ?><li><?= h($importError) ?></li><?php endforeach; ?></ul><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">STAFF ACCESS</span><h2>Create guidance account</h2></div></div>
                    <form method="post" class="form-grid">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="create_guidance">
                        <label>Full name<input name="full_name" maxlength="150" required></label>
                        <label>Email address<input name="email" type="email" maxlength="190" required></label>
                        <label class="wide">Temporary password <small>At least 12 characters</small><input name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" data-strength required></label>
                        <div class="wide"><button class="button button-primary" type="submit">Create guidance account</button></div>
                    </form>
                </section>
            </div>
            <?php endif; ?>

            <!-- ACCOUNT -->
            <div data-view-panel="account" class="no-print">
                <section class="content-card account-settings-card">
                    <div class="section-heading"><div><span class="eyebrow">ACCOUNT SECURITY</span><h2>Change password</h2></div></div>
                    <form method="post" class="stack-form narrow-form">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="change_password">
                        <label>Current password<input name="current_password" type="password" autocomplete="current-password" required></label>
                        <label>New password <small>At least 12 characters</small><input name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" data-strength required></label>
                        <label>Confirm new password<input name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
                        <button class="button button-primary" type="submit">Change password</button>
                    </form>
                </section>
            </div>

        <?php else: ?>
            <nav class="subnav" role="tablist" aria-label="Portal sections" data-views data-initial-view="<?= isset($_GET['q']) || isset($_GET['page']) ? 'directory' : '' ?>">
                <button type="button" class="subnav-tab" role="tab" data-view="home">Home</button>
                <button type="button" class="subnav-tab" role="tab" data-view="profile">My profile <?php if ($completeness < 100): ?><span class="count-pill pill-warn"><?= $completeness ?>%</span><?php endif; ?></button>
                <button type="button" class="subnav-tab" role="tab" data-view="tracer">Annual check-in <?php if (!$surveyDone): ?><span class="count-pill pill-warn">Due</span><?php endif; ?></button>
                <button type="button" class="subnav-tab" role="tab" data-view="bulletin">Opportunities <span class="count-pill"><?= count($opportunities) ?></span></button>
                <button type="button" class="subnav-tab" role="tab" data-view="directory">Alumni directory</button>
                <button type="button" class="subnav-tab" role="tab" data-view="account">Account</button>
            </nav>

            <!-- HOME -->
            <div data-view-panel="home">
                <section class="content-card checklist-card">
                    <div class="section-heading"><div><span class="eyebrow">YOUR CHECKLIST</span><h2>Get the most from the tracker</h2></div></div>
                    <ol class="checklist">
                        <li class="<?= $completeness === 100 ? 'done' : '' ?>">
                            <span class="check-mark"><?= $completeness === 100 ? '✓' : '1' ?></span>
                            <div><strong>Profile information</strong><small><?= $completeness === 100 ? 'All profile details are filled in.' : h($profileProgressMessage) ?></small><div class="meter"><span style="width: <?= $completeness ?>%"></span></div></div>
                            <button type="button" class="button button-outline" data-view-link="profile"><?= $requiredMissingFields ? 'Fix required info' : ($completeness === 100 ? 'Review' : 'Add details') ?></button>
                        </li>
                        <li class="<?= $surveyDone ? 'done' : '' ?>">
                            <span class="check-mark"><?= $surveyDone ? '✓' : '2' ?></span>
                            <div><strong>Submit your <?= $currentYear ?> annual check-in</strong><small><?= $surveyDone ? 'Submitted — you can update it any time this year.' : 'Takes about a minute. Tell the school what you are doing now.' ?></small></div>
                            <button type="button" class="button <?= $surveyDone ? 'button-outline' : 'button-primary' ?>" data-view-link="tracer"><?= $surveyDone ? 'Update' : 'Start' ?></button>
                        </li>
                        <li class="<?= $directoryState === 'approved' ? 'done' : '' ?>">
                            <span class="check-mark"><?= $directoryState === 'approved' ? '✓' : '3' ?></span>
                            <div><strong>Join the alumni directory <small class="optional">(optional)</small></strong><small><?= $directoryState === 'approved' ? 'Your profile is visible to other alumni.' : ($directoryState === 'awaiting' ? 'Your request is awaiting admin approval.' : 'Opt in from your profile to reconnect with batchmates.') ?></small></div>
                            <button type="button" class="button button-outline" data-view-link="profile">Manage</button>
                        </li>
                    </ol>
                </section>

                <section class="two-col">
                    <article class="content-card">
                        <div class="section-heading"><div><span class="eyebrow">LATEST RESPONSE</span><h2>Where you are now</h2></div></div>
                        <?php $latest = $myResponses ? reset($myResponses) : null; ?>
                        <?php if ($latest): ?>
                            <dl class="detail-list">
                                <div><dt>Survey year</dt><dd><?= (int) $latest['survey_year'] ?></dd></div>
                                <div><dt>Current outcome</dt><dd><?= h($exitOptions[$latest['k12_exit']] ?? 'Unclassified') ?></dd></div>
                                <?php if ($latest['institution_or_company']): ?><div><dt>Institution / company</dt><dd><?= h($latest['institution_or_company']) ?></dd></div><?php endif; ?>
                                <?php if ($latest['course_or_job_title']): ?><div><dt>Course / position</dt><dd><?= h($latest['course_or_job_title']) ?></dd></div><?php endif; ?>
                                <div><dt>Related to strand</dt><dd><?= $latest['is_strand_aligned'] ? 'Yes' : 'No' ?></dd></div>
                                <div><dt>Last updated</dt><dd><?= h(date('M j, Y', strtotime((string) $latest['updated_at']))) ?></dd></div>
                            </dl>
                        <?php else: ?><p class="empty">You have not submitted a tracer response yet.</p><?php endif; ?>
                    </article>
                    <article class="content-card">
                        <div class="section-heading"><div><span class="eyebrow">WHAT'S NEW</span><h2>Latest bulletin</h2></div><button type="button" class="button button-outline" data-view-link="bulletin">View all</button></div>
                        <div class="opportunity-grid single-col">
                            <?php $renderBulletin(array_slice($opportunities, 0, 3), false); ?>
                            <?php if (!$opportunities): ?><p class="empty">There are no current bulletin posts.</p><?php endif; ?>
                        </div>
                    </article>
                </section>
            </div>

            <!-- PROFILE -->
            <div data-view-panel="profile">
                <article class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">YOUR DETAILS</span><h2>Graduate profile</h2></div><span class="profile-state"><?= $directoryState === 'approved' ? 'Public in directory' : ($directoryState === 'awaiting' ? 'Awaiting approval' : 'Private profile') ?></span></div>
                    <div class="completeness"><div class="meter"><span style="width: <?= $completeness ?>%"></span></div><small><?= $completeness ?>% complete<?= $profileProgressMessage ? ' · ' . h($profileProgressMessage) : '' ?></small></div>
                    <p class="muted">Required: full name, valid email, 12-digit LRN, batch year, exit level, school, contact number, and city / municipality. SHS graduates must also provide their SHS strand. Current course / training is optional.</p>
                    <form method="post" class="form-grid">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="save_profile">
                        <label>Full name<input name="full_name" maxlength="150" pattern=".*\S.*" title="Enter a name, not only spaces." value="<?= h($user['full_name']) ?>" required></label>
                        <label>Email<input name="email" type="email" maxlength="190" value="<?= h($user['email']) ?>" required></label>
                        <label>12-digit LRN<input name="lrn" inputmode="numeric" pattern="[0-9]{12}" maxlength="12" value="<?= h($profile['lrn']) ?>" required></label>
                        <label>Batch year<input name="batch_year" type="number" min="1950" max="<?= $currentYear + 1 ?>" value="<?= h($profile['batch_year']) ?>" required></label>
                        <label>Exit level<select name="exit_level" required><option value="SHS_Graduate" <?= $profile['exit_level'] === 'SHS_Graduate' ? 'selected' : '' ?>>SHS graduate</option><option value="JHS_Completer" <?= $profile['exit_level'] === 'JHS_Completer' ? 'selected' : '' ?>>JHS completer</option></select></label>
                        <label>School<input name="school" maxlength="150" pattern=".*\S.*" title="Enter a school name, not only spaces." value="<?= h($profile['school']) ?>" required></label>
                        <label data-shs-field>SHS strand <small>Required for SHS graduates</small><input name="shs_strand" maxlength="100" pattern=".*\S.*" title="Enter an SHS strand, not only spaces." value="<?= h($profile['shs_strand']) ?>" placeholder="e.g. STEM, HUMSS" <?= $profile['exit_level'] === 'SHS_Graduate' ? 'required' : '' ?>></label>
                        <label>Contact number<input name="contact_no" type="tel" maxlength="40" pattern=".*\S.*" title="Enter a contact number, not only spaces." value="<?= h($profile['contact_no']) ?>" required></label>
                        <label>City / municipality<input name="city" maxlength="100" pattern=".*\S.*" title="Enter a city or municipality, not only spaces." value="<?= h($profile['city']) ?>" required></label>
                        <label class="wide">Current course / training <small>Optional. JHS completers: enter your current SHS track/strand or training. SHS graduates: enter your college course or training. Leave blank if you are not enrolled; do not enter “N/A.”</small><input name="course_or_training" maxlength="150" value="<?= h($profile['course_or_training']) ?>"></label>
                        <label class="check-label wide"><input type="checkbox" name="is_public" value="1" <?= $profile['is_public'] ? 'checked' : '' ?>> Optional: show my name and graduate details in the alumni directory (admin approval required).</label>
                        <div class="wide form-actions"><button class="button button-primary" type="submit">Save profile <span>→</span></button></div>
                    </form>
                </article>
            </div>

            <!-- TRACER -->
            <div data-view-panel="tracer">
                <section class="alumni-grid">
                    <article class="content-card survey-card">
                        <div class="section-heading"><div><span class="eyebrow">ANNUAL CHECK-IN</span><h2>What are you doing now?</h2></div><span class="survey-icon">↗</span></div>
                        <p class="muted">Choose the option that best describes your current situation. You can submit one response per year and update it later.</p>
                        <form method="post" class="stack-form" data-tracer-form data-can-align="<?= ($profile['exit_level'] === 'SHS_Graduate' && trim((string) $profile['shs_strand']) !== '') ? '1' : '0' ?>" data-responses="<?= h(json_encode($myResponses, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
                            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                            <input type="hidden" name="action" value="save_survey">
                            <label>Survey year<select name="survey_year" data-survey-year><?php for ($year = $currentYear; $year >= $currentYear - 5; $year--): ?><option value="<?= $year ?>" <?= $year === $currentYear ? 'selected' : '' ?>><?= $year ?><?= isset($myResponses[$year]) ? ' · submitted' : '' ?></option><?php endfor; ?></select></label>
                            <label>Current situation<select name="k12_exit" data-exit-select aria-describedby="exit-details-help" required><option value="">Choose the best match</option><?php foreach ($exitOptions as $value => $label): ?><option value="<?= h($value) ?>" <?= ($formResponse['k12_exit'] ?? '') === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select><small id="exit-details-help">For all options except unemployed / seeking work, provide the institution or provider and your course, position, business type, or qualification.</small></label>
                            <div data-exit-fields="Higher_Education Employment Entrepreneurship Middle_Level_Skills">
                                <label><span data-institution-label>University / college</span><input name="institution_or_company" maxlength="255" value="<?= h($formResponse['institution_or_company'] ?? '') ?>" data-exit-required></label>
                                <label><span data-outcome-label>Degree or course</span><input name="course_or_job_title" maxlength="180" value="<?= h($formResponse['course_or_job_title'] ?? '') ?>" data-exit-required></label>
                            </div>
                            <label class="check-label" data-alignment-field><input type="checkbox" name="is_strand_aligned" value="1" <?= !empty($formResponse['is_strand_aligned']) ? 'checked' : '' ?>> Optional: if you have an SHS strand, my current course, work, business, or training is related to it.</label>
                            <label>Additional information <small>Optional</small><textarea name="notes" rows="4" maxlength="1000" placeholder="Anything else you would like the school to know"><?= h($formResponse['notes'] ?? '') ?></textarea></label>
                            <button class="button button-primary full" type="submit">Submit / update annual response <span>→</span></button>
                        </form>
                    </article>
                    <article class="content-card">
                        <div class="section-heading"><div><span class="eyebrow">YOUR HISTORY</span><h2>Past submissions</h2></div></div>
                        <?php if ($myResponses): ?>
                            <ul class="activity-list">
                                <?php foreach ($myResponses as $year => $row): ?>
                                    <li>
                                        <span class="avatar"><?= (int) $year % 100 ?></span>
                                        <div><strong><?= h($exitOptions[$row['k12_exit']] ?? 'Unclassified') ?></strong><small><?= $row['institution_or_company'] ? h($row['institution_or_company']) : 'No details' ?></small></div>
                                        <time><?= (int) $year ?></time>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?><p class="empty">Your submissions will appear here.</p><?php endif; ?>
                    </article>
                </section>
            </div>

            <!-- BULLETIN -->
            <div data-view-panel="bulletin">
                <section class="content-card opportunities-section">
                    <div class="section-heading"><div><span class="eyebrow">SCHOOL BULLETIN</span><h2>Scholarships, jobs &amp; reunions</h2></div></div>
                    <div class="filter-chips" data-chip-group>
                        <button type="button" class="chip active" data-chip="">All</button>
                        <button type="button" class="chip" data-chip="Scholarship">Scholarships</button>
                        <button type="button" class="chip" data-chip="Job_Opening">Jobs</button>
                        <button type="button" class="chip" data-chip="Reunion">Reunions</button>
                        <input class="table-filter" type="search" placeholder="Search bulletin…" aria-label="Search bulletin" data-card-filter>
                    </div>
                    <div class="opportunity-grid" data-card-list>
                        <?php $renderBulletin($opportunities, false); ?>
                        <?php if (!$opportunities): ?><p class="empty">There are no current bulletin posts.</p><?php endif; ?>
                    </div>
                    <p class="empty hidden" data-card-empty>No bulletin posts match your filter.</p>
                </section>
            </div>

            <!-- DIRECTORY -->
            <div data-view-panel="directory">
                <section class="content-card directory-card">
                    <div class="section-heading">
                        <div><span class="eyebrow">YOUR COMMUNITY</span><h2>Approved public directory</h2></div>
                        <form class="search-form" method="get">
                            <input name="q" value="<?= h($search) ?>" placeholder="Search public profiles" aria-label="Search public alumni" data-search-input>
                            <button class="button button-outline" type="submit">Search</button>
                        </form>
                    </div>
                    <div class="directory-grid">
                        <?php foreach ($directory as $graduate): ?>
                            <div class="directory-person">
                                <span class="avatar"><?= h(strtoupper(substr((string) $graduate['full_name'], 0, 1))) ?></span>
                                <div><strong><?= h($graduate['full_name']) ?></strong><span><?= h($graduate['school'] ?: 'Graduate') ?><?= $graduate['batch_year'] ? ' · ' . h((string) $graduate['batch_year']) : '' ?><?= $graduate['shs_strand'] ? ' · ' . h($graduate['shs_strand']) : '' ?></span></div>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!$directory): ?><p class="empty">No approved public profiles match your search.</p><?php endif; ?>
                    </div>
                    <?php $renderPager(); ?>
                </section>
            </div>

            <!-- ACCOUNT -->
            <div data-view-panel="account">
                <section class="content-card account-settings-card">
                    <div class="section-heading"><div><span class="eyebrow">ACCOUNT SECURITY</span><h2>Change password</h2></div></div>
                    <form method="post" class="stack-form narrow-form">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="change_password">
                        <label>Current password<input name="current_password" type="password" autocomplete="current-password" required></label>
                        <label>New password <small>At least 12 characters</small><input name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" data-strength required></label>
                        <label>Confirm new password<input name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
                        <button class="button button-primary" type="submit">Change password</button>
                    </form>
                </section>
            </div>
        <?php endif; ?>
        <footer class="footer">JHS Completer &amp; SHS Graduate Alumni Tracking System <span>·</span> Keep in touch, keep growing.</footer>
    <?php endif; ?>
</main>
<?php if ($flashMessage): ?>
    <div class="toasts" aria-live="polite">
        <div class="toast toast-<?= h($flashMessage['type'] ?? 'success') ?>" role="status">
            <span><?= h($flashMessage['message'] ?? '') ?></span>
            <button type="button" class="toast-close" aria-label="Dismiss">×</button>
        </div>
    </div>
<?php endif; ?>
<script src="app.js"></script>
</body>
</html>
