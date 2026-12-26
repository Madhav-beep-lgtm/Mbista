#!/bin/bash
# The one-time switch to a separate sign-in on each site, and the Super Admin's
# own site:
#
#   account.mbca.com.np  accounting          (this repo       -> ~/account.mbca.com.np, ~/app)
#   work.mbca.com.np     the work portal     (mbca-work repo  -> ~/work.mbca.com.np, ~/work-site)
#   admin.mbca.com.np    the Super Admin     (mbca-admin repo -> ~/admin.mbca.com.np, ~/admin-site)
#
# The website (mbca.com.np) is not touched. Usage, in the cPanel Terminal:
#
#   bash ~/repositories/Mbista/deploy/switch-to-admin-site.sh            # look only (changes nothing)
#   bash ~/repositories/Mbista/deploy/switch-to-admin-site.sh --go       # do the switch
#   bash ~/repositories/Mbista/deploy/switch-to-admin-site.sh --rollback STAMP
#
# What --go does, in order, stopping at the first thing that fails:
#   1. backs up the database, ~/.env, ~/app and the accounting and work folders
#      into ~/switch-backup-STAMP (the dump is checked for mysqldump's end marker);
#   2. adds ADMIN_URL to ~/.env and empties SESSION_COOKIE_DOMAIN, so each site
#      keeps its own sign-in. Everyone has to sign in again once;
#   3. deploys accounting (the account code migration runs as a DRY RUN, so no
#      existing row is changed) and MOVES (never deletes) the platform pages
#      that now live on the admin site out of the accounting folder;
#   4. deploys the work portal;
#   5. deploys the admin site;
#   6. checks the sites answer and the data is all there.
#
# --rollback puts ~/.env, ~/app and the accounting and work folders back from
# the backup. The admin site's folder stays; with the old code it shows an
# error page and nothing else.

set -u
H="${SWITCH_HOME:-$HOME}"

ACC_DOC="$H/account.mbca.com.np"
WORK_DOC="$H/work.mbca.com.np"
ADMIN_DOC="$H/admin.mbca.com.np"
REPO_ACC="$H/repositories/Mbista"
REPO_WORK="$H/repositories/mbca-work"
REPO_ADMIN="$H/repositories/mbca-admin"
ENV_FILE="$H/.env"
ACCOUNT_URL="https://account.mbca.com.np"
WORK_URL="https://work.mbca.com.np"
ADMIN_URL="https://admin.mbca.com.np"
GIT_WORK="git@github-mbca-work:Madhav-beep-lgtm/mbca-work.git"
GIT_ADMIN="git@github-mbca-admin:Madhav-beep-lgtm/mbca-admin.git"

# Pages that moved from accounting to the admin site. Left in the accounting
# folder they would only forward to the admin site; they are moved aside anyway.
MOVED_TO_ADMIN="platform admin/companies.php admin/insights.php"

say()  { printf '%s\n' "$*"; }
step() { printf '\n== %s\n' "$*"; }
ok()   { printf '   OK    %s\n' "$*"; }
bad()  { printf '   FAIL  %s\n' "$*"; FAILED=1; }
die()  { printf '\nSTOPPED: %s\n' "$*" >&2; [ -n "${BACKUP:-}" ] && printf 'Nothing after this point was done. To undo what was: bash %s --rollback %s\n' "$0" "$STAMP" >&2; exit 1; }

env_value() {
    local line
    line="$(grep -E "^[[:space:]]*$1[[:space:]]*=" "$ENV_FILE" 2>/dev/null | tail -n 1)"
    line="${line#*=}"
    line="${line%$'\r'}"
    line="${line#\"}"; line="${line%\"}"
    line="${line#\'}"; line="${line%\'}"
    printf '%s' "$line"
}

db_host() { local host; host="$(env_value DB_HOST)"; printf '%s' "${host:-localhost}"; }

http_code() { curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$1" 2>/dev/null; }
# Where an address ends up after following its redirects.
http_location() { curl -s -L --max-redirs 5 -o /dev/null -w '%{url_effective}' --max-time 30 "$1" 2>/dev/null; }

data_counts() {
    MYSQL_PWD="$(env_value DB_PASS)" mysql -h"$(db_host)" -u"$(env_value DB_USER)" "$(env_value DB_NAME)" -N -e \
        "SELECT CONCAT((SELECT COUNT(*) FROM companies),' companies, ',(SELECT COUNT(*) FROM ledgers),' ledgers, ',(SELECT COUNT(*) FROM vouchers),' vouchers, ',(SELECT COUNT(*) FROM voucher_entries),' voucher lines')" 2>/dev/null
}

update_repo() { # update_repo DIR GIT_URL NAME
    if [ -d "$1/.git" ]; then
        git -C "$1" pull --ff-only -q || die "could not update $1"
    else
        git clone -q "$2" "$1" || die "could not download the $3 code"
    fi
}

# ---------------------------------------------------------------------------
# Checks (read-only). Run on their own, and again at the start of --go.
# ---------------------------------------------------------------------------
run_checks() {
    FAILED=0
    step "Checks (nothing is changed)"
    [ -f "$H/.mbca-three-sites-live" ] && ok "the three-site switch was done" || bad "the three-site switch has not been done (no ~/.mbca-three-sites-live)"
    [ -f "$ENV_FILE" ] && ok "settings file ~/.env" || bad "~/.env is missing"
    [ -f "$H/app/bootstrap.php" ] && ok "shared core ~/app" || bad "~/app is missing"
    [ -d "$ACC_DOC" ] && ok "accounting folder $ACC_DOC" || bad "$ACC_DOC is missing"
    [ -d "$WORK_DOC" ] && ok "work folder $WORK_DOC" || bad "$WORK_DOC is missing"
    [ -d "$ADMIN_DOC" ] && ok "admin folder $ADMIN_DOC" || bad "$ADMIN_DOC is missing: create admin.mbca.com.np in cPanel (Domains), document root admin.mbca.com.np"
    if grep -q 'function site_sign_in_refusal' "$REPO_ACC/app/helpers.php" 2>/dev/null; then
        ok "accounting code in ~/repositories/Mbista is the separate-sign-in version"
    else
        bad "~/repositories/Mbista is not the separate-sign-in version yet (git pull it first)"
    fi
    if [ -d "$REPO_WORK/.git" ] || git ls-remote "$GIT_WORK" HEAD >/dev/null 2>&1; then ok "work portal code reachable"; else bad "cannot reach the mbca-work repo (deploy key?)"; fi
    if git ls-remote "$GIT_ADMIN" HEAD >/dev/null 2>&1 || [ -d "$REPO_ADMIN/.git" ]; then ok "admin site code reachable"; else bad "cannot reach the mbca-admin repo (deploy key and ~/.ssh/config host github-mbca-admin?)"; fi
    local answer rc
    answer="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$ADMIN_URL/" 2>/dev/null)"
    rc=$?
    case "$answer" in 52[0-9]) rc=526 ;; esac
    case $rc in
        0)  ok "$ADMIN_URL answers over https ($answer)" ;;
        526) bad "$ADMIN_URL: Cloudflare finds no certificate on the server ($answer)" ;;
        6)  bad "$ADMIN_URL does not exist in DNS yet (add it in Cloudflare)" ;;
        35|51|60) bad "$ADMIN_URL has no valid https certificate yet" ;;
        *)  bad "$ADMIN_URL does not answer (curl error $rc)" ;;
    esac
    if counts="$(data_counts)" && [ -n "$counts" ]; then ok "database reachable: $counts"; else bad "cannot read the database with the settings in ~/.env"; fi
    local free_mb
    free_mb="$(df -Pm "$H" | awk 'NR==2 {print $4}')"
    [ "${free_mb:-0}" -gt 500 ] && ok "disk space free: ${free_mb} MB" || bad "less than 500 MB of disk space free (${free_mb:-?} MB)"
    [ "$FAILED" -eq 0 ]
}

# ---------------------------------------------------------------------------
# Rollback
# ---------------------------------------------------------------------------
if [ "${1:-}" = "--rollback" ]; then
    STAMP="${2:-}"
    B="$H/switch-backup-$STAMP"
    [ -n "$STAMP" ] && [ -f "$B/admin-switch" ] || { say "Usage: $0 --rollback STAMP   (the STAMP of a ~/switch-backup-STAMP folder made by this script)"; ls -d "$H"/switch-backup-* 2>/dev/null; exit 1; }
    BACKUP=""   # die() must not suggest rolling back a rollback
    NOW="$(date +%Y%m%d-%H%M%S)"
    step "Rolling back to the state saved in $B"
    [ -f "$B/env" ] && cat "$B/env" > "$ENV_FILE" && ok "~/.env restored"
    for name in app account.mbca.com.np work.mbca.com.np work-site; do
        [ -f "$B/$name.tar.gz" ] || continue
        if [ -e "$H/$name" ]; then
            mv "$H/$name" "$B/rolled-back-$name-$NOW" || die "could not move ~/$name aside"
        fi
        tar -xzf "$B/$name.tar.gz" -C "$H" && ok "~/$name restored" || die "could not restore ~/$name"
    done
    say ""
    say "   accounting login: HTTP $(http_code "$ACCOUNT_URL/login")"
    say "Rolled back. Accounting and the work portal share one sign-in again."
    exit 0
fi

if [ "${1:-}" != "--go" ]; then
    if run_checks; then
        say ""
        say "All checks passed. To switch, run:  bash $0 --go"
    else
        say ""
        say "Fix the FAIL lines above, then run this again."
        exit 1
    fi
    exit 0
fi

# ---------------------------------------------------------------------------
# --go
# ---------------------------------------------------------------------------
run_checks || die "a check failed (see FAIL above); nothing was changed"

STAMP="$(date +%Y%m%d-%H%M%S)"
B="$H/switch-backup-$STAMP"
mkdir -p "$B" && chmod 700 "$B" || die "could not create $B"
touch "$B/admin-switch"
BACKUP="$B"
say ""
say "Backup folder: $B   (rollback: bash $0 --rollback $STAMP)"

step "1. Backups"
MYSQL_PWD="$(env_value DB_PASS)" mysqldump --single-transaction --routines --triggers \
    -h"$(db_host)" -u"$(env_value DB_USER)" "$(env_value DB_NAME)" 2>"$B/mysqldump-errors.txt" | gzip > "$B/database.sql.gz"
zcat "$B/database.sql.gz" | tail -n 1 | grep -q 'Dump completed' || die "the database backup is incomplete (see $B/mysqldump-errors.txt)"
ok "database -> database.sql.gz ($(du -h "$B/database.sql.gz" | cut -f1))"
cp -p "$ENV_FILE" "$B/env" && ok "settings -> env" || die "could not copy ~/.env"
# Folders are saved without following links, so the shared uploads (links into
# ~/public_html) are recorded as links and not copied.
for name in app account.mbca.com.np work.mbca.com.np work-site; do
    [ -e "$H/$name" ] || continue
    tar -czf "$B/$name.tar.gz" -C "$H" "$name" && ok "~/$name -> $name.tar.gz" || die "could not back up ~/$name"
done
crontab -l > "$B/crontab.txt" 2>/dev/null || true
BEFORE_COUNTS="$(data_counts)"
ok "data before: $BEFORE_COUNTS"

step "2. Settings: the admin address, a sign-in per site"
TMP_ENV="$(mktemp "$H/.env.switch.XXXXXX")" || die "could not write a temporary settings file"
grep -vE '^[[:space:]]*(ADMIN_URL|SESSION_COOKIE_DOMAIN)[[:space:]]*=' "$ENV_FILE" > "$TMP_ENV"
{
    printf '\n# Super Admin site; each site signs people in on its own (switched %s)\n' "$STAMP"
    printf 'ADMIN_URL="%s"\n' "$ADMIN_URL"
    printf 'SESSION_COOKIE_DOMAIN=""\n'
} >> "$TMP_ENV"
cat "$TMP_ENV" > "$ENV_FILE" && rm -f "$TMP_ENV" || die "could not update ~/.env"
ok "ADMIN_URL=$ADMIN_URL  SESSION_COOKIE_DOMAIN=(empty)"

step "3. Accounting -> $ACC_DOC"
ACCOUNT_CODE_MIGRATION=--dry-run bash "$REPO_ACC/deploy/tasks.sh" > "$B/deploy-accounting.log" 2>&1 \
    || { tail -n 15 "$B/deploy-accounting.log"; die "the accounting deploy failed (full log: $B/deploy-accounting.log)"; }
ok "accounting deployed (log: deploy-accounting.log)"
mkdir -p "$B/moved-from-accounting/admin"
for item in $MOVED_TO_ADMIN; do
    [ -e "$ACC_DOC/$item" ] || continue
    mv "$ACC_DOC/$item" "$B/moved-from-accounting/$item" || die "could not move $ACC_DOC/$item aside"
    ok "moved $item out of the accounting folder"
done

step "4. Work portal -> $WORK_DOC"
update_repo "$REPO_WORK" "$GIT_WORK" "work portal"
bash "$REPO_WORK/deploy/tasks.sh" > "$B/deploy-work.log" 2>&1 \
    || { tail -n 15 "$B/deploy-work.log"; die "the work portal deploy failed (full log: $B/deploy-work.log)"; }
ok "work portal deployed (log: deploy-work.log)"

step "5. Admin site -> $ADMIN_DOC"
update_repo "$REPO_ADMIN" "$GIT_ADMIN" "admin site"
bash "$REPO_ADMIN/deploy/tasks.sh" > "$B/deploy-admin.log" 2>&1 \
    || { tail -n 15 "$B/deploy-admin.log"; die "the admin site deploy failed (full log: $B/deploy-admin.log)"; }
ok "admin site deployed (log: deploy-admin.log)"

step "6. Checks"
FAILED=0
code="$(http_code "$ACCOUNT_URL/login")"; [ "$code" = 200 ] && ok "accounting login page ($code)" || bad "accounting login page answered $code"
code="$(http_code "$WORK_URL/login")";    [ "$code" = 200 ] && ok "work portal login page ($code)" || bad "work portal login page answered $code"
code="$(http_code "$ADMIN_URL/login")";   [ "$code" = 200 ] && ok "admin login page ($code)" || bad "admin login page answered $code"
code="$(http_code "$ADMIN_URL/")";        [ "$code" = 302 ] && ok "admin home sends visitors to sign in ($code)" || bad "admin home answered $code"
where="$(http_location "$ACCOUNT_URL/platform/index.php")"
case "$where" in "$ADMIN_URL"/*) ok "old platform address forwards to the admin site" ;; *) bad "old platform address went to: ${where:-nowhere}" ;; esac
AFTER_COUNTS="$(data_counts)"
if [ -n "$AFTER_COUNTS" ] && [ "$AFTER_COUNTS" = "$BEFORE_COUNTS" ]; then ok "data unchanged: $AFTER_COUNTS"; else bad "data before: $BEFORE_COUNTS / after: $AFTER_COUNTS"; fi

say ""
if [ "$FAILED" -eq 0 ]; then
    say "DONE. Each site has its own sign-in; the Super Admin site is at $ADMIN_URL"
    say "Everyone needs to sign in again once. Backup: $B"
else
    say "Switched, but a check above FAILED. Look at it before using the sites."
    say "To undo everything: bash $0 --rollback $STAMP"
    exit 1
fi
