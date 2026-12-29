#!/bin/bash
# Run the installed backup on an SSH host; credentials stay on that host.
set -euo pipefail
if [ "$#" -lt 2 ]; then
  echo 'Usage: backup-remote.sh SSH_HOST /absolute/site/root [--dry-run]' >&2
  exit 1
fi
host="$1"
root="$2"
shift 2
[[ "$host" != -* && "$root" = /* ]] || { echo 'Use an SSH host and absolute remote site path' >&2; exit 1; }
printf -v command '%q ' bash "$root/backup/backup.sh" "$@"
exec ssh -T -o BatchMode=yes -o ConnectTimeout=15 "$host" "$command"
