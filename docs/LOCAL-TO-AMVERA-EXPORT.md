# Export local Docker data for Amvera

1. Stop interacting with the local site during export (do not stop Docker).
2. Update the `local-docker` checkout and double-click `EXPORT-LOCAL-DATABASE.cmd`.
3. Wait for `SUCCESS`. By default, the archive is stored in `%LOCALAPPDATA%\MarleVox\Exports`, not the Git checkout.

Optional: `powershell -NoProfile -ExecutionPolicy Bypass -File scripts/export-local-database.ps1 -ContainerName lingvox-local-541c41611bd8-wordpress-1`.

The archive contains a full logical dump of the application MySQL database, the contents of WordPress uploads, and a manifest with SHA256 checksums. The database is read through mysqldump's consistent InnoDB snapshot; media is copied separately, so avoid concurrent changes during the export. There is no import, deployment, account modification, database deletion, or service restart. Temporary export files are removed. Do not commit, publish, or place the archive into a web-accessible directory; it contains private data and password hashes.

## Before cloud import

Back up existing Amvera MySQL and uploaded files first; verify the backup and the archive hashes. Confirm whether any cloud-only records must be retained. Import into an isolated database and validate counts/content and media before switching the application. Adapt WordPress URL values using a serialization-aware WordPress migration tool (do not blindly replace text in SQL); retain Amvera-specific environment configuration and secrets. Verify both demo accounts and messages, then wallets, bookings and profiles without sending real payments or messages. Full replacement may discard cloud-only records; do not overwrite the live database without explicit approval and a recovery plan.

This is a one-time export, not live bidirectional synchronization. No local or cloud database is accessed by the script until the owner runs it on the computer with Docker.
