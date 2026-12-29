# Backup tools

Backup source code is tracked by Git. Downloaded archives, temporary files, logs,
and local audit reports remain ignored by backup/.gitignore. The server backup
strategy copies the site, dumps its database, merges shared S3 assets into staging,
and creates a verified archive using credentials from the site's key.php.
The dev deployment pipeline excludes backup/, so install or update these tools
manually even when application changes deploy automatically.

## Run on the machine holding the site

```sh
/absolute/site/root/backup/backup.sh --dry-run
/absolute/site/root/backup/backup.sh --check-db
SITE=prod /absolute/site/root/backup/backup.sh
```

Paths are independent of the current working directory. SOURCE_DIR defaults to
the parent of this folder. OUT_DIR defaults to `$HOME/zcg-backups`, outside the
web root, and can be overridden. SITE is an archive label, default `site`; it
does not select a different source. To back up another installation, explicitly
set SOURCE_DIR or use that installation's own backup/backup.sh.

Requires Bash, PHP 8+, the site's installed AWS PHP SDK, mysqldump, rsync, zip,
unzip, and ordinary Unix utilities. Nothing is installed automatically. PHP_BIN
and MYSQLDUMP_BIN can select absolute tool paths for cron. Ensure their matching
client versions support the dump options. No AWS CLI or additional keys needed.

Both MySQL and AWS credentials come from SOURCE_DIR/api/includes/key.php.
DB_HOST, DB_NAME, DB_USER, DB_PASS and AWS_ACCESS_KEY, AWS_SECRET_KEY,
AWS_REGION, BUCKET_NAME are required (an empty DB_PASS is supported).
Optional DB_PORT and DB_SOCKET are honored. MySQL receives a private temporary
option file, removed before archiving; the password is never a command argument
or exported environment variable. Diagnostics suppress database/SDK details.

The run copies the site excluding vendor/, all .git/ directories, /backup/,
and DreamHost's root .dh-diag diagnostic folder (which can contain recursive links);
dumps MySQL tables, views, and triggers with a transaction snapshot; merges
backgrounds/, backgrounds-full/, thumbnails/ from S3 into staged assets/;
then creates and integrity-checks a zip. S3 always wins and local-only files stay.
buffer/ is not fetched. Local symlinks are copied as their contents to prevent
staged writes reaching live files. Broken/circular symlinks fail the copy.
Nontransactional tables and concurrent DDL are not covered by the transaction
snapshot; schedule during a quiet period for those workloads.

Events and stored routines are excluded by default, matching the handoff's dump
scope and avoiding extra metadata permissions on shared hosting. Each dump logs
this scope. If the application uses database events or stored procedures/functions,
have the database administrator supply the necessary read/export permissions and
set `BACKUP_DB_EVENTS=1` and/or `BACKUP_DB_ROUTINES=1` for both checks and backups.
For example: `BACKUP_DB_EVENTS=1 BACKUP_DB_ROUTINES=1 ./backup.sh --check-db`.
An explicitly requested export that fails is never retried with a reduced scope.

S3 lists are paginated, downloads retry three times and check object sizes.
Unexpected nested keys fail the run. A dry run checks local prerequisites and
database configuration and lists S3 counts/size; it does not connect to MySQL,
download objects, or create an archive. It cannot prove GetObject permission.
The bucket can change during a run; this is not a point-in-time S3 snapshot.

`--check-db` runs the exact database dump step without copying the site or
accessing S3, checks completion, then removes the temporary dump and option file.
It creates no archive. Normal backups also dump before copying the site so a
database failure stops promptly. Failures identify the stage, client exit status,
numeric MySQL error code when available, and fixed diagnostic categories. Raw
client errors are never printed or retained. Use this check when troubleshooting
shared-host client options or database privileges; do not paste key.php or raw
database diagnostics into chat.

Archives have UTC timestamps and SITE labels, permissions 600, and are never
overwritten. A lock serializes backups in the same output directory. Staging
and incomplete zips are removed on success, failure, INT, TERM and HUP. After
SIGKILL or power failure, inspect `.zcg-work.*` and `.zcg-backup.lock` manually
before removal. No existing archive is deleted; retention remains manual.

## Cron

Example only; no crontab is installed. Substitute the real absolute paths and
desired schedule. Pre-create the private log outside the web root with mode 600.

```cron
PATH=/usr/local/bin:/usr/bin:/bin
0 3 * * * SITE=prod PHP_BIN=/usr/bin/php MYSQLDUMP_BIN=/usr/bin/mysqldump /absolute/site/root/backup/backup.sh >> /home/USER/zcg-backup.log 2>&1
```

## Trigger over SSH, including from local cron

Copy the tracked backup tools to the remote site's root first, with directory mode
700, shell scripts 700, and PHP/documentation files 600. Use the remote user's
actual absolute site path, not a tilde. Existing SSH keys/host trust must work
without prompts. SSH errors and backup failures propagate as nonzero exit codes.

```sh
/absolute/local/project/backup/backup-remote.sh zcg-prod /home/USER/prod.comicgenerator.greenzeta.com --dry-run
/absolute/local/project/backup/backup-remote.sh zcg-prod /home/USER/prod.comicgenerator.greenzeta.com
```

Alternatively use `ssh zcg-prod 'SITE=prod /absolute/site/root/backup/backup.sh'`.
The wrapper runs on the server and leaves the verified archive there; it does
not download or delete archives. Local cron can invoke either shell command.
Use nohup or a terminal multiplexer on the server for manual runs that need to
survive a disconnected SSH session.

## Privacy and verification

The folder's .htaccess denies web access on Apache with AllowOverride enabled;
index.php and all PHP helpers reject HTTP execution. On Nginx or Apache without
AllowOverride, configure the server to deny `/backup/` before deploying here.
Archives are always outside SOURCE_DIR, contain key.php and must stay private.
Do not put OUT_DIR under another public web root. Run under the site owner's
account with a private output directory. No restore or AWS policy changes occur.

After a real run, compare printed S3 object counts with file counts inside each
archive asset directory (zip counts may be higher because local-only files stay),
confirm the timestamped `_backup.sql` is present, run `unzip -t` on the archive,
and confirm no `.zcg-work.*` or lock remains. Restore testing should happen in an
isolated environment. The zip excludes vendor/; reinstall dependencies from the
archived composer files when restoring.
