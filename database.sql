CREATE DATABASE IF NOT EXISTS alumni_tracker
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE alumni_tracker;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'guidance', 'alumni') NOT NULL DEFAULT 'alumni',
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role (role)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS alumni_profiles (
    user_id INT UNSIGNED NOT NULL,
    lrn VARCHAR(20) NULL,
    graduation_year SMALLINT UNSIGNED NULL,
    batch_year SMALLINT UNSIGNED NULL,
    exit_level ENUM('JHS_Completer', 'SHS_Graduate') NOT NULL DEFAULT 'SHS_Graduate',
    school VARCHAR(150) NULL,
    strand VARCHAR(100) NULL,
    course_or_training VARCHAR(150) NULL,
    employment_status ENUM('employed', 'self_employed', 'studying', 'seeking', 'other') NOT NULL DEFAULT 'other',
    contact_no VARCHAR(40) NULL,
    city VARCHAR(100) NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 0,
    directory_approved TINYINT(1) NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_alumni_profiles_lrn (lrn),
    KEY idx_profiles_graduation_year (graduation_year),
    KEY idx_profiles_batch_year (batch_year),
    KEY idx_profiles_employment_status (employment_status),
    CONSTRAINT fk_profiles_user FOREIGN KEY (user_id)
        REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS tracer_surveys (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    survey_year SMALLINT UNSIGNED NOT NULL,
    current_status ENUM('employed', 'self_employed', 'studying', 'seeking', 'other') NOT NULL,
    field_related TINYINT(1) NOT NULL DEFAULT 0,
    notes VARCHAR(1000) NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_survey_user_year (user_id, survey_year),
    KEY idx_survey_year_status (survey_year, current_status),
    CONSTRAINT fk_surveys_user FOREIGN KEY (user_id)
        REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS tracer_responses (
    tracer_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    alumni_id INT UNSIGNED NOT NULL,
    survey_year SMALLINT UNSIGNED NOT NULL,
    k12_exit ENUM('Higher_Education', 'Employment', 'Entrepreneurship', 'Middle_Level_Skills', 'Unemployed') NULL,
    institution_or_company VARCHAR(255) NULL,
    course_or_job_title VARCHAR(180) NULL,
    is_strand_aligned TINYINT(1) NOT NULL DEFAULT 0,
    notes VARCHAR(1000) NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (tracer_id),
    UNIQUE KEY uq_tracer_alumni_year (alumni_id, survey_year),
    KEY idx_tracer_year_exit (survey_year, k12_exit),
    CONSTRAINT fk_tracer_alumni FOREIGN KEY (alumni_id)
        REFERENCES alumni_profiles(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS alumni_opportunities (
    opp_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    category ENUM('Scholarship', 'Job_Opening', 'Reunion') NOT NULL,
    description VARCHAR(2000) NOT NULL,
    posted_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (opp_id),
    KEY idx_opportunities_created (created_at),
    KEY idx_opportunities_category (category),
    CONSTRAINT fk_opportunities_poster FOREIGN KEY (posted_by)
        REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW vw_exit_summary AS
SELECT p.batch_year,
       p.strand AS shs_strand,
       r.survey_year,
       r.k12_exit,
       COUNT(DISTINCT r.alumni_id) AS graduate_count
FROM alumni_profiles p
INNER JOIN tracer_responses r ON r.alumni_id = p.user_id
WHERE r.k12_exit IS NOT NULL
GROUP BY p.batch_year, p.strand, r.survey_year, r.k12_exit;
