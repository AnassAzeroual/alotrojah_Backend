-- AlOtrojah — allow platform-wide announcements (no group).
--
-- WHY: announcements.group_id is currently NOT NULL with a FK to groups, but
-- the API stores audience=all/teachers/manager announcements with no group.
-- The result on production is a 500 "Column 'group_id' cannot be null".
--
-- CI/CD: the same change now ships as migration
-- 20261129120000_announcements_group_id_nullable.sql and is applied
-- automatically by deploy.php?action=migrate (via the exact-statement
-- allowlist in MigrationSafetyPolicy).
--
-- Use this file as the manual/offline fallback, e.g. when the app's DB user
-- has no access (such as local alotrojah_bootstrap). Apply after a backup.
-- Idempotent: re-running it is harmless.

ALTER TABLE `announcements`
    MODIFY `group_id` BIGINT UNSIGNED NULL DEFAULT NULL;
