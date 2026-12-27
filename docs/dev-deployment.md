# Dev deployment

The `Deploy dev` workflow packages a pushed commit on `master`, `feature/*`,
`action/*` or `models/*` and streams it to the forced-command receiver on the
new dev server. Both the actor and triggering actor must be `mwilber` or
`cursor[bot]`. Forks, tags and branch deletion events cannot deploy.

## Production deployments

Production is deployed manually by Matt. This branch removes the automatic
production workflow and its SFTP helper. GitHub Actions deploys only to dev.
Before merging the removal PR, disable the existing **Deploy production**
workflow in GitHub Actions: its `pull_request_target` merge event may still
use the workflow from the PR's base. Removing the production environment is
also Matt's responsibility; agents do not change GitHub settings.

## One-time setup (Matt)

1. In the repository's **Settings → Environments**, create `zcg-dev`. Select
   **Selected branches and tags** and add four **Branch** rules: `master`,
   `feature/*`, `action/*`, `models/*`. Do not add tag rules.
2. On the Mac, create a dedicated key, after checking the path does not already
   exist (do not overwrite an existing key):

   ```sh
   ssh-keygen -t ed25519 -f ~/.ssh/zcg_dev_deploy -C "gha-deploy zcg-dev" -N ""
   ```

3. Install the receiver outside the web root:

   ```sh
   ssh zcg-dev 'mkdir -p ~/bin'
   scp scripts/server/zcg-receive zcg-dev:bin/zcg-receive
   ssh zcg-dev 'chmod 700 ~/bin/zcg-receive'
   ```

   Check its `SITE_DIR`: `$HOME/dev.comicgenerator.greenzeta.com`. The server
   needs Bash, Python 3, rsync, flock and GNU stat; no Composer step runs during
   deployment. Matt maintains `vendor/` separately.

4. Add the dedicated public key to the server's `~/.ssh/authorized_keys` using
   this prefix (followed by the actual `ssh-ed25519` public key):

   ```text
   restrict,command="/home/dh_fgvr9a/bin/zcg-receive"
   ```

5. Verify the SSH server host-key fingerprint against DreamHost's trusted
   fingerprint. In the `zcg-dev` environment, add secret
   `ZCG_DEV_DEPLOY_SSH_KEY` containing the dedicated private key. Add variables
   `ZCG_DEV_SSH_HOST`, `ZCG_DEV_SSH_USER` (`dh_fgvr9a`), and
   `ZCG_DEV_KNOWN_HOSTS` containing the verified host-key line. Never put the
   private key in a repository variable, file or chat.
6. If Cursor should push branches, use GitHub profile **Settings → Applications
   → Installed GitHub Apps → Cursor → Configure → Repository access** to give
   it access to this repository.

After setup is verified,
test a push to `feature/test-deploy`. Check the workflow result and the HTML
comment `<!-- zcg: feature/test-deploy @ <short sha> -->` in the authenticated
dev page source. The marker appears only when `DEV_SITE === true`. Restore
`master` with a new push after the tested code reaches it; branch deletion
does not redeploy.

GitHub references: [environments](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments),
[secrets](https://docs.github.com/en/actions/how-tos/write-workflows/choose-what-workflows-do/use-secrets),
[variables](https://docs.github.com/en/actions/how-tos/write-workflows/choose-what-workflows-do/use-variables),
[GitHub Apps](https://docs.github.com/en/apps/using-github-apps/reviewing-and-modifying-installed-github-apps).

## Server-local configuration and retained data

On dev (`DEV_SITE === true`), the editor and Comic Promoter accept the same
usernames and passwords as Apache by verifying bcrypt entries in
`~/.htpasswd-zcg-dev`. Add or update users with `htpasswd -B` (without `-c` for
an existing file). The file stays outside the web root and deployment package.
Missing files and invalid credentials fail closed; dev does not fall back to
the separate editor password hash. Production retains its existing `editor`
username and `COMIC_EDITOR_PASSWORD_HASH` authentication.

Every `.htaccess` file is excluded from receiver synchronization and release
backups. Dev password protection and the private API access blocks live only
on the server; the repository's `.htaccess` files remain unchanged. Configure
these before using the receiver. A new tracked `.htaccess` must be installed
manually. The receiver accepts `.htaccess` archive members but never copies
them over server configuration.

The receiver also excludes `vendor/`, `api/includes/key.php`, `admin/`, `backup/`,
the three generated asset directories, Comic Promoter temporary images and
`deployed.txt`. It never runs Composer or deletes removed application files.

Archives are capped at 50 MiB compressed and 250 MiB expanded, with at most
20,000 entries. Paths, member types and entry points are checked before
extraction. Symlinks, hardlinks, devices, FIFOs, absolute paths, `..`, and
dotfiles other than `.htaccess` are rejected.

Deployments acquire `flock -w 120`, snapshot current application code under
`~/zcg-releases/<stamp>.previous`, then sync with `rsync -a` without `--delete`.
The newest five snapshots are retained, and starts, failures and successes
are logged to `~/zcg-releases/deploy.log`. Uploads and config are never copied
into these backups. Sync is not atomic: cancellation may leave a partial
deployment. A failed run can be rerun; the marker is replaced only after a
successful sync. A successful marker identifies the last completed sync,
not a guarantee that an interrupted later sync left every file unchanged.

## Local checks

```sh
PYTHONDONTWRITEBYTECODE=1 python3 tests/dev-deploy.test.py
php tests/deployed-marker.test.php
bash -n scripts/server/zcg-receive
```

On macOS the integration tests adapt GNU stat and flock so archive, backup,
preservation and synchronization can be tested locally. They do not exercise
production lock contention; the server uses its actual GNU tools.
