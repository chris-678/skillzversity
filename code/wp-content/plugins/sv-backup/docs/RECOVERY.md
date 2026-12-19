# SV Backup — recovery runbook

Backups live in `wp-content/uploads/sv-backups/` as
`sv-backup-YYYYMMDD-HHMMSS-<random>.zip` (older backups without the
random suffix remain valid). Each ZIP contains `database.sql`,
`wp-content/` files (themes, plugins, mu-plugins, loose files, and
uploads only when enabled) and `manifest.json`. **`wp-config.php` is
never included or overwritten** — credentials, salts and the table
prefix stay exactly as they are on the server.

## Restore from WP-CLI (headless / site down)

```bash
wp sv-backup list                                  # see restore points
wp sv-backup restore sv-backup-20261219-003219-a1b2c3d4.zip --scope=both --yes
```

- `--scope=db` replays `database.sql` statement-by-statement.
- `--scope=files` extracts `wp-content/` entries back into place.
- `--scope=both` (default) does both. Omit `--yes` to get a
  confirmation prompt instead.
- A **pre-restore safety backup is always created first**; if it
  fails, the restore aborts before touching anything. The success
  message names the safety backup — restoring it undoes the restore.

## Restore from wp-admin

Tools → SV Backup → pick a restore point → choose scope → type
`RESTORE` → Restore. Same engine, same safety backup.

## After any restore

1. Verify `wp-config.php` table prefix and salts still match the
   restored database (they were not overwritten).
2. Visit Settings → Permalinks and Save once if pretty URLs 404
   (rewrite rules live in the restored DB; Apache `.htaccess` is a
   server file, not part of the backup).
3. Log in as admin and spot-check: home page, one course page, the
   learning player as an enrolled student, and one certificate URL.
4. Check Tools → SV Backup shows the restore in the last-activity log.

## If WordPress will not boot at all

1. Restore `wp-content/` from the ZIP by hand (unzip over the
   existing `wp-content/`, keeping `uploads/sv-backups/`).
2. Import `database.sql` with your host's MySQL tool or
   `mysql < database.sql` using the credentials in `wp-config.php`.
3. Then run the "After any restore" checks above.

## Notes

- The backup store ships `.htaccess` deny rules; on servers that
  ignore `.htaccess` (e.g. plain nginx without a matching location
  rule) also block web access to `uploads/sv-backups/` at the server
  level. Random filename suffixes make URLs unguessable but are not
  a substitute for access control.
- Retention keeps the newest N backups (Settings → Retention);
  pre-restore safety backups count toward N.
