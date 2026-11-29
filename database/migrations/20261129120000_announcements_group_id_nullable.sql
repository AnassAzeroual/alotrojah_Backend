-- Allow platform-wide announcements (audience = all / teachers / manager),
-- which carry no group. The column was created NOT NULL with a FK to groups,
-- but the API writes NULL for non-group audiences (global announcements).
--
-- This is the one reviewed exception to the additive-only migration policy:
-- widening NOT NULL -> NULL is non-destructive and idempotent.
-- MigrationSafetyPolicy allowlists this exact statement. Manual fallback:
-- docs/production-sql/20261129_announcements_group_nullable.sql.
ALTER TABLE `announcements`
    MODIFY `group_id` BIGINT UNSIGNED NULL DEFAULT NULL;
