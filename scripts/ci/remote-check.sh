#!/usr/bin/env bash
# CI for one exact commit, on `ssh remote-mac` (GitHub Actions is off for the organization since C-2413).
#
#   scripts/ci/remote-check.sh <commit> [--clean]
#
# It exports <commit> with `git archive` (never the working tree), rsyncs it to REMOTE_DIR under REMOTE_LOCK and runs
# what .github/workflows/ci.yml ran, every check even when an earlier one fails: composer install, php -l, Pint,
# Larastan, the frontend build (npm ci, or npm install while there is no package-lock.json), migrate and
# `php artisan test` on sqlite, and composer audit (informational, as before).
# --clean  delete REMOTE_DIR afterwards (the disk is nearly full).
# Exit 0 only when every check passes. Log: $TMPDIR/remote-check-laravel-agent-kernel-<sha>.log.
# Defaults: REMOTE_HOST=remote-mac, REMOTE_DIR=/root/apps/laravel-agent-kernel-check (under /root/apps/),
# REMOTE_LOCK=/root/apps/laravel-agent-kernel-check.lock.
set -euo pipefail

usage() { sed -n '2,13p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }
[ $# -ge 1 ] || usage
commit="$1"; shift
CLEAN=0
for arg in "$@"; do
  case "$arg" in --clean) CLEAN=1 ;; *) usage ;; esac
done

HOST="${REMOTE_HOST:-remote-mac}"
DIR="${REMOTE_DIR:-/root/apps/laravel-agent-kernel-check}"
LOCK="${REMOTE_LOCK:-/root/apps/laravel-agent-kernel-check.lock}"
case "$DIR" in /root/apps/?*) ;; *) echo "REMOTE_DIR must be under /root/apps/: $DIR" >&2; exit 2 ;; esac

root="$(git rev-parse --show-toplevel)"
sha="$(git -C "$root" rev-parse --verify --quiet "$commit^{commit}")" || { echo "unknown commit: $commit" >&2; exit 2; }
RUN="$DIR-run-$(date +%s)-$$"
log="${TMPDIR:-/tmp}/remote-check-laravel-agent-kernel-${sha:0:12}.log"

stage="$(mktemp -d "${TMPDIR:-/tmp}/remote-check.XXXXXX")"
trap 'rm -rf "$stage"' EXIT
mkdir "$stage/src" "$stage/run"
git -C "$root" archive --format=tar "$sha" | tar -x -C "$stage/src"
[ -n "$(ls -A "$stage/src")" ] || { echo "empty export of $sha" >&2; exit 1; }
echo "$sha" > "$stage/src/.remote-check-sha"

# Never sent, and kept on the remote side across runs (rsync --delete leaves excluded paths alone).
cat > "$stage/excludes" <<'EOF'
/.git
/.env
/vendor
/node_modules
/bootstrap/cache
/storage
/public/build
/public/hot
/database/database.sqlite
/.claude
EOF

{
  printf 'DIR=%q\nSHA=%q\nRUN=%q\n' "$DIR" "$sha" "$RUN"
  cat <<'RUNNER'
set -u
cd "$DIR" || exit 1
: > "$RUN/summary"
check() { local name="$1"; shift; local t0=$SECONDS; echo "==> $name"
  if "$@"; then echo "PASS $name $((SECONDS - t0))s" >> "$RUN/summary"; else echo "FAIL $name $((SECONDS - t0))s" >> "$RUN/summary"; fi; }
same_tree() { [ "$(cat .remote-check-sha 2>/dev/null)" = "$SHA" ]; }
php_syntax() {
  set -o pipefail
  find . \( -path ./vendor -o -path ./node_modules \) -prune -o -type f -name '*.php' -print0 \
    | xargs -0 -P 4 -n 1 php -l | { grep -v '^No syntax errors' || true; }
}
node_deps() { if [ -f package-lock.json ]; then npm ci --no-audit --no-fund; else npm install --no-audit --no-fund; fi; }
if same_tree; then
  mkdir -p storage/app storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
  rm -f bootstrap/cache/*.php database/database.sqlite
  touch database/database.sqlite
  # The test environment of ci.yml: sqlite, file session and cache, sync queue.
  cp .env.example .env
  sed -i -e 's/^DB_CONNECTION=.*/DB_CONNECTION=sqlite/' -e 's|^DB_DATABASE=.*|DB_DATABASE=database/database.sqlite|' \
    -e 's/^SESSION_DRIVER=.*/SESSION_DRIVER=file/' -e 's/^CACHE_STORE=.*/CACHE_STORE=file/' -e 's/^QUEUE_CONNECTION=.*/QUEUE_CONNECTION=sync/' .env
  export DB_CONNECTION=sqlite DB_DATABASE=database/database.sqlite
  check composer composer install --prefer-dist --no-progress --no-interaction -q
  php artisan key:generate -q --force
  check php-syntax php_syntax
  check pint ./vendor/bin/pint --test
  check larastan ./vendor/bin/phpstan analyse --no-progress --memory-limit=2G
  check node-deps node_deps
  check build npm run build
  check migrate php artisan migrate --force
  check tests php artisan test
  echo "==> composer-audit (informational, as in ci.yml)"; composer audit || echo "INFO composer-audit found advisories" >> "$RUN/summary"
  rm -rf storage/framework/testing node_modules
fi
same_tree || echo "FAIL tree-replaced (another run synced over $DIR: run again)" >> "$RUN/summary"
echo DONE > "$RUN/status"
RUNNER
} > "$stage/run/run.sh"

# Prints the log lines after line $1 that matter, then the new line count; __DONE__ once the run has finished.
cat > "$stage/run/poll.sh" <<'EOF'
f="$(dirname "$0")/log"; n="$1"; t="$(wc -l < "$f" 2>/dev/null || echo 0)"
[ "$t" -gt "$n" ] && sed -n "$((n + 1)),${t}p" "$f" | grep -E '^==>|FAIL|Tests:|Duration' | cut -c1-200
echo "__LINES__ $t"; [ -f "$(dirname "$0")/status" ] && echo __DONE__; true
EOF

echo "commit $sha -> $HOST:$DIR (lock $LOCK)"
ssh "$HOST" "mkdir -p '$DIR'"
rsync -a "$stage/run/" "$HOST:$RUN/"
rsync -a --delete --exclude-from="$stage/excludes" --rsync-path="flock '$LOCK' rsync" "$stage/src/" "$HOST:$DIR/"
ssh "$HOST" "setsid nohup flock '$LOCK' bash '$RUN/run.sh' > '$RUN/log' 2>&1 < /dev/null &"

n=0
while :; do
  sleep 30
  out="$(ssh -o ServerAliveInterval=20 "$HOST" "bash '$RUN/poll.sh' $n" || true)"
  printf '%s\n' "$out" | grep -vE '^__(LINES|DONE)__' || true
  t="$(printf '%s\n' "$out" | sed -n 's/^__LINES__ //p')"; [ -n "$t" ] && n="$t"
  grep -q '^__DONE__' <<< "$out" && break
done
rsync -a "$HOST:$RUN/log" "$log"
summary="$(ssh "$HOST" "cat '$RUN/summary'; rm -rf '$RUN'")"
[ "$CLEAN" = 1 ] && ssh "$HOST" "flock '$LOCK' rm -rf '$DIR'"
echo "---- $sha"; echo "$summary"; echo "log: $log"
! grep -q '^FAIL' <<< "$summary"
