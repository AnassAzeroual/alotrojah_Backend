# AlOtrojah security audit — 2026-11-29

Authorized white-box review and local exploitation of the AlOtrojah platform
(`alotrojah_Backend` + `alotrojah_Frontend`), followed by fixes and a re-test.

- **Method:** full source review of the native PHP backend and Angular client,
  then a live exploit suite against a local copy of the demo database
  (no production data touched).
- **Verification:** 69 post-fix checks (66 pass; 3 were test-data artifacts —
  the demo data contains only a legacy shared season, and one status value was
  read from the parsed body instead of the HTTP response).

## Confirmed vulnerabilities (before fixes)

### Critical

1. **Account takeover / broken access control — `PATCH /v1/users/{id}`**
   `UserController::update` had no role check for non-self edits. Any
   authenticated user, including a student, could set another user's password
   (and role) and then log in as them.
   - Evidence: student PATCH on the demo admin with a new password → `200`;
     login as `admin@demo.alotrojah.ma` with the attacker-set password → success.
   - Fixed: self-only edits for students/teachers; supervisors only for
     non-admin users in their center; admins otherwise. Admin/board roles are
     admin-only.

2. **Privilege escalation — supervisor could create a `board` user**
   (`POST /v1/users`). Board accounts have platform-wide read scope. A
   supervisor could create one (setting its password), log in, and see all
   centers.
   - Evidence: supervisor create `board` → `201`; board login returned both
     demo centers.
   - Fixed: non-admins may not create or assign `admin`/`board`.

3. **SQL injection — `PUT /v1/exams/{exam}/question-weights`**
   `ExamQuestionController::reweight` interpolated `weights[].id` directly into
   an `IN (...)` clause; no authorization check existed either. An error-based
   payload leaked the MySQL version through the 500 response (`~8.4.3`).
   - Fixed: ids are integer-cast and validated; staff + center scope enforced;
     error responses no longer expose server details.

4. **Arbitrary teacher deletion — `POST /v1/users/{user}/replace`**
   No role check at all; any authenticated user could delete a non-admin user
   and reassign their groups/history.
   - Fixed: admin-only (matches the frontend route) and same-center replacer.

### High

5. **IDOR on pupil data (read + write)**
   Any student could read other pupils' dashboards, weekly progress, final
   grades, term breakdowns, printable reports, profiles, exam briefs, exam
   records, session scores, weekly followups, attendance, weekly goals, and
   plans via:
   `/dashboard/{season,weekly,final}`, `/term-results/breakdown`,
   `/reports/{term,season}`, `/students/{id}`, `/students/{id}/exam-brief`,
   `/sessions/{id}/scores`, `/students/{id}/weeks/{w}/followup`,
   `/attendance/{id}`, `/exams/{id}`, `/weekly-goals`, `/term-plans/{id}`,
   `/weekly-goals/{id}`.
   - Fixed with a central policy (`canAccessStudent`): admin/board → any;
     supervisor/teacher → same center; student → self only.

6. **Cross-center mark tampering — `POST /scores/bulk`, `POST /attendance/bulk`**
   Teachers could write marks/attendance for sessions in any center, with no
   group-ownership check.
   - Fixed (`canEnterMarksForGroup`): admin any, supervisor own center, teacher
     own/co-taught group or an active redeemed delegation; always center-scoped.

7. **Exam integrity — `PUT/DELETE /v1/exams/{id}`, exam-question CRUD**
   Students could edit/delete any exam and questions; students could also read
   any exam. Exam questions had no authorization at all.
   - Fixed: staff-only writes with center scope; reads follow the pupil policy.

8. **Announcement abuse — `POST /v1/announcements`**
   Students could publish platform-wide announcements; teachers could too.
   Reading an announcement ignored audience/visibility.
   - Fixed: staff-only publishing; `all`/`manager` audiences admin-only;
     `my_students` requires owning/co-teaching the group; `show()` applies the
     same audience rules.

9. **Notification-log PII / tampering — `/v1/notifications/{id}`**
   Any student could read a log (recipient phone + message) and delete it.
   - Fixed: staff-only; admin any, supervisor same center as sender, otherwise
     sender-only.

10. **Calendar and season tampering by pupils**
    `PATCH /terms/{id}`, `/weeks/{id}`, `/sessions-cal/{id}`, and
    `PATCH/POST /seasons/{id}` allowed any same-center authenticated user
    (students included). Session listing also leaked every center's sessions.
    - Fixed: admin/supervisor only for calendar/season writes; session/week/term
      reads center-scoped; students limited to their own group's sessions.

11. **Destructive actions across centers**
    Supervisors could delete non-admin users/students and seasons outside their
    center; student reads/edits were also unscoped in several endpoints.
    - Fixed: same-center checks on destroy/replace/update; students self-only.

12. **Rate-limit bypass — spoofed `X-Forwarded-For`**
    `Request::ip()` trusted client headers, so rotating `X-Forwarded-For`
    bypassed login throttling.
    - Fixed: `REMOTE_ADDR` by default, optional `TRUST_PROXY=true`; two windows
      (per-IP and per-account) with `Retry-After`; 10/min per account.

13. **Unrestricted file upload — `POST /v1/appearance/{kind}`**
    Any extension/content was accepted; an uploaded `.html` was served as
    `text/html` from the API origin (stored XSS/phishing; RCE if a docroot were
    ever misconfigured).
    - Fixed: 2 MB limit, `getimagesize` + MIME allowlist (JPEG/PNG/WebP/GIF),
      server-generated extension.

### Medium

14. **CORS:** unknown origins received `Access-Control-Allow-Origin: *` together
    with `Allow-Credentials: true`. Fixed: only configured origins are echoed,
    with `Vary: Origin`.
15. **Error leakage:** 500 responses exposed SQLSTATE/DB details. Fixed:
    generic 500 in production, details only when `APP_DEBUG=true`, logged
    server-side.
16. **Deployment seed defaults:** `deploy.php?action=migrate` created
    `admin@example.org` / `password123` on a fresh DB, and the deploy token was
    accepted in the URL. Fixed: explicit `action=seed` + explicit email and
    ≥12-char password; token only via `X-Deploy-Token` header.
17. **Validator bug:** `max:30` compared numeric-looking strings numerically, so
    phone numbers like `+212...` failed (and some string fields were misread).
    Fixed: numeric comparisons only for `integer`/`numeric` rules.
18. **Host-header injection:** appearance asset URLs were built from the request
    `Host`/`X-Forwarded-Proto`. Fixed: configured `APP_URL` only.
19. **Session lifetime:** refresh tokens could renew forever. Fixed:
    `auth_time` claim capped by `JWT_REFRESH_TTL` (default 14 days).
20. **Missing hardening:** no `Cache-Control: no-store` on JSON, no CSP/HSTS/
    referrer/permissions headers, runtime dirs `0777`, non-atomic rate-limit
    counters, directory listing possible. All addressed.
21. **Schema mismatch:** `announcements.group_id` is `NOT NULL` with a FK, but
    global announcements have no group (500). Code now writes `NULL`; the fix is
    an allowlisted migration applied by `action=migrate` (manual SQL fallback
    included), see the deployment steps below.

## Migration test (local, before production)

- `alotrojah_demo` was reset to the pre-patch state: `announcements.group_id`
  back to `NOT NULL`, migration record removed (16 announcement rows, 0 NULLs).
- The real `deploy_script/migrate.php` path applied
  `20261129120000_announcements_group_id_nullable`:
  - column became nullable (`IS_NULLABLE=YES`),
  - `fk_ann_group` foreign key preserved,
  - announcement row count unchanged (16),
  - checksum stored in `schema_migrations`.
- Re-running the migrator skipped all 5 migrations (idempotent).
- A local `Build-Zip.php` run produced a 62-file archive containing the new
  migration; `deploy.php` is not shipped in the archive (uploaded separately by
  the workflow).

## Production preflight before the first deploy

The migrator executes every pending migration file. If production already has
the schema for the four earlier migrations but has never recorded them, the two
`ALTER TABLE ... ADD COLUMN` files would fail on duplicate columns and the new
migration would not run. Check in phpMyAdmin first:

```sql
SELECT `version`, `applied_at` FROM `schema_migrations` ORDER BY `version`;
```

- **All four 20261107/20261108 versions listed:** push applies only the new
  migration. Nothing else to do.
- **`schema_migrations` missing/empty:** check whether the schema objects
  already exist:

```sql
SHOW TABLES LIKE 'session_notes';
SHOW TABLES LIKE 'group_teachers';
SHOW COLUMNS FROM `groups` LIKE 'schedule_days';
SHOW COLUMNS FROM `academic_seasons` LIKE 'sessions_per_week';
```

For each object that already exists, baseline its migration record; leave the
missing ones pending so the migrator creates them:

```sql
CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` varchar(191) NOT NULL,
    `checksum` char(64) NOT NULL,
    `applied_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insert only the versions whose tables/columns already exist.
INSERT IGNORE INTO `schema_migrations` (`version`, `checksum`) VALUES
('20261107233000_session_notes',              '10b4d9351f2a0c9c7c943b37a5bbf555f1e96310aa3122bc3eedc9caef9257e0'),
('20261107234500_group_teachers',             '2cbc2cc5f96ac3988c957d41b2396e4682d0f67d8383248dd45024066dfd17a1'),
('20261108000000_groups_schedule_days',       '4028edfa1679572dc00f67e86bc69a09188778e55dd4764b377f325f4bf6f80e'),
('20261108001000_season_sessions_per_week',   '7b458721815d99fc2b85a0a1c5bbf28bd903a997e9d533113e31d358b3cfe801');
```

If the database is genuinely fresh/empty, skip the baseline — the push runs all
five migrations safely.

## First admin bootstrap (fresh database only)

There is deliberately no public admin registration, and the old
`admin@example.org` / `password123` seeding is removed. **Existing admins are
unaffected**; this only matters for a fresh database. Two supported paths:

- **CI/CD (recommended):** GitHub → Actions → *Deploy Backend v2* →
  *Run workflow* → set `seed_admin=true`. Requires repository secrets
  `SEED_ADMIN_EMAIL`, `SEED_ADMIN_PASSWORD`, optionally `SEED_ADMIN_NAME`.
  The workflow sends the values in the POST body (never the URL); `deploy.php`
  seeds only when **zero admins exist** and refuses passwords shorter than 12
  characters.
- **CLI:** `php deploy_script/seed-admin.php --email=... --password='...'`.

After the first admin exists, use the app's Users screen to create more admins
(only admins see the admin/board role options).

## Deployment actions required (production)

1. **Back up the database.**
2. The `announcements.group_id` widening is now migration
   `20261129120000_announcements_group_id_nullable.sql`; the CI/CD deploy
   workflow applies it automatically through `deploy.php?action=migrate`
   (allowed by the exact-statement exception in `MigrationSafetyPolicy`).
   Manual fallback: `docs/production-sql/20261129_announcements_group_nullable.sql`.
3. Deploy the backend. `action=migrate` no longer seeds a default admin; for a
   fresh database use the manual workflow run with `seed_admin=true` (see
   above), or run `seed-admin.php` via CLI. Seeding is skipped when any admin
   already exists.
4. Confirm production `.env`: `APP_DEBUG=false`, strong `JWT_SECRET`, and
   `TRUST_PROXY=true` **only** if the origin is exclusively reachable through
   Cloudflare/your proxy. Otherwise leave it false.
5. Deploy the frontend build.
6. Rotate production DB/JWT credentials if the old `alotrojah_verify_dump.sql`
   or `OLD_Backend.zip` were ever reachable from the web root.
7. Keep `alotrojah_verify_dump.sql`, `OLD_Backend.zip`, and the root
   `authz.php` debug script out of any served directory (ideally delete them).

## Accepted / residual risks

- **Center-level staff scope:** teachers can still read/edit pupils across their
  own center in several legacy flows (student list/detail, exams, results,
  plans, goals) because the existing UI treats teachers as center-level staff.
  Tighten to group-level if policy requires.
- **Delegation UI:** tokens are honored for bulk mark entry after redemption,
  but the workspace page still requires group membership; a delegated teacher
  cannot use the workspace. This is a functional gap, not an exposure (fails
  closed).
- **Frontend token storage:** AES-encrypted `sessionStorage` with a bundled key
  is obfuscation, not XSS protection. A strict CSP on the frontend host is the
  strongest mitigation.
- **Demo data:** demo accounts use `password123`; never import the demo dump into
  production.
- **JWT algorithm:** header `alg` is ignored and signatures are always verified
  as HS256 (good); keep `JWT_SECRET` ≥32 random bytes.

## Files changed

Backend: `BaseController`, `UserController`, `StudentController`,
`ExamController`, `ExamQuestionController`, `ScoreController`,
`AttendanceController`, `CalendarController`, `SeasonController`,
`AnnouncementController`, `NotificationController`, `DashboardController`,
`ReportController`, `TermBreakdownController`, `TermPlanController`,
`WeeklyGoalController`, `DelegationController`, `ScoringModuleController`,
`AppearanceController`, `GroupController`, `AuthController`; `Config`,
`Request`, `Router`, `Response`, `Security`, `JWT`, `Validator`,
`MigrationSafetyPolicy`; `RateLimiterMiddleware`; `public/index.php`,
`public/.htaccess`; `.github/workflows/deploy-backend.yml`;
`deploy_script/deploy.php`, `deploy_script/seed-admin.php`;
`database/migrations/20261129120000_announcements_group_id_nullable.sql` and
`database/migrations/README.md`;
`docs/production-sql/20261129_announcements_group_nullable.sql`.

Frontend: `users/user-detail.page.ts` and `.html` (hide admin/board options for
non-admins).
