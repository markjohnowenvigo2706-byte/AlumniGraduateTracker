# JHS Completer & SHS Graduate Alumni Tracking System

A PHP and MariaDB/XAMPP tracer portal for JHS completers and SHS graduates. It records graduate profiles, annual outcomes across the K–12 Four Exits, alumni opportunities, follow-up coverage, strand alignment, and printable reports.

For the full system walkthrough, see [SYSTEM_GUIDE.md](SYSTEM_GUIDE.md).

## Run with XAMPP

1. Keep this folder under `C:\xampp\htdocs\AlumniGraduateTracker`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. For a new installation, import `database.sql` in [phpMyAdmin](http://localhost/phpmyadmin/).
4. For this existing installation, the additive migration has already been run. If upgrading another existing copy, run:

   ```powershell
   & 'C:\xampp\php\php.exe' 'C:\xampp\htdocs\AlumniGraduateTracker\migrate.php'
   ```

   The migration adds the new profile fields and tables, carries legacy survey responses forward, and preserves existing accounts and records. It is safe to run again.
5. Open [http://localhost/AlumniGraduateTracker/](http://localhost/AlumniGraduateTracker/).

The local database connection in `config.php` uses `127.0.0.1:3307`, database `alumni_tracker`, and the XAMPP `root` account with a blank password. Change these settings if your own MySQL port or credentials differ. The database used for this workspace has another MySQL service on port `3306`, so its XAMPP MariaDB is on `3307`.

## Roles and workflows

- **Alumni:** register with a 12-digit LRN and email, sign in with either, maintain batch/exit-level/strand/contact details, opt into the moderated directory, submit or update one tracer response per year, and read the opportunity bulletin.
- **Guidance / career coordinator:** review response rates by batch and strand, inspect exit and strand-alignment analytics, publish opportunities, and export annual tracer data to CSV.
- **Admin:** use all coordinator tools, moderate directory publication, create guidance accounts, and batch-import JHS/SHS rosters.

The first-admin registration tab is shown only while no admin exists. Admins can create guidance users from the staff access form.

## What's new in this version

No database changes are needed: just replace `index.php`, `app.js`, `style.css`, and the docs.

- **Tabbed dashboards.** Staff: Overview, Reports, Registry, Follow-up, Bulletin, Admin tools, Account. Alumni: Home, My profile, Annual tracer, Bulletin, Directory, Account. The last tab you used is remembered.
- **Registry search and filters.** Search by name, email, LRN, school, or city; filter by batch, exit level, tracer status, and directory status; sort columns; paginated (20 per page).
- **Follow-up queue.** See alumni who have not responded for the selected year, the lowest-response cohorts, copy all emails, and export the list to CSV.
- **More exports.** Full registry CSV and "no response" CSV, in addition to the tracer responses CSV.
- **Admin tools.** Approve all pending directory requests at once, and reset an alumnus's password (a one-time temporary password is shown and must be changed at next sign-in).
- **Alumni home checklist.** Profile completeness meter, tracer status for the current year, past submissions, and the ability to view or edit any previous year's response.
- **UX polish.** Toast notifications, show/hide password and strength meter, live table filter, bulletin category chips and search, double-submit protection, "/" to focus search, sticky header, better mobile layout, and a colored outcomes chart with a year-over-year trend.

## Roster CSV import

Download the CSV template from the admin portal. Required headers are:

```text
lrn,full_name,email,batch_year,exit_level
```

Optional headers are `shs_strand` and `contact_no`. LRN values must be exactly 12 digits. `exit_level` must be `JHS_Completer` or `SHS_Graduate`. Imports are limited to 1,000 data rows and 2 MB; invalid rows and account conflicts are reported.

New imported accounts receive a random temporary password shown once to the admin. Share it privately with the graduate; the graduate must set a personal password on first sign-in. The plaintext temporary password is not stored in the database.

## Tracer, analytics, and reports

The annual tracer supports **Higher Education**, **Employment**, **Entrepreneurship**, **Middle-Level Skills / TESDA**, and **Unemployed / Seeking work**. Institution/provider and course/job details are revealed and required for the applicable exits. Alumni can update a response for the same year rather than creating duplicate records.

Staff dashboards include an SVG exit chart, response rates by batch/exit level/strand, strand-alignment rates, a batch/strand exit summary, CSV export, and a print-ready SGC/Division report. The database view `vw_exit_summary` groups classified outcomes by batch year, SHS strand, survey year, and K–12 exit.

## Data model

Authentication details are normalized in `users`. `alumni_profiles` stores LRN and graduate information; `tracer_responses` stores annual outcomes; `alumni_opportunities` stores scholarship, job, and reunion bulletins. On upgrades, the legacy `tracer_surveys` table is left in place and its existing data is copied into `tracer_responses` by the migration.

Alumni profiles are private by default. A graduate must opt in and an admin must approve publication before profile details appear in the alumni directory. Contact information and LRN are not displayed in the public directory.

Do not expose this starter installation to the public internet without production-grade account recovery, rate limiting, deployment secrets, backups, access controls, and a privacy review.
