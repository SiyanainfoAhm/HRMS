# CIRT Payroll: handover guide

This guide covers five jobs on the CIRT Payroll server:

1. Back up the database every day.
2. Take a full backup of the whole system.
3. Restore the database on the same server.
4. Move the whole system to a new server (from a full backup: settings move with it).
5. Install on a new server from the source code (settings written by a script that asks questions).

Each job is one PowerShell command.

---

## 1. What is in this package

| Folder / file | What it is |
|---|---|
| `scripts\cirt-backup.ps1` | Database backup (daily). |
| `scripts\cirt-full-backup.ps1` | Full backup: database, code, settings files (`.env`), IIS setup. Needed to move the system. |
| `scripts\cirt-restore.ps1` | Restore: the whole system on a new server, or only the database on the same server. |
| `scripts\cirt-new-env.ps1` | New settings files (`backend\.env`, `frontend\.env.local`) for a server installed from the source code. Asks the questions, makes the keys. |
| `settings-templates\` | The two settings files with every line explained, for anyone who prefers to fill them in by hand. |
| `source\` | The full source code of CIRT Payroll (Release 2 + hotfix 3), without passwords or keys. |
| `CIRT-Payroll-Server-Guide.pdf` | Start here: a map of what is stored where on the server, what each script does step by step, and a sheet to fill in the server details. |
| `SERVER-MAP.html` | The same as the PDF, to open in a browser (with Copy buttons for the commands). |
| `SHA256SUMS.txt` | Checksums of the scripts and this guide. |

Copy the `scripts` folder to the server, for example to `D:\CIRT-Scripts`.

---

## 2. Server details (fill in and keep in a safe place)

| Item | Value |
|---|---|
| Server name / IP address | ______________________ |
| Application folder | `D:\CIRT Payroll` (backend in `backend\`, frontend in `frontend\`) |
| IIS app pools | `CIRT Payroll API`, `CIRT Payroll Frontend` |
| Website address used by staff | ______________________ |
| PostgreSQL host and port | ______________________ (usually `127.0.0.1`, `5432`) |
| Database name | ______________________ |
| Database user | ______________________ |
| Database password | ______________________ |
| PostgreSQL superuser (`postgres`) password | ______________________ |
| Backend settings file | `D:\CIRT Payroll\backend\.env` |
| Frontend settings file | `D:\CIRT Payroll\frontend\.env.local` |

The backup and restore scripts never ask for the database password. They read it from `backend\.env`.
They ask for one password only: the PostgreSQL superuser password, when you move to a new server.
`cirt-new-env.ps1` (section 7) is the one script that asks for the database password, because it writes it into `backend\.env`.

---

## 3. Daily database backup

Open PowerShell as administrator and run:

```powershell
powershell -ExecutionPolicy Bypass -File D:\CIRT-Scripts\cirt-backup.ps1 -KeepDays 30
```

- **What it does:** saves `D:\CIRT-DB-Backups\cirt-payroll-<database>-<date-time>.dump`, checks the file, and deletes this script's backups that are older than 30 days.
- **Success message:** `Backup OK: ... (verified)`.

To run it automatically every evening at 9 pm, run this once as administrator:

```powershell
schtasks /Create /TN "CIRT Payroll DB backup" /SC DAILY /ST 21:00 /RU SYSTEM /TR "powershell -NoProfile -ExecutionPolicy Bypass -File D:\CIRT-Scripts\cirt-backup.ps1 -KeepDays 30"
```

Copy the backups to another disk or machine regularly. A backup that sits only on the server is lost with the server.

---

## 4. Full backup (whole system)

Take a full backup:

- once a month;
- before any big change;
- before moving to a new server.

Open PowerShell as administrator and run:

```powershell
powershell -ExecutionPolicy Bypass -File D:\CIRT-Scripts\cirt-full-backup.ps1 -Zip
```

It creates `D:\CIRT-FULL-BACKUPS\CIRT-FULL-<server>-<date-time>\` and a `.zip` of that folder. The folder contains:

- **The database:** checked after saving, with row counts recorded so the restore can compare.
- **The whole application folder:** includes `backend\.env`, `frontend\.env.local`, the installed packages (`vendor`, `node_modules`) and uploaded files.
- **The IIS setup:** app pools, sites, PHP (FastCGI) and proxy settings.
- **Background jobs:** any Windows services and scheduled tasks of the application.
- **`SYSTEM-INFO.txt`:** the PHP, Node.js and PostgreSQL versions and the PHP extensions in use. Use it to set up a new server.

The application keeps running during the backup.

> **Keep the full backup safe.** It contains the database password and the application keys (the `.env` files).
> Store it only where the server itself may be stored.

---

## 5. Restore the database on the same server

Use this to go back to an earlier backup, for example after a wrong bulk change.
Everything entered after that backup is lost.

```powershell
powershell -ExecutionPolicy Bypass -File D:\CIRT-Scripts\cirt-restore.ps1 -DatabaseOnly -Backup "D:\CIRT-DB-Backups\cirt-payroll-<database>-<date-time>.dump"
```

The script then does the following:

1. Asks you to type the database name to confirm.
2. Saves the current database first, in `D:\CIRT-DB-Backups\before-restore-...dump`.
3. Stops the app pools.
4. Restores the backup and checks it.
5. Starts the app pools again.

If anything fails, it puts the database back as it was.

`-Backup` can also be a full backup folder or `.zip`. In that case its database is used.

---

## 6. Move the system to a new server

### 6.1 Prepare the new server (once)

Install the same software as on the old server. The exact versions are in `SYSTEM-INFO.txt` inside the full backup.

| Software | Notes |
|---|---|
| Windows Server with IIS | Turn on IIS with these features: **CGI**, **IIS Management Scripts and Tools**, **IIS Management Console**. |
| IIS add-ons | Install the same add-ons as the old server: **URL Rewrite**, **Application Request Routing (ARR)**, and **iisnode** or **HttpPlatformHandler** (whichever the old server had). The restore script names any that are missing. |
| PHP | Same version as the old server (8.4.x). Use `php.ini` from the backup (`php\php.ini`), or turn on the same extensions. The script lists missing ones. |
| Node.js | Same major version as the old server. |
| PostgreSQL | Same or newer version. Note the `postgres` password you set during installation. |

### 6.2 Restore

1. Take a fresh full backup on the old server (section 4) and copy the `.zip` to the new server.
2. Stop staff from using the old server. Anything entered after the backup does not move.
3. On the new server, open PowerShell as administrator and run:

   ```powershell
   powershell -ExecutionPolicy Bypass -File D:\CIRT-Scripts\cirt-restore.ps1 -Backup "D:\CIRT-FULL-<server>-<date-time>.zip"
   ```

4. Type the `postgres` password when you are asked (the text stays hidden).
5. Read the checks. If any line says `[FAIL]`, nothing has been changed yet: fix that item and run the same command again.
6. Type `YES`.

The script then does the following:

1. Copies the application to `D:\CIRT Payroll`, together with its `.env` files.
2. Creates the database user (with the password from `backend\.env`) and the database.
3. Restores the database and compares the row counts with the backup.
4. Clears the Laravel caches.
5. Builds the frontend.
6. Sets up PHP in IIS, the app pools and the sites.
7. Gives the app pools access to the folders.
8. Recreates the Windows services and scheduled tasks.
9. Starts everything and checks that the sites answer.

At the end, `RESTORE DONE` means it worked. Below that, the script lists anything left to do by hand.

### 6.3 Options

| Situation | Add to the command |
|---|---|
| The new server has no `D:` drive | `-AppRoot "C:\CIRT Payroll"` |
| PostgreSQL is on another machine or port | `-DbHost <address> -DbPort <port>` |
| Use a different database name | `-DatabaseName <name>` |
| Another site (e.g. Default Web Site) already uses port 80 | `-StopConflictingSites` |
| PHP or PostgreSQL is not found automatically | `-PhpExe "C:\php\php.exe"`, `-PgBin "C:\Program Files\PostgreSQL\16\bin"` |
| Run again after fixing a problem | `-Force -ReplaceDatabase` |

### 6.4 After the restore

- **HTTPS:** import the site certificate on the new server, then select it in IIS Manager → site → Bindings.
- **Address:** point the website address (DNS) to the new server.
- **Server name changed?** If the website address uses a different name or IP, update these settings:
  - in `backend\.env`: `APP_URL`, `CORS_ALLOWED_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS`;
  - in `frontend\.env.local`: `API_URL`, and `COOKIE_SECURE` if HTTPS was added or removed.

  Then, in `D:\CIRT Payroll\frontend`, run `npm run build` and restart both app pools. The restore script prints the current values of these settings at the end.
- **Accounts:** if an app pool or service runs as a named Windows account, set its password. The script lists these.
- **Check:** log in, open Run Payroll and a payslip, and download one report.
- **Backups:** set up the daily backup on the new server (section 3).

---

## 7. New server from the source code (no full backup)

**Use section 6 whenever you can.** A full backup carries the settings files, so nothing has to be filled in,
and it also sets up IIS. Use this section only when there is no full backup, for example when the old server is lost
and only daily database backups (`.dump` files) remain.

### 7.1 Which settings a new server needs

The application reads its settings from two plain-text files. The source code has no settings files, on purpose:
they hold passwords and keys.

| File | Setting | What to put there |
|---|---|---|
| `backend\.env` | `APP_URL` | Address of the IIS site `CIRT Payroll API`, e.g. `http://127.0.0.1:8000` |
| `backend\.env` | `DB_HOST`, `DB_PORT` | Where PostgreSQL runs: `127.0.0.1`, `5432` on the same server |
| `backend\.env` | `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Database name, its login and that login's password (from the credentials sheet, section 2) |
| `backend\.env` | `CORS_ALLOWED_ORIGINS` | The website address staff type, e.g. `http://192.168.10.5:8081` |
| `backend\.env` | `SANCTUM_STATEFUL_DOMAINS` | The same address without `http://`, e.g. `192.168.10.5:8081` |
| `backend\.env` | `APP_KEY` | A secret key. Made by the script, or by `php artisan key:generate`. Never typed by hand. |
| `backend\.env` | `APP_ENV`, `APP_DEBUG`, `LOG_LEVEL`, `APP_TIMEZONE` | Fixed: `production`, `false`, `warning`, `Asia/Kolkata` |
| `frontend\.env.local` | `API_URL` | `APP_URL` followed by `/api/v1`, e.g. `http://127.0.0.1:8000/api/v1` |
| `frontend\.env.local` | `AUTH_SECRET` | A long random secret that protects logins. Made by the script. |
| `frontend\.env.local` | `COOKIE_SECURE` | `true` if staff use `https://`, `false` if they use `http://` |

Every other setting has a fixed value, already filled in by the script and in the templates.

### 7.2 Steps

1. Install the software of section 6.1 (IIS, PHP, Node.js, PostgreSQL).
2. Copy the code: `source\backend` to `D:\CIRT Payroll\backend`, and everything else in `source\` to `D:\CIRT Payroll\frontend`.
3. In `D:\CIRT Payroll\backend`, run `composer install --no-dev`. In `D:\CIRT Payroll\frontend`, run `npm ci`.
4. Write the settings files. Open PowerShell as administrator and run:

   ```powershell
   powershell -ExecutionPolicy Bypass -File D:\CIRT-Scripts\cirt-new-env.ps1 -CreateDatabase
   ```

   It asks, one at a time (press Enter to accept the value shown in brackets):

   1. the website address staff will type in the browser;
   2. the API address;
   3. the PostgreSQL server and port;
   4. the database name and database login;
   5. the database login's password (hidden, typed twice);
   6. with `-CreateDatabase`: the `postgres` superuser password (hidden, used only for this run) to create the login and an empty database.

   It then makes `APP_KEY` and `AUTH_SECRET`, tests the database login, writes both files, and runs `php artisan config:cache`.
   It never prints a password or key. If the files already exist it stops; add `-Force` to replace them (the old files are kept as `.before-<date>`, and their keys are reused).
5. Put the data in the empty database:
   - **your data**, from the latest daily backup:
     `powershell -ExecutionPolicy Bypass -File D:\CIRT-Scripts\cirt-restore.ps1 -DatabaseOnly -Backup "<latest .dump file>"`
   - **a brand-new, empty system:** in `D:\CIRT Payroll\backend`, run `php artisan migrate --force`, then `php artisan cirt:provision-payroll-admin` to create the administrator login.
6. In `D:\CIRT Payroll\frontend`, run `npm run build`.
7. **Set up IIS by hand:** the two app pools and sites (`CIRT Payroll API` pointing to `backend\public` with PHP FastCGI; `CIRT Payroll Frontend` for the Next.js app), using the same ports as in the addresses above. The IIS setup is not in the source code. Only a full backup carries it, which is why section 6 is easier.
8. Log in, open Run Payroll and a payslip, and download one report. Then set up the daily backup (section 3).

To fill the files in by hand instead of step 4, copy `settings-templates\backend.env.TEMPLATE.txt` to `D:\CIRT Payroll\backend\.env`
and `settings-templates\frontend.env.local.TEMPLATE.txt` to `D:\CIRT Payroll\frontend\.env.local`, and fill every line marked `<-- FILL`.

### 7.3 What is in `source\`

- `backend\`: Laravel API (PHP).
- `src\` and the files next to it: Next.js frontend. On the server it is in `D:\CIRT Payroll\frontend`.
- `database\sql\`: SQL files read by the Laravel migrations.

Passwords and keys are not in the source. They are only in the server's `.env` files and in full backups.

---

## 8. If something goes wrong

- **The script stops with `[FAIL]` during the checks:** nothing was changed. Fix that item and run it again.
- **The script stops with `RESTORE STOPPED` later:** it shows the reason. Fix it and run the same command with `-Force -ReplaceDatabase`. The folder that was there before is kept beside it, with `.before-restore-<date>` in its name.
- **Getting help:** send a screenshot of the PowerShell window, together with `SYSTEM-INFO.txt` from the backup.
