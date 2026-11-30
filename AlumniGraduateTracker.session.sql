CREATE DATABASE IF NOT EXISTS alumni_tracker
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE alumni_tracker;

-- USERS TABLE
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'guidance', 'alumni') 
        NOT NULL DEFAULT 'alumni',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role (role)
) ENGINE=InnoDB;

-- ALUMNI PROFILES TABLE
CREATE TABLE IF NOT EXISTS alumni_profiles (
    user_id INT UNSIGNED NOT NULL,
    graduation_year SMALLINT UNSIGNED NULL,
    school VARCHAR(150) NULL,
    strand VARCHAR(100) NULL,
    course_or_training VARCHAR(150) NULL,
    employment_status ENUM(
        'employed',
        'self_employed',
        'studying',
        'seeking',
        'other'
    ) NOT NULL DEFAULT 'other',
    city VARCHAR(100) NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP 
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (user_id),
    KEY idx_profiles_graduation_year (graduation_year),
    KEY idx_profiles_employment_status (employment_status),

    CONSTRAINT fk_profiles_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- TRACER SURVEYS TABLE
CREATE TABLE IF NOT EXISTS tracer_surveys (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    survey_year SMALLINT UNSIGNED NOT NULL,
    current_status ENUM(
        'employed',
        'self_employed',
        'studying',
        'seeking',
        'other'
    ) NOT NULL,
    field_related TINYINT(1) NOT NULL DEFAULT 0,
    notes VARCHAR(1000) NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP 
        ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_survey_user_year (user_id, survey_year),
    KEY idx_survey_year_status (survey_year, current_status),

    CONSTRAINT fk_surveys_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

USE alumni_tracker;

UPDATE users
SET full_name = 'Philip Dineros',
    email = 'philip.dineros@example.com'
WHERE email = 'aljomar@gmail.com'
  AND role = 'admin';

SELECT ROW_COUNT() AS updated_accounts;

-- DISPLAY REGISTERED USERS
SELECT id, full_name, email, role, created_at
FROM users;