# SV Backup

Manual and scheduled ZIP backups of the database and `wp-content`,
with restore points. Replaces UpdraftPlus/Duplicator routine use.

- Admin: Tools → SV Backup (run, download, delete, restore).
- WP-CLI: `wp sv-backup run` · `wp sv-backup list` ·
  `wp sv-backup restore <file> [--scope=db|files|both] [--yes]`.
- Recovery procedure: [docs/RECOVERY.md](docs/RECOVERY.md).

`wp-config.php` is never included or overwritten. Backup filenames
carry a random suffix so they cannot be guessed from the clock.
