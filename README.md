# CHMS — Community Healthcare Management System

PHP 8 + MariaDB (XAMPP) web application for a community clinic. It covers patient registration, doctors, appointments, consultations, prescriptions, laboratory, billing, payments, medicine inventory, reports, users/roles and audit logs, plus a patient portal.

Architecture: **Browser → Apache (XAMPP) → PHP application + REST API → MariaDB**, with file storage (`uploads/`). Secrets live in a private folder outside the web root; encrypted backups in a separate backup folder.

---

## 1. Install on XAMPP

### Windows (presentation laptop)
Follow `INSTALL.md` in the release folder (one level above this `chms` folder). In short:
1. Install XAMPP 8.2 and start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Double-click `setup\setup.bat` (or run `setup\setup.bat install --app-folder chms --db-name chms`).
   It shows the exact folder, URL, database and accounts it will create, and changes nothing until you type `YES`.
3. Optional synthetic demo data: `setup\setup.bat seed-demo` (same options).
4. Open the URL printed by setup and sign in with the credentials it wrote to your private folder.
5. HTTPS, backups and scheduled jobs: see sections 5 and 6 (all through `setup\setup.bat`).

Setup is **create-only**: if the folder, database or any of its accounts already exists, it stops without
changing anything. It never drops or re-imports a database. Do not import SQL files by hand.

### Linux
Not covered by the setup (Windows/XAMPP is the client target).

## 2. Demo accounts (only after `seed-demo`)

Each installation gets its **own random passwords**, written to `demo-credentials.txt` in the private folder
shown by setup (outside the web folder). There is no shared or published demo password.

| Username | Role | What to show |
|---|---|---|
| `admin` | System Administrator | Users, roles matrix, audit logs, system health. **MFA is mandatory** — first login shows a setup key for Google/Microsoft Authenticator. No clinical access (least privilege). |
| `manager` | Clinic Manager | Reports, employees, doctors, archive patients |
| `dr.santos` | Doctor | Today's queue, consultation, diagnosis, lab request, prescription |
| `dr.reyes` | Doctor (Pediatrics) | Cannot edit Dr. Santos' consultations |
| `nurse.grace` | Nurse | Check-in, vital signs, encode lab results + file upload |
| `frontdesk` | Receptionist | Register patient, book appointment (uses the API) |
| `pharmacist` | Pharmacist | Dispense prescription (stored procedure + transaction), inventory |
| `cashier` | Cashier | Generate bill from consultation, record payment |
| `juan.patient` | Patient | Patient portal: own records only, book/cancel own appointment |

Lost access to the admin authenticator? On the server: `php tools/admin_cli.php reset-mfa admin`
Other console commands: `unlock <user>`, `reset-password <user>`, `check`.

## 3. Suggested presentation flow (≈10 min)

1. **Receptionist** → Patients → Register patient (try a bad phone/email: client- and server-side validation) → Book appointment (slots come from `GET /api/doctors/{id}/slots`).
2. **Nurse** → Appointments → *Check in* → *Record vitals*.
3. **Doctor** → Start consult → findings + ICD-10 diagnosis → request CBC → write prescription (allergy warning shows).
4. **Nurse** → Laboratory → encode result, attach PDF (try uploading a `.php` renamed to `.pdf` → rejected by MIME check).
5. **Pharmacist** → Prescriptions → *Dispense* Rx-5 (stock is deducted in one transaction). Then try Rx-4: Losartan needs 60 but only 45 are in stock → nothing is dispensed (rollback).
6. **Cashier** → Billing → Generate bill (fee + labs + medicines), Senior/PWD discount, record GCash payment.
7. **Manager** → Reports → date range, print, CSV export.
8. **Admin** → wrong password 5× on another account → lockout → Audit Logs shows `LOGIN_FAILED` / `ACCOUNT_LOCKED` → Users → Unlock. Roles & Permissions shows the access-control matrix. System Health shows disk, DB, backups, logs.
9. Security demos: open `http://localhost/chms/config/config.php` or `/uploads/` → **403**. Log in as `juan.patient` and open `/chms/api/appointments/5` (another patient's appointment) → 404 (ownership check). Wait 15 min idle → automatic logout.
10. **Backup → Delete → Restore → Verify** (section 6).

## 4. Requirement map

| Requirement | Where it is |
|---|---|
| PK, FK, 1:N, M:N, constraints | `../database/01_schema.sql` — e.g. `role_permissions`, `consultation_diagnoses`, `prescription_items` are M:N; CHECK constraints on prices, stock, vitals |
| 3NF | Lookups split out (`specializations`, `diagnoses`, `lab_tests`, `roles`); bill totals are computed by `v_bill_summary`, not stored; patient/doctor of a consultation come through `appointments` |
| Transactions | `sp_record_payment`, `sp_dispense_prescription`, `sp_generate_bill`; PHP `beginTransaction()` in consultations, prescriptions, doctor schedules, stock adjustments, booking (row lock) |
| Views | `v_doctors`, `v_appointment_details`, `v_consultation_details`, `v_bill_summary`, `v_low_stock_medicines`, `v_expiring_medicines`, `v_daily_revenue`, `v_doctor_workload`, `v_top_diagnoses`, `v_user_accounts` |
| Stored procedures | `sp_record_payment`, `sp_dispense_prescription`, `sp_generate_bill`, `sp_search_patients`, `sp_summary_report` |
| Triggers | audit log append-only, patients cannot be hard-deleted, terminated employee → account disabled, DB-level audit of medical-record updates, patient code generation |
| DB least privilege | `chms_app` (no DROP/ALTER, no DELETE on clinical/audit tables), `chms_report` (views only), `chms_backup` (dump only) |
| RBAC | `roles`, `permissions`, `role_permissions`; checked on every page/API call with `require_perm()` / `can()` |
| Password policy | 12+ chars, complexity, no username, history of 5, expiry 90 days, bcrypt — `includes/security.php` |
| Lockout | 5 failed attempts → 15 min lock — `login.php` |
| MFA | TOTP (RFC 6238) mandatory for System Administrator and any role holding `users.manage`, optional for others; a signed-in user whose role or permissions change into an MFA role must enter a fresh code — `mfa.php`, `includes/totp.php`, `require_login()` |
| Session | 15-min idle timeout, ID regeneration, HttpOnly + SameSite=Strict (+ Secure on HTTPS), browser binding — `includes/auth.php` |
| Audit trail | `audit_logs`: login/logout/failed login, password changes, account create/deactivate, every patient-record view, record changes, payments, permission changes, denied access |
| Sensitive data | PhilHealth no. and MFA secrets encrypted with AES-256-GCM; masked by default, reveal is permission-gated and logged |
| SQL injection | PDO prepared statements everywhere, native prepares |
| XSS | `e()` output escaping, strict Content-Security-Policy (no inline scripts) |
| CSRF | token on every form and `X-CSRF-Token` header on API writes |
| Broken access control | permission checks + ownership checks (doctor only edits own consultations, patient only sees own data) |
| Insecure uploads | size limit, real MIME check (finfo), whitelist, random filename, `uploads/` blocked from web, served through `download.php` after auth |
| API | `api/index.php` — see section 7 |
| Responsive UI, dashboard, tables, search/filter | `assets/css/style.css`, `assets/js/app.js` |

## 5. HTTPS (encryption in transit)

`setup\setup.bat https --app-folder chms`, restart Apache, then `setup\setup.bat https-activate --app-folder chms` and,
for browsers, `setup\setup.bat trust-cert --app-folder chms` (adds this install's CA to your Windows user's trusted roots;
compare the fingerprint in the Windows prompt). The CA is limited to `localhost`/`127.0.0.1`/`::1` and its private key is
deleted after it signs the one `localhost` certificate. After activation HTTP pages redirect to `https://localhost/...`,
HTTP form posts are refused, and the session cookie is `Secure; HttpOnly; SameSite=Strict`. Details: `INSTALL.md`.

## 6. Backup, restore and verification

**Policy:** weekly full backup (Sunday 01:30), daily incremental (Mon–Sat 01:30), weekly restore test (Sunday 03:00), monitor every 15 minutes, newest 5 weekly chains kept. Everything is AES-256 encrypted with this install's `backup.key`; every step has an HMAC-signed manifest (row counts, checksums, files, recovery point).

```
setup\setup.bat enable-binlog --app-folder chms        (once; then restart MySQL)
setup\setup.bat backup-full --app-folder chms
setup\setup.bat backup-incremental --app-folder chms
setup\setup.bat backup-verify --app-folder chms        (restores into a temporary MariaDB and compares)
setup\setup.bat export-recovery-kit --app-folder chms --to E:\CHMS-kit
setup\setup.bat schedule --app-folder chms             (the four Windows tasks above)
setup\setup.bat monitor --app-folder chms
```

### Live demo: Backup → Change → Incremental → Verify → Restore elsewhere
1. `backup-full`, then book an appointment in the app, then `backup-incremental`.
2. `backup-verify` shows every comparison and the recovery point.
3. On a spare XAMPP (or a second MariaDB): `restore --chain <chain folder> --backup-key E:\CHMS-kit\backup.key --restore-uploads <new folder> --restore-private <new folder>`; the booked appointment, the uploaded files and the encrypted PhilHealth numbers are all there.

The System Health page shows the backup status and the newest backups. Suggested DR targets: **RPO 24 h** (daily incremental), **RTO 2 h** (reinstall XAMPP and the release, restore, verify).

## 7. REST API

Base: `/chms/api/` — uses the same login session; write requests need header `X-CSRF-Token` (value in `<meta name="csrf-token">`). JSON in, JSON out.

| Method | Endpoint | Permission |
|---|---|---|
| GET | `/api/me` | any logged-in user |
| GET | `/api/stats` | appointments.view |
| GET | `/api/doctors`, `/api/doctors/{id}/slots?date=YYYY-MM-DD` | appointments.view / portal.self |
| GET | `/api/patients?search=`, `/api/patients/{id}` | patients.view |
| POST | `/api/patients` | patients.create |
| PUT | `/api/patients/{id}` | patients.edit |
| GET | `/api/appointments?date=&doctor_id=&status=&q=&all=1`, `/api/appointments/{id}` | appointments.view (patients: own only) |
| POST | `/api/appointments` `{patient_id, doctor_id, appointment_date, appointment_time, reason}` | appointments.manage (patients: for self) |
| PUT | `/api/appointments/{id}` `{status}` or `{appointment_date, appointment_time}` | appointments.manage |
| DELETE | `/api/appointments/{id}` (cancels — soft delete) | appointments.manage (patients: own upcoming) |
| GET | `/api/medicines?search=&low=1` | medicines.view |
| PUT | `/api/medicines/{id}` `{adjust, reason}` | medicines.manage |

Status codes: 200/201 OK, 401 not logged in, 403 forbidden, 404 not found, 409 conflict (slot taken), 419 bad CSRF token, 422 validation error.
Pretty URLs need `mod_rewrite` (on by default in XAMPP); otherwise use `/chms/api/index.php?route=appointments/5`.

## 8. Folder layout
```
chms/
  *.php            pages (one per module)
  api/             REST API
  includes/        bootstrap, db, auth/RBAC, security, audit, TOTP, layout   (web-blocked)
  config/          config.php defaults + private-path.php (where the private folder is; no secrets)  (web-blocked)
  assets/          css, js
  scripts/         README only: backups and monitoring now run from setup.bat   (web-blocked)
  tools/           admin_cli.php (console only)                              (web-blocked)
  uploads/ logs/ backups/  (backups/ is unused: backups go to the separate backup folder)  (web-blocked)
```

## 9. Before real use
- Setup generates unique database passwords, the `encryption_key` and the `backup.key` for each installation, in the private folder. Never copy them between installs. Keep the recovery kit (`export-recovery-kit`) off the laptop: without `backup.key` the backups cannot be read.
- Give MySQL `root` a password.
- Keep `'debug' => false`; run `https` + `https-activate`.
- Copy the backup folder to a second disk / NAS regularly and keep one copy off-site.

## 10. Troubleshooting
- **"Cannot connect to the database"** — MySQL not started, or setup not finished (run `setup\setup.bat status`).
- **"not installed yet, or its private folder is not readable"** — the private folder named in `config/private-path.php` was moved or its permissions changed.
- **CSS missing / 404 on API** — folder must be `htdocs/chms`; if you renamed it, set `'base_url' => '/yourname'` in config.
- **403 on every page** — `AllowOverride` must be `All` for htdocs (XAMPP default).
- **Upload or log errors on Linux** — `sudo chown -R daemon:daemon logs uploads backups`.
- **MFA codes rejected** — phone clock must be correct (set to automatic time).
