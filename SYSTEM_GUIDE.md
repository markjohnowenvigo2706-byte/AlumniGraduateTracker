# JHS Completer & SHS Graduate Alumni Tracking System

## 1. Purpose

This application helps a school keep a structured record of Junior High School completers and Senior High School graduates after they leave school. Alumni update their details and report their next step each year. School staff use those responses to monitor follow-up coverage, review outcomes by cohort and strand, share opportunities, and prepare printable reports.

The outcome categories are based on the K–12 Four Exits:

1. Higher Education
2. Employment
3. Entrepreneurship
4. Middle-Level Skills / TESDA
5. Unemployed / seeking work

The application is a PHP and MariaDB web app intended to run locally through XAMPP.

## 2. Start and set up the application

### Existing XAMPP installation

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Open [http://localhost/AlumniGraduateTracker/](http://localhost/AlumniGraduateTracker/).
3. Confirm that `config.php` points to the shared MySQL/MariaDB service and the `alumni_tracker` database.

### New installation

1. Place this folder in the `htdocs` directory of your XAMPP installation (for example, `C:\xampp\htdocs\AlumniGraduateTracker`).
2. Start Apache and MySQL.
3. In [phpMyAdmin](http://localhost/phpmyadmin/), import `database.sql`.
4. Open the application URL above.
5. Use **First admin** to create the initial administrator. That option is hidden after an admin account exists.

### Upgrading an older installation

Back up the database first. From the project directory, run the migration with PHP CLI:

```powershell
php migrate.php
```

The migration adds missing columns and tables without dropping existing account or survey tables. It is designed to be repeatable and copies legacy `tracer_surveys` data into `tracer_responses` once per alumni/year without deleting the old table. Known legacy statuses are mapped to corresponding exits; legacy `other` values remain unclassified rather than being guessed. If `php` is not on PATH, run the PHP CLI included with XAMPP from this project directory.

### Database connection

`config.php` is the single connection point and uses PDO with native prepared statements. Defaults are `127.0.0.1:3307`, database `alumni_tracker`, user `root`, and a blank password to preserve this installation's settings. Edit those defaults or configure `ALUMNI_DB_HOST`, `ALUMNI_DB_PORT`, `ALUMNI_DB_NAME`, `ALUMNI_DB_USER`, and `ALUMNI_DB_PASSWORD` in the Apache/PHP process environment. A standard XAMPP MySQL service may use port `3306`.

### Running multiple projects on XAMPP

Keep all PHP project folders under the same XAMPP `htdocs` directory and use the same running Apache server. All projects should connect to the same running MySQL/MariaDB service using its one host and port; projects do not need separate server ports. Give each project a distinct database name (this application uses `alumni_tracker`) to isolate its tables and records. Import this project's `database.sql` only into its dedicated database. If you change the configured database name, update the `CREATE DATABASE` and `USE` statements at the top of `database.sql` before importing.

## 3. Roles and permissions

| Role | Main capabilities |
|---|---|
| Alumni / graduate | Sign in with email or LRN; update profile; choose whether to request directory publication; submit or update an annual tracer response; view approved alumni and school bulletins. |
| Guidance / career coordinator | View registry and cohort analytics; review response and strand-alignment rates; publish opportunities; export tracer responses; print reports. |
| Admin / school ICT coordinator | All staff capabilities; import graduate rosters; approve or unpublish opted-in directory profiles; create guidance accounts. |

Only administrators can change directory approval or create guidance accounts. Staff can remove their own opportunity posts; administrators can remove any post. Public registration creates alumni accounts only.

## 4. Alumni journey

### Registration and sign-in

- Alumni registration requires a full name, unique email address, 12-digit LRN, batch year, exit level, and password. The batch year is the year the alumnus completed the selected school level.
- Select **JHS completer** for a learner who completed Junior High School, or **SHS graduate** for a learner who graduated from Senior High School. The form does not select an exit level automatically.
- The LRN is kept as text so leading zeroes are preserved.
- Sign in using the registered email address or the 12-digit LRN and the account password. Both values are checked on the server as well as by the browser form.
- Registration passwords must be at least 10 characters and no more than 72 bytes. Password changes require at least 12 characters.
- Imported alumni sign in using the temporary password given to them by the school and must set a personal password before using the portal.

### Profile

The profile is complete when it has a valid full name, email, 12-digit LRN, batch year, exit level, school, contact number, and city/municipality. SHS graduates must also provide an SHS strand; JHS completers do not need one. Whitespace-only values do not count as complete.

**Current course / training is optional** and does not affect profile completion or directory approval. A JHS completer can enter their current SHS track/strand or training; an SHS graduate can enter their current college course or training. Leave it blank if not enrolled; do not enter a placeholder such as “N/A.”

Values already saved during registration or roster import count toward completion. Alumni can update the email and LRN, provided neither is already assigned to another account.

Directory visibility has two separate controls:

1. The alumnus opts in by requesting publication.
2. An administrator approves publication.

New requests are not visible until approved. Turning publication off removes the profile from public results. The public directory does not display email, LRN, or contact number.

### Annual tracer response

An alumnus can submit one response per survey year. Submitting again for that same year updates the existing record. The selected exit controls the detail fields:

| Exit | Detail fields |
|---|---|
| Higher Education | University/college and degree/course |
| Employment | Company/employer and position/job title |
| Entrepreneurship | Business name and business type/role |
| Middle-Level Skills / TESDA | Training provider and qualification/skill |
| Unemployed / seeking work | No provider or job fields required |

The alumnus can also indicate whether the outcome is aligned with their SHS strand and provide optional notes.

## 5. Staff workflows

### Dashboard and reports

Select a survey year to view:

- Registered alumni and annual response count.
- An SVG chart of responses by K–12 exit.
- Response rates grouped by batch year, exit level, and SHS strand.
- Strand-alignment rates for the selected year.
- An exit summary grouped by batch, strand, year, and outcome.

**Export CSV** downloads staff-only response data for the selected year. The export includes personal identifiers such as email and LRN, so store and share it only with authorized staff. **Print report** opens the browser print dialog for the SGC/Division report.

### Opportunity bulletin

Administrators and guidance coordinators can publish:

- Scholarships
- Job openings
- Reunions

Posts appear in the alumni portal with the category, description, author, and posting date.

### Directory moderation

Directory opt-in is separate from profile completion. A profile is eligible for manual admin approval only when the alumnus has opted in and all applicable required profile fields are valid. Individual approval reports the missing or invalid fields. **Approve all** approves only complete, opted-in requests and reports how many incomplete profiles were skipped. Unpublish remains available for approved profiles. A tracer response, employment status, and course/training details do not affect approval eligibility.

### Batch roster import

Download the CSV template from the admin portal. Required headers:

```text
lrn,full_name,email,batch_year,exit_level
```

Optional headers:

```text
shs_strand,contact_no
```

Rules:

- LRN must contain exactly 12 digits. In spreadsheet software, format the LRN column as **Text** to retain leading zeroes.
- `exit_level` must be `JHS_Completer` or `SHS_Graduate`.
- Each file is limited to 1,000 data rows and 2 MB.
- Invalid rows, duplicate LRN/email values, and conflicts with existing accounts are reported. A conflicting row is skipped; a database failure rolls back the import transaction.
- Existing alumni with a matching email and no conflicting LRN have their roster profile details updated. Their account name is refreshed only when the matching profile did not already have an LRN.
- New accounts receive a random temporary password. The administrator sees it once after import; it is not stored as plain text. Distribute it privately. The alumnus must change it at first sign-in.
- No email or SMS delivery is configured.

### Dashboard tabs, filters, and follow-up

Staff dashboards are split into tabs. **Registry** supports search, filters (batch, exit level, tracer status, directory status), sortable columns, and pagination; admins can approve/unpublish a profile or generate a temporary password for an alumnus from the same row. **Follow-up** lists alumni with no response for the selected survey year, highlights the lowest-response cohorts, and offers a CSV export and a "copy all emails" button. Admin tools also include **Approve all** for pending directory requests.

Alumni see a **Home** checklist (profile completeness, current-year tracer, directory status), can review past submissions, and can switch the survey year in the tracer form to view or update an earlier response.

## 6. Database map

Authentication is kept separate from graduate profile data.

| Table / view | Purpose |
|---|---|
| `users` | Account name, unique email, password hash, role, and first-login password-change flag. |
| `alumni_profiles` | LRN, batch year, JHS/SHS exit level, school, strand, contact/location, and directory consent/approval. `alumni_id` links a profile to `users.id`. |
| `tracer_responses` | Annual K–12 exit, provider/company, course/job details, strand alignment, notes, and update timestamp. `alumni_id` refers to the same account/profile identifier. |
| `alumni_opportunities` | Scholarship, job, and reunion bulletin posts and the staff member who posted them. |
| `vw_exit_summary` | Aggregates classified response counts by batch year, SHS strand, survey year, and K–12 exit. |
| `tracer_surveys` | Legacy table retained on upgraded databases; new submissions use `tracer_responses`. |

Deleting an alumni account cascades to its profile and tracer responses. Opportunity posts restrict deletion of their author while posts still reference that account.

## 7. Project files

| File | Responsibility |
|---|---|
| `index.php` | Login/registration, role authorization, profile and tracer actions, imports, opportunities, analytics, directory, CSV export, and page rendering. |
| `config.php` | PDO database connection settings and connection-error logging. |
| `database.sql` | Complete schema for a new database, including the exit-summary view. |
| `migrate.php` | Repeatable additive migration for existing databases and legacy survey copying. Run it from PHP CLI. |
| `app.js` | Login tabs, dashboard tabs, theme toggle, toasts, password tools, adaptive tracer/profile fields, table/bulletin filters, copy helpers, print action, and confirmations. |
| `style.css` | Responsive visual styles, charts, cards, tables, and print layout. |

## 8. Troubleshooting

- **Database connection/setup message:** Start MySQL and compare the host, port, database, username, and password in `config.php` with XAMPP's settings.
- **Unknown table/column after upgrade:** Run `migrate.php` from the PHP CLI, then reload the app.
- **LRN sign-in fails:** Use the exact 12 digits, including any leading zeroes. Email sign-in remains available.
- **Imported account cannot proceed:** Use its temporary password once, then complete the required password-change form.
- **Profile is missing from the public directory:** The alumnus must opt in and an administrator must approve it.
- **Analytics look empty:** Confirm the selected survey year and that profiles have batch/strand details. Unclassified legacy `other` responses are not counted in the exit chart.
- **An import row is rejected:** Check the required header names, 12-digit LRN, valid email/year/exit level, and conflicts with existing accounts.

## 9. Privacy and deployment notes

This is a local-development starter, not a production-ready public service. Before deploying publicly, add verified password recovery, email verification, rate limiting, secure production secrets, HTTPS, least-privilege database credentials, backups, audit logging, retention rules, and a school-approved privacy review. Keep CSV exports and one-time imported credentials private. Never publish passwords, password hashes, or database credentials in documentation or source control.
