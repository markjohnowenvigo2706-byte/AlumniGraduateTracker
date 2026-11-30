# JHS Completer & SHS Graduate Alumni Tracker

A PHP 8 and MySQL starter project for XAMPP. It includes a one-time first-admin setup, alumni registration and sign-in, editable alumni profiles, optional public directory visibility, and annual tracer surveys. Admin and guidance accounts can view graduate totals, tracer survey counts and the alumni directory.

## Run with XAMPP

1. Keep this folder under `C:\xampp\htdocs\`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Visit [http://localhost/phpmyadmin/](http://localhost/phpmyadmin/), select **Import**, choose this project's `database.sql`, and run the import. (For this workspace, the schema is already imported into XAMPP MariaDB on port `3307`.)
4. Open [http://localhost/JHS%20Completer%20%26%20SHS%20Graduate%20Alumni%20Tracking%20System/](http://localhost/JHS%20Completer%20%26%20SHS%20Graduate%20Alumni%20Tracking%20System/).
5. Create the first admin account using the **First admin** tab. Alumni can register using **Alumni registration**.

## MySQL connection

The connection uses PDO in `config.php`. The XAMPP defaults are:

```php
$dbHost = '127.0.0.1';
$dbPort = '3307';
$dbName = 'alumni_tracker';
$dbUser = 'root';
$dbPassword = '';
```

This workspace has another Windows MySQL 8 service using port `3306`, so its XAMPP MariaDB is running on port `3307`. On a normal XAMPP installation, you can use `3306` instead. Change the port, username, or password in `config.php` to match your local server. If you restart this workspace's XAMPP MariaDB, configure its MySQL port as `3307` in `C:\xampp\mysql\bin\my.ini`; do not stop the separate MySQL 8 service unless you know it is safe for other projects. The schema creates the database and tables when imported. Do not expose this starter installation to the public internet without adding production-grade account recovery, rate limiting, deployment secrets, backups, and a privacy review.

## Event-driven interactions

The sign-in and registration tabs respond to click events in `app.js`; PHP handles form submission events, validates input and persists changes using prepared statements. The tracer survey is unique per alumni account and survey year, so a graduate can update their response instead of creating duplicates.
