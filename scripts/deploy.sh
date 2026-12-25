#!/usr/bin/env bash
# Updates the live API. Runs on the server, sent there by the deploy workflow.
# If anything fails after the new version starts, the previous one is restored.
# -E: the restore below must also run for a command that fails in a function.
set -Eeuo pipefail

INFRA="${1:-/home/hagzz/hagzz/infra}"
BRANCH=master
MIGRATIONS=(
  database/migrations/2026_12_25_000000_create_user_identities_table.php
  database/migrations/2026_12_25_000001_create_training_payments_table.php
)

say() { echo "==> $*"; }

if docker info >/dev/null 2>&1; then
  dk() { docker "$@"; }
else
  dk() { sudo -n docker "$@"; }
fi

# Read whole before it runs, so no command can swallow the rest of the script.
main() {
cd "$INFRA"
source_dir=$(dk compose config --format json |
  python3 -c 'import json,sys; b=json.load(sys.stdin)["services"]["api"]["build"]; print(b if isinstance(b,str) else b["context"])')
say "Source: $source_dir"

# Git refuses a checkout owned by another user, so act as its owner.
owner=$(stat -c %U "$source_dir")
in_source() {
  if [ "$owner" = "$(id -un)" ]; then git -C "$source_dir" "$@"
  else sudo -n -H -u "$owner" git -C "$source_dir" "$@"; fi
}
in_source fetch origin "$BRANCH"
# Never discards work done on the server: stops when it cannot fast-forward.
in_source merge --ff-only FETCH_HEAD
say "Code: $(in_source log -1 --format='%h %s')"

# The new version reads the SkipCash keys from the settings, not from its code.
keys=$(curl -fsSL https://raw.githubusercontent.com/hgazz/hagzz_api/21207bb/scripts/keys.sh)
bash -c "$keys" keys.sh keep-skipcash "$INFRA"

container=$(dk compose ps -q api)
[ -n "$container" ] || { echo "The api service is not running" >&2; exit 1; }
image=$(dk inspect -f '{{.Config.Image}}' "$container")
previous=$(dk inspect -f '{{.Image}}' "$container")

dk compose build api

restore() {
  trap - ERR
  say "Failed. Restoring the previous version"
  # No container logs here: the workflow output is public.
  dk tag "$previous" "$image"
  dk compose up -d --no-deps api
  exit 1
}
trap restore ERR

dk compose up -d --no-deps api
artisan() { dk compose exec -T -w /var/www/html api php artisan "$@"; }

for _ in $(seq 1 20); do
  artisan --version >/dev/null 2>&1 && break
  sleep 2
done
artisan --version
for migration in "${MIGRATIONS[@]}"; do
  [ -f "$source_dir/$migration" ] || continue
  artisan migrate --force --path="$migration"
done
artisan route:cache
say "Deployed"
}

main </dev/null
