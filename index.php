<?php
declare(strict_types=1);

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

function csvCell(mixed $value): string
{
    $value = (string) ($value ?? '');

    return preg_match('/^[\t\r\n ]*[=+\-@]/', $value) ? "'" . $value : $value;
}

function isStaff(?array $user): bool
{
    return $user !== null && in_array($user['role'], ['admin', 'guidance'], true);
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
                'strand' => $exitLevel === 'SHS_Graduate' ? ($strand ?: null) : null,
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
             LEFT JOIN alumni_profiles p ON p.user_id = u.id
             WHERE u.email = ? OR p.lrn = ?
             FOR UPDATE'
        );
        $updateUser = $pdo->prepare('UPDATE users SET full_name = ? WHERE id = ?');
        $upsertProfile = $pdo->prepare(
            'INSERT INTO alumni_profiles
                (user_id, lrn, graduation_year, batch_year, exit_level, strand, contact_no, is_public, directory_approved)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0)
             ON DUPLICATE KEY UPDATE lrn = VALUES(lrn), graduation_year = VALUES(graduation_year),
                 batch_year = VALUES(batch_year), exit_level = VALUES(exit_level),
                 strand = VALUES(strand), contact_no = VALUES(contact_no)'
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
                $row['batch_year'],
                $row['exit_level'],
                $row['strand'],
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
unset($_SESSION['flash'], $_SESSION['import_result']);

if ($pdo instanceof PDO && isset($_SESSION['user_id'])) {
    $statement = $pdo->prepare(
        'SELECT u.id, u.full_name, u.email, u.password_hash, u.role, u.must_change_password,
                p.lrn, p.graduation_year, p.batch_year, p.exit_level, p.school, p.strand,
                p.contact_no, p.course_or_training, p.employment_status, p.city,
                p.is_public, p.directory_approved
         FROM users u
         LEFT JOIN alumni_profiles p ON p.user_id = u.id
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
    if (!csrfIsValid()) {
        $error = 'Your form session expired. Refresh the page and try again.';
    } else {
        $action = postString('action');
        if ($action === 'register') {
            $activeTab = 'register';
        } elseif ($action === 'create_admin') {
            $activeTab = 'admin';
        }

        $mustChangePassword = $user !== null && (int) $user['must_change_password'] === 1;
        if ($mustChangePassword && !in_array($action, ['change_password', 'logout'], true)) {
            $error = 'Set a new password before using the tracker.';
        } elseif ($action === 'login') {
            $identifier = strtolower(postString('identifier'));
            $statement = $pdo->prepare(
                'SELECT u.id, u.password_hash
                 FROM users u
                 LEFT JOIN alumni_profiles p ON p.user_id = u.id
                 WHERE u.email = ? OR p.lrn = ?
                 LIMIT 1'
            );
            $statement->execute([$identifier, $identifier]);
            $account = $statement->fetch(PDO::FETCH_ASSOC);
            if ($account && password_verify(postPassword('password'), $account['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int) $account['id'];
                flash('Welcome back.');
                redirect();
            }
            $error = 'Email/LRN or password is incorrect.';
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
            } elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter your name and a valid email address.';
            } elseif (!isWithinLength($name, 150) || !isWithinLength($email, 190)) {
                $error = 'Your name or email address is too long.';
            } elseif (
                !$isAdminSetup
                && (!preg_match('/^\d{12}$/', $lrn)
                    || $batchYear === false
                    || $batchYear < 1950
                    || $batchYear > (int) date('Y') + 1
                    || !in_array($exitLevel, $validExitLevels, true))
            ) {
                $error = 'Enter a 12-digit LRN, valid batch year, and JHS or SHS exit level.';
            } elseif (strlen($password) < 10 || strlen($password) > 72) {
                $error = 'Use a password between 10 and 72 bytes long.';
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
                                (user_id, lrn, graduation_year, batch_year, exit_level, directory_approved)
                             VALUES (?, ?, ?, ?, ?, 0)'
                        );
                        $statement->execute([$userId, $lrn, $batchYear, $batchYear, $exitLevel]);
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
            } elseif (strlen($newPassword) < 12 || strlen($newPassword) > 72) {
                $error = 'Use a new password between 12 and 72 bytes long.';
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
            $batchYear = $yearValue === '' ? null : filter_var($yearValue, FILTER_VALIDATE_INT);
            $exitLevel = postString('exit_level');
            $school = postString('school');
            $strand = $exitLevel === 'SHS_Graduate' ? postString('strand') : '';
            $contactNo = postString('contact_no');
            $course = postString('course_or_training');
            $city = postString('city');
            $allowedExitLevels = ['JHS_Completer', 'SHS_Graduate'];
            $currentYear = (int) date('Y') + 1;

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^\d{12}$/', $lrn)) {
                $error = 'Enter a name, valid email address, and 12-digit LRN.';
            } elseif (
                !isWithinLength($name, 150)
                || !isWithinLength($email, 190)
                || !isWithinLength($school, 150)
                || !isWithinLength($strand, 100)
                || !isWithinLength($contactNo, 40)
                || !isWithinLength($course, 150)
                || !isWithinLength($city, 100)
            ) {
                $error = 'One or more profile fields exceed the allowed length.';
            } elseif (
                ($batchYear !== null && ($batchYear === false || $batchYear < 1950 || $batchYear > $currentYear))
                || !in_array($exitLevel, $allowedExitLevels, true)
            ) {
                $error = 'Enter a valid batch year and choose JHS completer or SHS graduate.';
            } else {
                $collision = $pdo->prepare(
                    'SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?'
                );
                $collision->execute([$email, (int) $user['id']]);
                $lrnCollision = $pdo->prepare(
                    'SELECT COUNT(*) FROM alumni_profiles WHERE lrn = ? AND user_id <> ?'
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
                         SET lrn = ?, graduation_year = ?, batch_year = ?, exit_level = ?,
                             school = ?, strand = ?, contact_no = ?, course_or_training = ?,
                             city = ?, directory_approved = CASE
                                 WHEN is_public = 0 AND ? = 1 THEN 0
                                 ELSE directory_approved
                             END,
                             is_public = ?
                         WHERE user_id = ?'
                    );
                    $publicRequested = postString('is_public') === '1' ? 1 : 0;
                    $statement->execute([
                        $lrn,
                        $batchYear ?: null,
                        $batchYear ?: null,
                        $exitLevel,
                        $school ?: null,
                        $strand ?: null,
                        $contactNo ?: null,
                        $course ?: null,
                        $city ?: null,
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
                    postString('is_strand_aligned') === '1' ? 1 : 0,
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
                $statement = $pdo->prepare(
                    'UPDATE alumni_profiles p
                     INNER JOIN users u ON u.id = p.user_id
                     SET p.directory_approved = ?
                     WHERE p.user_id = ? AND u.role = "alumni"'
                );
                $statement->execute([(int) $approved, $alumniId]);
                flash('Directory approval updated.');
                redirect();
            }
        } elseif ($action === 'create_guidance' && $user && $user['role'] === 'admin') {
            $name = postString('full_name');
            $email = strtolower(postString('email'));
            $password = postPassword('password');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter a name and a valid email address.';
            } elseif (!isWithinLength($name, 150) || !isWithinLength($email, 190)) {
                $error = 'The name or email address is too long.';
            } elseif (strlen($password) < 12 || strlen($password) > 72) {
                $error = 'Use a guidance password between 12 and 72 bytes long.';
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
            'SELECT p.batch_year, p.exit_level, COALESCE(NULLIF(p.strand, ""), "Not specified") AS strand,
                    COUNT(DISTINCT u.id) AS cohort_count,
                    COUNT(DISTINCT r.alumni_id) AS respondent_count
             FROM users u
             INNER JOIN alumni_profiles p ON p.user_id = u.id
             LEFT JOIN tracer_responses r ON r.alumni_id = u.id AND r.survey_year = ?
             WHERE u.role = "alumni"
             GROUP BY p.batch_year, p.exit_level, p.strand
             ORDER BY p.batch_year DESC, p.exit_level, p.strand'
        );
        $statement->execute([(int) $selectedYear]);
        $rateRows = $statement->fetchAll(PDO::FETCH_ASSOC);

        $statement = $pdo->prepare(
            'SELECT COALESCE(NULLIF(p.strand, ""), "Not specified") AS strand,
                    COUNT(r.tracer_id) AS response_count,
                    SUM(r.is_strand_aligned) AS aligned_count
             FROM tracer_responses r
             INNER JOIN alumni_profiles p ON p.user_id = r.alumni_id
             WHERE r.survey_year = ?
             GROUP BY p.strand
             ORDER BY response_count DESC, strand'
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

    $query = 'SELECT u.id, u.full_name, u.email, p.lrn, p.batch_year, p.exit_level,
                     p.school, p.strand, p.contact_no, p.city, p.is_public, p.directory_approved
              FROM users u
              INNER JOIN alumni_profiles p ON p.user_id = u.id
              WHERE u.role = "alumni"';
    $parameters = [];
    if (!$staff) {
        $query .= ' AND p.is_public = 1 AND p.directory_approved = 1';
    }
    if ($search !== '') {
        $query .= ' AND (u.full_name LIKE ? OR p.school LIKE ? OR p.strand LIKE ? OR p.city LIKE ?)';
        $term = '%' . $search . '%';
        $parameters = [$term, $term, $term, $term];
    }
    $query .= ' ORDER BY p.batch_year DESC, u.full_name LIMIT 500';
    $statement = $pdo->prepare($query);
    $statement->execute($parameters);
    $directory = $statement->fetchAll(PDO::FETCH_ASSOC);

    $opportunities = $pdo->query(
        'SELECT o.opp_id, o.title, o.category, o.description, o.posted_by, o.created_at,
                u.full_name AS poster_name
         FROM alumni_opportunities o
         INNER JOIN users u ON u.id = o.posted_by
         ORDER BY o.created_at DESC
         LIMIT 50'
    )->fetchAll(PDO::FETCH_ASSOC);
}

if ($pdo instanceof PDO && isStaff($user) && isset($_GET['export']) && $_GET['export'] === 'tracer') {
    $statement = $pdo->prepare(
        'SELECT r.survey_year, r.k12_exit, u.full_name, u.email, p.lrn, p.batch_year,
                p.exit_level, p.strand, r.institution_or_company, r.course_or_job_title,
                r.is_strand_aligned, r.updated_at
         FROM tracer_responses r
         INNER JOIN users u ON u.id = r.alumni_id
         INNER JOIN alumni_profiles p ON p.user_id = r.alumni_id
         WHERE r.survey_year = ?
         ORDER BY p.batch_year DESC, p.strand, u.full_name'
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

$adminCount = $pdo instanceof PDO
    ? (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn()
    : 0;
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
    <title>JHS Completer &amp; SHS Graduate Alumni Tracker</title>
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
                    <button class="tab <?= $activeTab === 'login' ? 'active' : '' ?>" type="button" data-tab="login">Sign in</button>
                    <button class="tab <?= $activeTab === 'register' ? 'active' : '' ?>" type="button" data-tab="register">Alumni registration</button>
                    <?php if ($adminCount === 0): ?><button class="tab <?= $activeTab === 'admin' ? 'active' : '' ?>" type="button" data-tab="admin">First admin</button><?php endif; ?>
                </div>
                <?php if ($error): ?><p class="notice error"><?= h($error) ?></p><?php endif; ?>
                <form class="tab-panel <?= $activeTab === 'login' ? '' : 'hidden' ?>" data-panel="login" method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="login">
                    <h2>Welcome back</h2>
                    <p class="muted">Sign in with your registered email or 12-digit LRN.</p>
                    <label>Email or LRN<input name="identifier" autocomplete="username" required></label>
                    <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
                    <button class="button button-primary full" type="submit">Sign in <span>→</span></button>
                </form>
                <form class="tab-panel <?= $activeTab === 'register' ? '' : 'hidden' ?>" data-panel="register" method="post">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="register">
                    <h2>Alumni registration</h2>
                    <p class="muted">Use your own email and DepEd LRN.</p>
                    <label>Full name<input name="full_name" autocomplete="name" maxlength="150" required></label>
                    <label>Email address<input name="email" type="email" autocomplete="email" maxlength="190" required></label>
                    <label>12-digit LRN<input name="lrn" inputmode="numeric" pattern="[0-9]{12}" maxlength="12" required></label>
                    <div class="form-grid">
                        <label>Batch year<input name="batch_year" type="number" min="1950" max="<?= $currentYear + 1 ?>" required></label>
                        <label>Exit level<select name="exit_level" required><option value="SHS_Graduate">SHS graduate</option><option value="JHS_Completer">JHS completer</option></select></label>
                    </div>
                    <label>Password <small>At least 10 characters</small><input name="password" type="password" minlength="10" maxlength="72" autocomplete="new-password" required></label>
                    <label>Confirm password<input name="confirm_password" type="password" minlength="10" maxlength="72" autocomplete="new-password" required></label>
                    <button class="button button-primary full" type="submit">Register <span>→</span></button>
                </form>
                <?php if ($adminCount === 0): ?>
                    <form class="tab-panel <?= $activeTab === 'admin' ? '' : 'hidden' ?>" data-panel="admin" method="post">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="create_admin">
                        <h2>Create the first admin</h2>
                        <p class="muted">This setup option is removed after the first admin is created.</p>
                        <label>Full name<input name="full_name" maxlength="150" required></label>
                        <label>Email address<input name="email" type="email" maxlength="190" required></label>
                        <label>Password <small>At least 10 characters</small><input name="password" type="password" minlength="10" maxlength="72" required></label>
                        <label>Confirm password<input name="confirm_password" type="password" minlength="10" maxlength="72" required></label>
                        <button class="button button-primary full" type="submit">Create admin</button>
                    </form>
                <?php endif; ?>
            </section>
        </section>
    <?php else: ?>
        <section class="welcome-row">
            <div>
                <span class="eyebrow"><?= h(strtoupper($user['role'])) ?> PORTAL</span>
                <h1>Hello, <?= h(explode(' ', $user['full_name'])[0]) ?>.</h1>
                <p class="muted"><?= $staff ? 'Monitor graduate outcomes and share useful opportunities.' : 'Keep your details current and share your latest step.' ?></p>
            </div>
            <div class="date-chip"><?= date('F j, Y') ?></div>
        </section>
        <?php if ($flashMessage): ?><p class="notice <?= h($flashMessage['type'] ?? 'success') ?>"><?= h($flashMessage['message'] ?? '') ?></p><?php endif; ?>
        <?php if ($error): ?><p class="notice error"><?= h($error) ?></p><?php endif; ?>

        <?php if ((int) $user['must_change_password'] === 1): ?>
            <section class="content-card password-reset-card">
                <span class="eyebrow">ACCOUNT SETUP</span>
                <h2>Set your own password</h2>
                <p class="muted">This imported account has a temporary password. Change it before continuing.</p>
                <form method="post" class="stack-form narrow-form">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="change_password">
                    <label>Temporary password<input name="current_password" type="password" autocomplete="current-password" required></label>
                    <label>New password <small>At least 12 characters</small><input name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
                    <label>Confirm new password<input name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
                    <button class="button button-primary" type="submit">Set password</button>
                </form>
            </section>
        <?php else: ?>
            <?php if ($staff): ?>
                <section class="stats-grid">
                    <article class="stat-card"><span class="stat-icon">01</span><span class="stat-label">Alumni registry</span><strong><?= number_format($counts['alumni']) ?></strong><small>JHS completers and SHS graduates</small></article>
                    <article class="stat-card"><span class="stat-icon icon-gold">02</span><span class="stat-label">Responses · <?= (int) $selectedYear ?></span><strong><?= number_format($counts['responses']) ?></strong><small><?= $counts['response_rate'] ?>% of all alumni</small></article>
                    <article class="stat-card"><span class="stat-icon icon-green">03</span><span class="stat-label">Strand aligned</span><strong><?= $counts['aligned'] ?>%</strong><small>Of submitted tracer responses</small></article>
                    <article class="stat-card"><span class="stat-icon icon-purple">04</span><span class="stat-label">Opportunities</span><strong><?= number_format(count($opportunities)) ?></strong><small>Active bulletin posts</small></article>
                </section>

                <section class="content-card report-card" id="analytics">
                    <div class="section-heading">
                        <div><span class="eyebrow">K–12 FOUR EXITS</span><h2>Tracer analytics · <?= (int) $selectedYear ?></h2></div>
                        <div class="report-actions">
                            <form method="get" class="year-filter">
                                <label for="year-filter">Survey year</label>
                                <select id="year-filter" name="year" data-auto-submit>
                                    <?php foreach ($availableYears as $year): ?><option value="<?= (int) $year ?>" <?= (int) $selectedYear === (int) $year ? 'selected' : '' ?>><?= (int) $year ?></option><?php endforeach; ?>
                                </select>
                            </form>
                            <a class="button button-outline" href="?export=tracer&amp;year=<?= (int) $selectedYear ?>">Export CSV</a>
                            <button class="button button-outline" type="button" data-print>Print report</button>
                        </div>
                    </div>
                    <p class="muted">Response rate compares alumni with a submission for the selected survey year to the complete registry.</p>
                    <svg class="exit-chart" viewBox="0 0 760 270" role="img" aria-labelledby="exit-chart-title exit-chart-description">
                        <title id="exit-chart-title">Graduate outcomes by K–12 exit</title>
                        <desc id="exit-chart-description">Number of tracer responses for each exit category in <?= (int) $selectedYear ?>.</desc>
                        <?php $chartY = 38; foreach ($exitOptions as $exitKey => $exitLabel):
                            $barWidth = (int) round($exitCounts[$exitKey] * 440 / $maxExitCount);
                        ?>
                            <g>
                                <text class="chart-label" x="8" y="<?= $chartY + 18 ?>"><?= h($exitLabel) ?></text>
                                <rect class="chart-track" x="272" y="<?= $chartY ?>" width="440" height="25" rx="6"></rect>
                                <rect class="chart-bar" x="272" y="<?= $chartY ?>" width="<?= $barWidth ?>" height="25" rx="6"></rect>
                                <text class="chart-value" x="<?= min(720, 282 + $barWidth) ?>" y="<?= $chartY + 18 ?>"><?= number_format($exitCounts[$exitKey]) ?></text>
                            </g>
                        <?php $chartY += 45; endforeach; ?>
                    </svg>
                </section>

                <section class="content-card">
                    <div class="section-heading"><div><span class="eyebrow">FOLLOW-UP COVERAGE</span><h2>Response rates by batch and strand</h2></div></div>
                    <div class="table-wrap">
                        <table><thead><tr><th>Batch</th><th>Exit level</th><th>SHS strand</th><th>Alumni</th><th>Responded</th><th>Rate</th></tr></thead><tbody>
                            <?php foreach ($rateRows as $row): $rate = (int) $row['cohort_count'] > 0 ? (int) round((int) $row['respondent_count'] * 100 / (int) $row['cohort_count']) : 0; ?>
                                <tr><td><?= h($row['batch_year'] ?: 'Not set') ?></td><td><?= $row['exit_level'] === 'JHS_Completer' ? 'JHS completer' : 'SHS graduate' ?></td><td><?= h($row['strand']) ?></td><td><?= (int) $row['cohort_count'] ?></td><td><?= (int) $row['respondent_count'] ?></td><td><span class="status"><?= $rate ?>%</span></td></tr>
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
                                <tr><td><?= h($row['strand']) ?></td><td><?= (int) $row['response_count'] ?></td><td><?= (int) $row['aligned_count'] ?></td><td><span class="status"><?= $alignmentRate ?>%</span></td></tr>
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

                <section class="content-card">
                    <div class="section-heading">
                        <div><span class="eyebrow">GRADUATE RECORDS</span><h2>Alumni registry and directory moderation</h2></div>
                        <form class="search-form" method="get">
                            <input type="hidden" name="year" value="<?= (int) $selectedYear ?>">
                            <input name="q" value="<?= h($search) ?>" placeholder="Search name, school, city" aria-label="Search alumni">
                            <button class="button button-outline" type="submit">Search</button>
                        </form>
                    </div>
                    <div class="table-wrap">
                        <table><thead><tr><th>Graduate</th><th>Email / LRN</th><th>Batch / level</th><th>Strand</th><th>Directory</th><?php if ($isAdmin): ?><th>Moderation</th><?php endif; ?></tr></thead><tbody>
                            <?php foreach ($directory as $graduate): ?>
                                <tr>
                                    <td class="person-cell"><span class="avatar"><?= h(strtoupper(substr($graduate['full_name'], 0, 1))) ?></span><?= h($graduate['full_name']) ?></td>
                                    <td><?= h($graduate['email']) ?><small><?= h($graduate['lrn'] ?: 'LRN not set') ?></small></td>
                                    <td><?= h($graduate['batch_year'] ?: '—') ?><small><?= $graduate['exit_level'] === 'JHS_Completer' ? 'JHS completer' : 'SHS graduate' ?></small></td>
                                    <td><?= h($graduate['strand'] ?: '—') ?></td>
                                    <td><?= $graduate['is_public'] ? 'Opted in' : 'Private' ?> · <?= $graduate['directory_approved'] ? 'Approved' : 'Pending' ?></td>
                                    <?php if ($isAdmin): ?>
                                        <td>
                                            <?php if ($graduate['is_public']): ?>
                                                <form method="post" class="inline-form">
                                                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                                                    <input type="hidden" name="action" value="moderate_visibility">
                                                    <input type="hidden" name="alumni_id" value="<?= (int) $graduate['id'] ?>">
                                                    <input type="hidden" name="approved" value="<?= $graduate['directory_approved'] ? '0' : '1' ?>">
                                                    <button class="button button-outline" type="submit"><?= $graduate['directory_approved'] ? 'Unpublish' : 'Approve' ?></button>
                                                </form>
                                            <?php else: ?><span class="muted">Private</span><?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$directory): ?><tr><td colspan="<?= $isAdmin ? 6 : 5 ?>" class="empty">No alumni records match your search yet.</td></tr><?php endif; ?>
                        </tbody></table>
                    </div>
                </section>

                <?php if ($isAdmin): ?>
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
                            <label class="wide">Temporary password <small>At least 12 characters</small><input name="password" type="password" minlength="12" maxlength="72" required></label>
                            <div class="wide"><button class="button button-primary" type="submit">Create guidance account</button></div>
                        </form>
                    </section>
                <?php endif; ?>
            <?php else: ?>
                <section class="alumni-grid">
                    <article class="content-card">
                        <div class="section-heading"><div><span class="eyebrow">YOUR DETAILS</span><h2>Graduate profile</h2></div><span class="profile-state"><?= $profile['is_public'] && $profile['directory_approved'] ? 'Public in directory' : ($profile['is_public'] ? 'Awaiting approval' : 'Private profile') ?></span></div>
                        <form method="post" class="form-grid">
                            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                            <input type="hidden" name="action" value="save_profile">
                            <label>Full name<input name="full_name" maxlength="150" value="<?= h($user['full_name']) ?>" required></label>
                            <label>Email<input name="email" type="email" maxlength="190" value="<?= h($user['email']) ?>" required></label>
                            <label>12-digit LRN<input name="lrn" inputmode="numeric" pattern="[0-9]{12}" maxlength="12" value="<?= h($profile['lrn']) ?>" required></label>
                            <label>Batch year<input name="batch_year" type="number" min="1950" max="<?= $currentYear + 1 ?>" value="<?= h($profile['batch_year']) ?>"></label>
                            <label>Exit level<select name="exit_level"><option value="SHS_Graduate" <?= $profile['exit_level'] === 'SHS_Graduate' ? 'selected' : '' ?>>SHS graduate</option><option value="JHS_Completer" <?= $profile['exit_level'] === 'JHS_Completer' ? 'selected' : '' ?>>JHS completer</option></select></label>
                            <label>School<input name="school" maxlength="150" value="<?= h($profile['school']) ?>"></label>
                            <label data-shs-field>SHS strand<input name="strand" maxlength="100" value="<?= h($profile['strand']) ?>" placeholder="e.g. STEM, HUMSS"></label>
                            <label>Contact number<input name="contact_no" maxlength="40" value="<?= h($profile['contact_no']) ?>"></label>
                            <label>City / municipality<input name="city" maxlength="100" value="<?= h($profile['city']) ?>"></label>
                            <label class="wide">Current course / training<input name="course_or_training" maxlength="150" value="<?= h($profile['course_or_training']) ?>"></label>
                            <label class="check-label wide"><input type="checkbox" name="is_public" value="1" <?= $profile['is_public'] ? 'checked' : '' ?>> Request to show my name and graduate details in the alumni directory (admin approval required).</label>
                            <div class="wide form-actions"><button class="button button-primary" type="submit">Save profile <span>→</span></button></div>
                        </form>
                    </article>
                    <article class="content-card survey-card">
                        <div class="section-heading"><div><span class="eyebrow">ANNUAL CHECK-IN</span><h2>K–12 Four Exits tracer</h2></div><span class="survey-icon">↗</span></div>
                        <p class="muted">One response per year. You can update your submission later.</p>
                        <form method="post" class="stack-form" data-tracer-form>
                            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                            <input type="hidden" name="action" value="save_survey">
                            <label>Survey year<select name="survey_year"><?php for ($year = $currentYear; $year >= $currentYear - 5; $year--): ?><option value="<?= $year ?>" <?= (int) ($survey['survey_year'] ?? $currentYear) === $year ? 'selected' : '' ?>><?= $year ?></option><?php endfor; ?></select></label>
                            <label>Current outcome<select name="k12_exit" data-exit-select required><option value="">Choose an exit</option><?php foreach ($exitOptions as $value => $label): ?><option value="<?= h($value) ?>" <?= ($survey['k12_exit'] ?? '') === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
                            <div data-exit-fields="Higher_Education Employment Entrepreneurship Middle_Level_Skills">
                                <label><span data-institution-label>University / college</span><input name="institution_or_company" maxlength="255" value="<?= h($survey['institution_or_company'] ?? '') ?>" data-exit-required></label>
                                <label><span data-outcome-label>Degree or course</span><input name="course_or_job_title" maxlength="180" value="<?= h($survey['course_or_job_title'] ?? '') ?>" data-exit-required></label>
                            </div>
                            <label class="check-label"><input type="checkbox" name="is_strand_aligned" value="1" <?= !empty($survey['is_strand_aligned']) ? 'checked' : '' ?>> My current course, work, business, or training is related to my SHS strand.</label>
                            <label>Additional information<textarea name="notes" rows="4" maxlength="1000" placeholder="Optional"><?= h($survey['notes'] ?? '') ?></textarea></label>
                            <button class="button button-primary full" type="submit">Submit / update annual response <span>→</span></button>
                        </form>
                    </article>
                </section>
            <?php endif; ?>

            <section class="content-card opportunities-section">
                <div class="section-heading"><div><span class="eyebrow">SCHOOL BULLETIN</span><h2>Scholarships, jobs &amp; reunions</h2></div></div>
                <?php if ($staff): ?>
                    <form method="post" class="opportunity-form">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="post_opportunity">
                        <label>Title<input name="title" maxlength="180" required></label>
                        <label>Category<select name="category" required><option value="Scholarship">Scholarship</option><option value="Job_Opening">Job opening</option><option value="Reunion">Reunion</option></select></label>
                        <label class="wide">Details<textarea name="description" rows="3" maxlength="2000" required></textarea></label>
                        <div class="wide"><button class="button button-primary" type="submit">Publish bulletin</button></div>
                    </form>
                <?php endif; ?>
                <div class="opportunity-grid">
                    <?php foreach ($opportunities as $opportunity): ?>
                        <article class="opportunity-card">
                            <span class="opportunity-category"><?= h($categoryLabels[$opportunity['category']] ?? $opportunity['category']) ?></span>
                            <h3><?= h($opportunity['title']) ?></h3>
                            <p><?= nl2br(h($opportunity['description'])) ?></p>
                            <small>Posted by <?= h($opportunity['poster_name']) ?> · <?= h(date('M j, Y', strtotime($opportunity['created_at']))) ?></small>
                            <?php if ($staff && ($isAdmin || (int) $opportunity['posted_by'] === (int) $user['id'])): ?>
                                <form method="post" data-confirm="Remove this bulletin post?">
                                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                                    <input type="hidden" name="action" value="delete_opportunity">
                                    <input type="hidden" name="opp_id" value="<?= (int) $opportunity['opp_id'] ?>">
                                    <button class="button button-outline" type="submit">Remove</button>
                                </form>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                    <?php if (!$opportunities): ?><p class="empty">There are no current bulletin posts.</p><?php endif; ?>
                </div>
            </section>

            <?php if (!$staff): ?>
                <section class="content-card directory-card">
                    <div class="section-heading">
                        <div><span class="eyebrow">YOUR COMMUNITY</span><h2>Approved public directory</h2></div>
                        <form class="search-form" method="get">
                            <input name="q" value="<?= h($search) ?>" placeholder="Search public profiles" aria-label="Search public alumni">
                            <button class="button button-outline" type="submit">Search</button>
                        </form>
                    </div>
                    <div class="directory-grid">
                        <?php foreach ($directory as $graduate): ?>
                            <div class="directory-person">
                                <span class="avatar"><?= h(strtoupper(substr($graduate['full_name'], 0, 1))) ?></span>
                                <div><strong><?= h($graduate['full_name']) ?></strong><span><?= h($graduate['school'] ?: 'Graduate') ?><?= $graduate['batch_year'] ? ' · ' . h((string) $graduate['batch_year']) : '' ?><?= $graduate['strand'] ? ' · ' . h($graduate['strand']) : '' ?></span></div>
                            </div>
                        <?php endforeach; ?>
                        <?php if (!$directory): ?><p class="empty">No approved public profiles match your search.</p><?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>

            <details class="content-card account-settings">
                <summary>Account security · Change password</summary>
                <form method="post" class="form-grid">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="action" value="change_password">
                    <label>Current password<input name="current_password" type="password" autocomplete="current-password" required></label>
                    <label>New password <small>At least 12 characters</small><input name="new_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
                    <label class="wide">Confirm new password<input name="confirm_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
                    <div class="wide"><button class="button button-primary" type="submit">Change password</button></div>
                </form>
            </details>
        <?php endif; ?>
        <footer class="footer">JHS Completer &amp; SHS Graduate Alumni Tracking System <span>·</span> Keep in touch, keep growing.</footer>
    <?php endif; ?>
</main>
<script src="app.js"></script>
</body>
</html>
