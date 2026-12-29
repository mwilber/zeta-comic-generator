#!/bin/bash
# CLI entry point: safe from any working directory, including cron and SSH.
set -euo pipefail
umask 077
export PATH="${PATH:-/usr/bin:/bin}:/usr/local/bin:/opt/homebrew/bin"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd -P)"
SOURCE_DIR="${SOURCE_DIR:-$(dirname "$SCRIPT_DIR")}"
OUT_DIR="${OUT_DIR:-$HOME/zcg-backups}"
PHP_BIN="${PHP_BIN:-php}"
MYSQLDUMP_BIN="${MYSQLDUMP_BIN:-mysqldump}"
SITE="${SITE:-site}"
WORK_DIR=''
LOCK_DIR=''
fail() { echo "ERROR: $*" >&2; exit 1; }
cleanup() {
  [ -z "$WORK_DIR" ] || rm -rf -- "$WORK_DIR"
  [ -z "$LOCK_DIR" ] || rmdir -- "$LOCK_DIR"
  :
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP
case "${1:-}" in
  --help) echo 'Usage: [SOURCE_DIR=/site] [OUT_DIR=/private/output] [SITE=prod] backup.sh [--dry-run|--check-db]'; exit 0 ;;
  ''|--dry-run|--check-db) ;;
  *) fail 'unknown argument (use --help)' ;;
esac
[ "$#" -le 1 ] || fail 'too many arguments'
[[ "$SITE" =~ ^[A-Za-z0-9_-]+$ ]] || fail 'SITE must contain only letters, digits, underscore or dash'
SOURCE_DIR="$(cd "$SOURCE_DIR" && pwd -P)"
for tool in "$PHP_BIN" "$MYSQLDUMP_BIN" rsync zip unzip mktemp; do
  command -v "$tool" >/dev/null || fail "required tool missing: $tool"
done
[ -f "$SOURCE_DIR/api/includes/key.php" ] || fail 'api/includes/key.php missing in source'
[ -f "$SOURCE_DIR/vendor/autoload.php" ] || fail 'vendor/autoload.php missing in source'
"$PHP_BIN" -d display_errors=0 "$SCRIPT_DIR/backup-db.php" "$SOURCE_DIR" --check
if [ "${1:-}" = --dry-run ]; then
  exec "$PHP_BIN" -d display_errors=0 -d memory_limit=512M -d max_execution_time=0 \
    "$SCRIPT_DIR/backup-s3-pull.php" "$SOURCE_DIR" "$SCRIPT_DIR" --dry-run
fi
mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd -P)"
case "$OUT_DIR/" in "$SOURCE_DIR/"*) fail 'OUT_DIR must be outside the site root (archives contain credentials)' ;; esac
[ ! -L "$OUT_DIR/.zcg-backup.lock" ] || fail 'lock path is a symlink'
mkdir "$OUT_DIR/.zcg-backup.lock" 2>/dev/null || fail 'backup already running, or stale .zcg-backup.lock exists; inspect before removing'
LOCK_DIR="$OUT_DIR/.zcg-backup.lock"
WORK_DIR="$(mktemp -d "$OUT_DIR/.zcg-work.XXXXXXXX")"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_NAME="${STAMP}_zeta-comic-generator_${SITE}"
STAGING="$WORK_DIR/$BACKUP_NAME"
mkdir "$STAGING"
echo "Backing up $SITE ($SOURCE_DIR)"
"$PHP_BIN" -d display_errors=0 "$SCRIPT_DIR/backup-db.php" "$SOURCE_DIR" \
  "$WORK_DIR/mysql.cnf" "$MYSQLDUMP_BIN" "$WORK_DIR/database.sql"
rm -f "$WORK_DIR/mysql.cnf"
tail -c 1024 "$WORK_DIR/database.sql" | grep -q 'Dump completed' || fail 'database dump did not complete'
if [ "${1:-}" = --check-db ]; then
  echo 'Database dump check completed; temporary dump will be removed. No archive created.'
  exit 0
fi
# -L materializes local symlinks, so S3 writes can never follow links into live assets.
# DreamHost diagnostics can contain recursive links; they are not site data.
# Exclude every .git directory and the entire root backup folder (including this code).
rsync -aL --exclude '/vendor/' --exclude '/backup/' --exclude '/.dh-diag' \
  --exclude '.git/' "$SOURCE_DIR/" "$STAGING/"
mv "$WORK_DIR/database.sql" "$STAGING/${STAMP}_backup.sql"
"$PHP_BIN" -d display_errors=0 -d memory_limit=512M -d max_execution_time=0 \
  "$SCRIPT_DIR/backup-s3-pull.php" "$SOURCE_DIR" "$STAGING"
(cd "$WORK_DIR" && zip -rq "$WORK_DIR/archive.zip" "$BACKUP_NAME")
unzip -tq "$WORK_DIR/archive.zip" >/dev/null || fail 'zip verification failed'
# Hard link publishes the verified archive atomically and refuses to replace any existing archive.
ZIP_FILE="$OUT_DIR/$BACKUP_NAME.zip"
ln "$WORK_DIR/archive.zip" "$ZIP_FILE" || fail 'cannot publish archive; existing archive will not be overwritten'
cleanup
WORK_DIR=''
LOCK_DIR=''
echo "Backup process completed. Archive created: $ZIP_FILE"
