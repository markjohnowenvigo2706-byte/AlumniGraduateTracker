<?php
declare(strict_types=1);

require __DIR__ . '/config.php';

if (!$pdo instanceof PDO) {
    fwrite(STDERR, ($databaseError ?? 'Database connection failed. Check config.php and start MySQL in XAMPP.') . "\n");
    exit(1);
}

foreach (['users', 'alumni_profiles'] as $requiredTable) {
    $check = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $check->execute([$requiredTable]);
    if ((int) $check->fetchColumn() === 0) {
        fwrite(STDERR, "Required table '$requiredTable' is missing. Import database.sql into the alumni_tracker database first.\n");
        exit(1);
    }
}

// Rename the legacy column only when it has not already been renamed.
$strandCheck = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'alumni_profiles'
    AND COLUMN_NAME IN ('strand', 'shs_strand')");
$strandColumns = $strandCheck->fetchAll(PDO::FETCH_COLUMN);
if (in_array('strand', $strandColumns, true) && !in_array('shs_strand', $strandColumns, true)) {
    $pdo->exec('ALTER TABLE alumni_profiles CHANGE COLUMN strand shs_strand VARCHAR(100) NULL');
} elseif (in_array('strand', $strandColumns, true) || !in_array('shs_strand', $strandColumns, true)) {
    fwrite(STDERR, "Unexpected strand columns; inspect alumni_profiles before migrating.\n");
    exit(1);
}

// Step 5 is applied manually to preserve the existing foreign keys.
$idColumns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'alumni_profiles'
    AND COLUMN_NAME IN ('user_id', 'alumni_id')")->fetchAll(PDO::FETCH_COLUMN);
if ($idColumns !== ['alumni_id']) {
    fwrite(STDERR, "Apply step5_migration.sql manually before running this migration.\n");
    exit(1);
}

$columns = [
    'users' => [
        'must_change_password' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ],
    'alumni_profiles' => [
        'lrn' => 'VARCHAR(20) NULL',
        'batch_year' => 'SMALLINT UNSIGNED NULL',
        'exit_level' => "ENUM('JHS_Completer', 'SHS_Graduate') NOT NULL DEFAULT 'SHS_Graduate'",
        'contact_no' => 'VARCHAR(40) NULL',
        'directory_approved' => 'TINYINT(1) NOT NULL DEFAULT 1',
    ],
];

foreach ($columns as $table => $tableColumns) {
    foreach ($tableColumns as $column => $definition) {
        $check = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $check->execute([$table, $column]);
        if ((int) $check->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    }
}

$indexCheck = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
);
$indexCheck->execute(['alumni_profiles', 'uq_alumni_profiles_lrn']);
if ((int) $indexCheck->fetchColumn() === 0) {
    $pdo->exec('ALTER TABLE alumni_profiles ADD UNIQUE INDEX uq_alumni_profiles_lrn (lrn)');
}

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS tracer_responses (
        tracer_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        alumni_id INT UNSIGNED NOT NULL,
        survey_year SMALLINT UNSIGNED NOT NULL,
        k12_exit ENUM(
            'Higher_Education',
            'Employment',
            'Entrepreneurship',
            'Middle_Level_Skills',
            'Unemployed'
        ) NOT NULL,
        institution_or_company VARCHAR(255) NULL,
        course_or_job_title VARCHAR(180) NULL,
        is_strand_aligned TINYINT(1) NOT NULL DEFAULT 0,
        notes VARCHAR(1000) NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (tracer_id),
        UNIQUE KEY uq_tracer_alumni_year (alumni_id, survey_year),
        KEY idx_tracer_year_exit (survey_year, k12_exit),
        CONSTRAINT fk_tracer_alumni
            FOREIGN KEY (alumni_id) REFERENCES alumni_profiles (alumni_id) ON DELETE CASCADE
    ) ENGINE=InnoDB"
);

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS alumni_opportunities (
        opp_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        title VARCHAR(180) NOT NULL,
        category ENUM('Scholarship', 'Job_Opening', 'Reunion') NOT NULL,
        description VARCHAR(2000) NOT NULL,
        posted_by INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (opp_id),
        KEY idx_opportunities_created (created_at),
        KEY idx_opportunities_category (category),
        CONSTRAINT fk_opportunities_poster
            FOREIGN KEY (posted_by) REFERENCES users (id) ON DELETE RESTRICT
    ) ENGINE=InnoDB"
);

// Step 7: never silently discard or migrate legacy records.
if ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tracer_surveys'")->fetchColumn() > 0) {
    if ((int) $pdo->query('SELECT COUNT(*) FROM tracer_surveys')->fetchColumn() > 0) {
        fwrite(STDERR, "Legacy survey records exist; back up and reconcile them before Step 7.\n");
        exit(1);
    }
    fwrite(STDOUT, "Empty legacy tracer_surveys table remains; follow STEP7_UPDATE.md to remove it manually.\n");
}

// Legacy installations may still have graduation_year. Never discard conflicting years.
$check->execute(['alumni_profiles', 'graduation_year']);
if ((int) $check->fetchColumn() > 0) {
    $pdo->exec('UPDATE alumni_profiles SET batch_year = graduation_year WHERE batch_year IS NULL AND graduation_year IS NOT NULL');
    if ((int) $pdo->query('SELECT COUNT(*) FROM alumni_profiles WHERE graduation_year IS NOT NULL AND NOT (graduation_year <=> batch_year)')->fetchColumn() > 0) {
        fwrite(STDERR, "Conflicting graduation and batch years; resolve manually before Step 6.\n");
        exit(1);
    }
    fwrite(STDOUT, "Legacy graduation_year remains; follow STEP6_UPDATE.md to remove it manually.\n");
}
$pdo->exec(
    "CREATE OR REPLACE VIEW vw_exit_summary AS
     SELECT p.batch_year,
            p.shs_strand,
            r.survey_year,
            r.k12_exit,
            COUNT(DISTINCT r.alumni_id) AS graduate_count
     FROM alumni_profiles p
     INNER JOIN tracer_responses r ON r.alumni_id = p.alumni_id
     WHERE r.k12_exit IS NOT NULL
     GROUP BY p.batch_year, p.shs_strand, r.survey_year, r.k12_exit"
);

fwrite(STDOUT, "Database migration completed successfully. Existing user and survey data was preserved.\n");
