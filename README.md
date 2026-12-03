# SprintLedger Workspace

SprintLedger is a task-management workspace for contributors and administrators.
Its active application architecture is React, TypeScript, and Vite for the
frontend; a framework-free PHP REST API; and MySQL 8 for persistent data.

## Features

- Register and sign in through one shared authentication screen. Public
  registration always creates a contributor account.
- 15-minute JWT access tokens kept in React memory and seven-day rotating
  refresh tokens kept only in a host-only HttpOnly cookie. MySQL stores only
  refresh-token hashes; passwords use one-way password hashes.
- Create, view, update, assign, and delete tasks. Tasks include a title,
  description, status, priority, due date, and owner.
- Search tasks and filter by status, priority, owner (admins), and overdue
  status. The API applies filters before pagination and returns summary counts.
- Administrators can view all workspace tasks, assign tasks to contributors,
  view user and task summaries, and review the latest audit activity.
  Contributors can manage only their own tasks. PHP authorization checks the
  user's current database role.
- Request a password reset and set a new password with a short-lived,
  single-use token. Successful resets revoke existing refresh tokens.
- Local reset-email mode writes private `.eml` messages outside the project
  and web root. This mode is for local development and testing; it does not
  deliver email to an inbox.

## Active architecture and retained legacy files

Vite serves the React frontend at `http://127.0.0.1:5173` and proxies `/api`
requests to the PHP API at `http://127.0.0.1:8091`. PHP connects to MySQL 8
through PDO and prepared statements. The browser stays on Vite's origin, so
auth cookies are issued for that host and sent through the same-origin proxy.

The old Express/SQLite files (`server.ts`, `server/`) and `docker/` directory
are retained as inactive legacy/reference material. They are not required to
run SprintLedger. The default `npm run dev` command starts Vite only.

Gemini AI drafting, Query Lab, and Blueprint are not active application
features. Their old source or dependency references may remain in the
repository, but this README does not describe them as available features.

## Requirements

- Windows PowerShell
- Node.js supported by the Vite version in `package.json` and npm
- PHP 8.2 or newer with `pdo_mysql`, `curl`, and `mbstring` enabled
- MySQL Server 8 and a command-line client or MySQL Workbench

Check your PHP CLI configuration with `php.exe --ini` and `php.exe -m`.
The repository intentionally does not provide a portable `php.ini.example`:
PHP's extension directory depends on the local Windows installation. Create a
local, untracked root `php.ini` with the correct PHP `ext` directory and enable
`pdo_mysql`, `curl`, and `mbstring`. The root `php.ini` is ignored by Git.

## Database setup

1. In MySQL Workbench, create the `sprintledger` database using
   `utf8mb4` / `utf8mb4_unicode_ci`.
2. Create or select a restricted application account named
   `sprintledger_app` and grant it only the database permissions required by
   the application. Never use the MySQL root account in PHP.
3. With the database selected, execute `database/mysql_schema.sql`. This is
   the canonical fresh-install schema; it creates the roles, users, tasks,
   refresh-token, password-reset, rate-limit, and audit-log tables and seeds
   the roles. It already includes the password-reset tables, so a fresh
   installation does not need the migration separately.
4. For an existing installation that predates password reset, first make a
   database backup. Then select `sprintledger` and execute the additive
   `database/migrations/001_password_reset_tokens.sql` migration. It adds the
   reset-token and rate-limit tables without changing existing application
   records.

The SQL files select the database named `sprintledger`. For integration tests,
use a separate disposable database named `sprintledger_test`; never point a
test server or test runner at the development database. The canonical schema
uses `USE sprintledger`, so when preparing the test database, execute the
schema definitions against the selected test database rather than allowing
that `USE` statement to redirect the import.

## PHP environment configuration

`.env.example` documents the PHP settings, but PHP does not load that file.
Set process-scoped environment variables in each PowerShell window that runs
PHP. Use the restricted application account, not `root`.

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_NAME = 'sprintledger'
$env:DB_USER = 'sprintledger_app'

$dbPasswordSecure = Read-Host 'MySQL application password' -AsSecureString
$dbPasswordPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($dbPasswordSecure)
try {
    $env:DB_PASSWORD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($dbPasswordPointer)
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($dbPasswordPointer)
    $dbPasswordSecure.Dispose()
}

function New-ProcessSecret {
    $secretBytes = New-Object byte[] 48
    $randomGenerator = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $randomGenerator.GetBytes($secretBytes)
        [Convert]::ToBase64String($secretBytes)
    } finally {
        [Array]::Clear($secretBytes, 0, $secretBytes.Length)
        $randomGenerator.Dispose()
    }
}

$env:JWT_SECRET = New-ProcessSecret
$env:RESET_RATE_LIMIT_KEY = New-ProcessSecret
Remove-Item Function:\New-ProcessSecret

$env:APP_ENV = 'development'
$env:APP_URL = 'http://127.0.0.1:5173'
$env:MAIL_TRANSPORT = 'local'
$env:MAIL_FROM_ADDRESS = 'sprintledger@example.test'
$env:MAIL_FROM_NAME = 'SprintLedger Workspace'
$env:MAIL_LOCAL_OUTBOX = Join-Path $env:LOCALAPPDATA 'SprintLedger\MailOutbox'
```

`APP_URL` is the exact browser-facing origin. Authentication requests must
send that `Origin` plus the app's CSRF header. Plain HTTP cookies are allowed
only when `APP_ENV` explicitly marks development/testing and `APP_URL` is a
loopback origin. The refresh cookie is HttpOnly, host-only, SameSite=Lax, and
scoped to `/api/auth`; production always requires HTTPS and a Secure cookie.

The password and generated secrets are assigned to the current process
environment and are not printed by these commands. Keep the PowerShell window
open while using the PHP process. Set the same DB and JWT configuration in the
PHP server and any test runner that must communicate with it. `JWT_SECRET` and
`RESET_RATE_LIMIT_KEY` must each be at least 32 bytes; keep their actual values
out of source control.

Prepare the local outbox once. The script restricts it to the current Windows
user, SYSTEM, and local administrators, and requires a path under
`%LOCALAPPDATA%` outside the project:

```powershell
.\php-backend\scripts\prepare-local-mail-outbox.ps1
```

The local outbox contains reset links. Treat its `.eml` files as sensitive and
do not copy them into the repository or serve them from the web root.

For production, configure `APP_ENV=production`, set `APP_URL` to the exact
HTTPS frontend origin, choose `MAIL_TRANSPORT=postmark`, and set a valid
`POSTMARK_SERVER_TOKEN` only in the PHP server environment. The application
rejects insecure production reset-link origins. Email delivery is not
available until a real provider configuration is supplied.

## Create the initial administrator

The application owner creates the initial administrator through the existing
Windows CLI script, after setting the PHP environment variables above and
creating the local root `php.ini`:

```powershell
.\php-backend\scripts\create-admin.ps1
```

The script prompts for the administrator name, email, and password; password
input is hidden. It uses the restricted database account from the current
PowerShell process. Public registration cannot create an administrator, and
the CLI command refuses to create a second initial administrator.

## Run locally

In the first PowerShell window, set the PHP environment variables above and
start the PHP API:

```powershell
$phpExe = 'C:\Program Files\php-8.3.8\php.exe'
& $phpExe -c '.\php.ini' -S 127.0.0.1:8091 -t '.\php-backend\public' '.\php-backend\public\index.php'
```

The final argument is PHP's router script. It sends API paths to the front
controller in `public/index.php` while the development server is running.

In a second PowerShell window, install the npm dependencies and start Vite:

```powershell
npm.cmd ci
npm.cmd run dev
```

Open `http://127.0.0.1:5173`. The frontend sends API requests through the Vite
`/api` proxy to PHP. The PHP server should return a successful response at
`http://127.0.0.1:8091/api/health` when PHP and MySQL are available.

## Checks and integration tests

Available frontend checks:

```powershell
npm.cmd run lint
npm.cmd run build
```

PHP integration scripts are in `php-backend/tests/`. The HTTP integration
suites use a PHP test server on port `8092`, PHP cURL, and a disposable database
whose name ends in `_test`. The Admin API suite is stricter: its CLI connection
must use exactly `sprintledger_test`, and it accepts only
`http://127.0.0.1:8092` or `http://localhost:8092`. The test runner and HTTP
server must use the same isolated database. The authentication integration
runner also requires the same `JWT_SECRET` as the server. Do not use
`sprintledger`, production data, or the MySQL root account for tests.

The URL override variables are `AUTH_TEST_BASE_URL`, `TASK_TEST_BASE_URL`,
`RESET_TEST_BASE_URL`, and `ADMIN_API_TEST_BASE_URL`; each suite restricts the
target to its approved loopback URL on port 8092. HTTP suites that exercise
registration, login, refresh, or logout also require `APP_URL` in the test
runner to match the PHP server's expected frontend origin; tests send that
origin and the required CSRF header.

Run the focused Admin API suite from the project root with:

```powershell
php.exe -c .\php.ini .\php-backend\tests\admin-api-integration.php
```

Other suites can be run individually:

```powershell
php.exe -c .\php.ini .\php-backend\tests\jwt-unit.php
php.exe -c .\php.ini .\php-backend\tests\auth-cookie-unit.php
php.exe -c .\php.ini .\php-backend\tests\auth-integration.php
php.exe -c .\php.ini .\php-backend\tests\task-integration.php
php.exe -c .\php.ini .\php-backend\tests\admin-provisioning-integration.php
php.exe -c .\php.ini .\php-backend\tests\password-reset-integration.php
```

Suite-specific requirements verified from the test scripts:

- `jwt-unit.php` is a standalone CLI unit test; it does not connect to MySQL
  or require a running server.
- `auth-cookie-unit.php` is a standalone CLI check of cookie flags, HTTPS
  enforcement, and origin/CSRF guards; it does not connect to MySQL.
- `auth-integration.php` requires cURL, a port-8092 server, an `_test` database,
  `APP_URL`, and a configured `JWT_SECRET` in the runner matching the server's
  secret.
- `task-integration.php` requires cURL, a port-8092 server, and an `_test`
  database plus `APP_URL`. If an admin already exists, `TASK_TEST_ADMIN_EMAIL` and
  `TASK_TEST_ADMIN_PASSWORD` enable its admin-specific coverage; without those
  credentials, that portion can be skipped.
- `admin-api-integration.php` requires cURL, a port-8092 server, a restricted
  database account, exactly `sprintledger_test`, and `APP_URL`. Its stale-role check
  temporarily updates the test fixture user's role; if MySQL denies that
  update, the check is reported as skipped.
- `admin-provisioning-integration.php` connects to an `_test` database but
  does not require the HTTP server. The disposable database must start without
  an administrator; the suite invokes the existing CLI provisioning command.
- `password-reset-integration.php` requires cURL, an `_test` database, local
  mail transport (`MAIL_TRANSPORT=local`), a prepared private outbox specified
  by `MAIL_LOCAL_OUTBOX`, and a configured `RESET_RATE_LIMIT_KEY`. Its PHP
  server also needs the local development `APP_ENV`, `APP_URL`, and sender
  settings described above. Its runner also needs the same `APP_URL` so its
  registration and login requests pass the origin checks.

Test scripts clean up their own marked test records; do not interrupt a run
before its cleanup completes.

## Current limitations

- Refresh tokens are stored in a HttpOnly cookie; access tokens remain in
  memory. Replaying a revoked refresh token revokes all active refresh tokens
  for that account because this phase intentionally adds no token-family
  schema field.
- Local password-reset email is written to the private outbox, not delivered
  externally. Production delivery needs valid Postmark configuration.
- AI drafting and suggestions are disabled/not implemented in the active PHP
  API. Query Lab and Blueprint are not active UI features.
- Express/SQLite and Docker files are retained only as inactive legacy/reference
  material.
