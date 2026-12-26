#!/bin/bash
# The one-time switch from one site (everything on mbca.com.np) to three:
#
#   mbca.com.np          the public website   (mbca-website repo -> ~/public_html, ~/site)
#   account.mbca.com.np  accounting + sign-in (this repo        -> ~/account.mbca.com.np, ~/app)
#   work.mbca.com.np     the work portal      (mbca-work repo   -> ~/work.mbca.com.np, ~/work-site)
#
# One database and one login serve all three. Usage, in the cPanel Terminal:
#
#   bash ~/repositories/Mbista/deploy/switch-to-three-sites.sh            # look only (changes nothing)
#   bash ~/repositories/Mbista/deploy/switch-to-three-sites.sh --go       # do the switch
#   bash ~/repositories/Mbista/deploy/switch-to-three-sites.sh --rollback STAMP
#
# What --go does, in order, stopping at the first thing that fails:
#   1. backs up the database, ~/.env, ~/app and ~/public_html into
#      ~/switch-backup-STAMP (the dump is checked for mysqldump's end marker);
#   2. adds the three addresses and the shared login cookie to ~/.env;
#   3. deploys accounting into ~/account.mbca.com.np. The deploy's schema
#      repair adds the work-connection columns (it only ever adds); the account
#      code migration runs as a DRY RUN, so no existing row is changed;
#   4. deploys the work portal;
#   5. MOVES (never deletes) the old portal files out of ~/public_html into the
#      backup folder, then deploys the website there. Uploaded files, other
#      sites' folders and anything unknown stay where they are;
#   6. deletes the empty random-named .php files left in ~ and ~/app;
#   7. checks the three sites answer and the data is all there.
#
# --rollback puts ~/.env, ~/app and ~/public_html back from the backup. The
# columns step 3 added stay; the old code simply does not use them.

set -u
H="${SWITCH_HOME:-$HOME}"

ACC_DOC="$H/account.mbca.com.np"
WORK_DOC="$H/work.mbca.com.np"
WEB_DOC="$H/public_html"
REPO_ACC="$H/repositories/Mbista"
REPO_WORK="$H/repositories/mbca-work"
REPO_WEB="$H/repositories/mbca-website"
ENV_FILE="$H/.env"
ACCOUNT_URL="https://account.mbca.com.np"
WORK_URL="https://work.mbca.com.np"
COOKIE_DOMAIN=".mbca.com.np"
GIT_WORK="git@github-mbca-work:Madhav-beep-lgtm/mbca-work.git"
GIT_WEB="git@github-mbca-website:Madhav-beep-lgtm/mbca-website.git"

# What stays in ~/public_html when the old portal files are moved out: the
# uploads (both sites serve them from here), other sites' folders, and
# things that are not the portal's.
KEEP_IN_WEB_DOC=" uploads assets .well-known cgi-bin dhananidhisoft mbtpl.com.np wordpress blog error_log "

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

# The website keeps the address it has today (APP_URL before the switch).
website_url() {
    local current
    current="$(env_value WEBSITE_URL)"
    [ -n "$current" ] || current="$(env_value APP_URL)"
    current="${current%/}"
    [ -n "$current" ] || current="https://www.mbca.com.np"
    printf '%s' "$current"
}

data_counts() {
    MYSQL_PWD="$(env_value DB_PASS)" mysql -h"$(db_host)" -u"$(env_value DB_USER)" "$(env_value DB_NAME)" -N -e \
        "SELECT CONCAT((SELECT COUNT(*) FROM companies),' companies, ',(SELECT COUNT(*) FROM ledgers),' ledgers, ',(SELECT COUNT(*) FROM vouchers),' vouchers, ',(SELECT COUNT(*) FROM voucher_entries),' voucher lines')" 2>/dev/null
}

# ---------------------------------------------------------------------------
# Checks (read-only). Run on their own, and again at the start of --go.
# ---------------------------------------------------------------------------
run_checks() {
    FAILED=0
    step "Checks (nothing is changed)"
    [ -f "$ENV_FILE" ] && ok "settings file ~/.env" || bad "~/.env is missing"
    [ -f "$H/app/bootstrap.php" ] && ok "shared core ~/app" || bad "~/app is missing"
    [ -d "$ACC_DOC" ] && ok "accounting folder $ACC_DOC" || bad "$ACC_DOC is missing: create account.mbca.com.np in cPanel"
    [ -d "$WORK_DOC" ] && ok "work folder $WORK_DOC" || bad "$WORK_DOC is missing: create work.mbca.com.np in cPanel"
    if grep -q 'function forward_to_owning_site' "$REPO_ACC/app/helpers.php" 2>/dev/null; then
        ok "accounting code in ~/repositories/Mbista is the three-site version"
    else
        bad "~/repositories/Mbista is not the three-site version yet (git pull it first)"
    fi
    if [ -d "$REPO_WORK/.git" ] || git ls-remote "$GIT_WORK" HEAD >/dev/null 2>&1; then ok "work portal code reachable"; else bad "cannot reach the mbca-work repo (deploy key?)"; fi
    if [ -d "$REPO_WEB/.git" ] || git ls-remote "$GIT_WEB" HEAD >/dev/null 2>&1; then ok "website code reachable"; else bad "cannot reach the mbca-website repo (deploy key?)"; fi
    for address in "$ACCOUNT_URL" "$WORK_URL"; do
        answer="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$address/" 2>/dev/null)"
        rc=$?
        # Behind Cloudflare's orange cloud a missing certificate on THIS server
        # shows up as a 52x page from Cloudflare, not as a curl error.
        case "$answer" in 52[0-9]) rc=526 ;; esac
        case $rc in
            0)  ok "$address answers over https with a valid certificate ($answer)" ;;
            526) bad "$address: Cloudflare finds no valid certificate on the server ($answer). Grey cloud + AutoSSL in cPanel" ;;
            6)  bad "$address does not exist in DNS yet (add it in Cloudflare)" ;;
            35|51|60) bad "$address has no valid https certificate yet (run AutoSSL in cPanel)" ;;
            *)  bad "$address does not answer (curl error $rc)" ;;
        esac
    done
    if counts="$(data_counts)" && [ -n "$counts" ]; then ok "database reachable: $counts"; else bad "cannot read the database with the settings in ~/.env"; fi
    local free_mb
    free_mb="$(df -Pm "$H" | awk 'NR==2 {print $4}')"
    [ "${free_mb:-0}" -gt 500 ] && ok "disk space free: ${free_mb} MB" || bad "less than 500 MB of disk space free (${free_mb:-?} MB)"
    say ""
    say "   website will stay at: $(website_url)"
    say "   accounting moves to:  $ACCOUNT_URL"
    say "   work portal moves to: $WORK_URL"
    [ "$FAILED" -eq 0 ]
}

# ---------------------------------------------------------------------------
# Rollback
# ---------------------------------------------------------------------------
if [ "${1:-}" = "--rollback" ]; then
    STAMP="${2:-}"
    BACKUP="$H/switch-backup-$STAMP"
    [ -n "$STAMP" ] && [ -d "$BACKUP" ] || { say "Usage: $0 --rollback STAMP   (the STAMP of a ~/switch-backup-STAMP folder)"; ls -d "$H"/switch-backup-* 2>/dev/null; exit 1; }
    BACKUP=""   # die() must not suggest rolling back a rollback
    step "Rolling back to the single site saved in $H/switch-backup-$STAMP"
    B="$H/switch-backup-$STAMP"
    rm -f "$H/.mbca-three-sites-live" "$H/.mbca-website-live" "$H/.deploy-docroot"
    [ -f "$B/env" ] && cat "$B/env" > "$ENV_FILE" && ok "~/.env restored"
    if [ -f "$B/app.tar.gz" ]; then
        mv "$H/app" "$H/app.rolled-back-$(date +%Y%m%d-%H%M%S)" && tar -xzf "$B/app.tar.gz" -C "$H" && ok "~/app restored" || die "could not restore ~/app"
    fi
    if [ -d "$B/old-public_html" ]; then
        mkdir -p "$B/rolled-back-website"
        for item in "$WEB_DOC"/* "$WEB_DOC"/.[!.]*; do
            [ -e "$item" ] || [ -L "$item" ] || continue
            name="$(basename "$item")"
            case "$KEEP_IN_WEB_DOC" in *" $name "*) continue ;; esac
            mv "$item" "$B/rolled-back-website/" || die "could not move $item aside"
        done
        for item in "$B/old-public_html"/* "$B/old-public_html"/.[!.]*; do
            [ -e "$item" ] || [ -L "$item" ] || continue
            mv "$item" "$WEB_DOC/" || die "could not put $item back"
        done
        # The website deploy rewrote the shared assets folder (kept in place for
        # the uploads inside it): put the portal's own styles and scripts back.
        [ -f "$B/public_html.tar.gz" ] && tar -xzf "$B/public_html.tar.gz" -C "$H" --exclude=public_html/assets/uploads public_html/assets
        ok "the old portal files are back in ~/public_html"
    fi
    say ""
    say "   website home page: HTTP $(http_code "$(website_url)/")"
    say "Rolled back. The site runs as one site again on $(website_url)."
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
BACKUP="$B"
WEBSITE_URL="$(website_url)"
say ""
say "Backup folder: $B   (rollback: bash $0 --rollback $STAMP)"

step "1. Backups"
MYSQL_PWD="$(env_value DB_PASS)" mysqldump --single-transaction --routines --triggers \
    -h"$(db_host)" -u"$(env_value DB_USER)" "$(env_value DB_NAME)" 2>"$B/mysqldump-errors.txt" | gzip > "$B/database.sql.gz"
zcat "$B/database.sql.gz" | tail -n 1 | grep -q 'Dump completed' || die "the database backup is incomplete (see $B/mysqldump-errors.txt)"
ok "database -> database.sql.gz ($(du -h "$B/database.sql.gz" | cut -f1))"
cp -p "$ENV_FILE" "$B/env" && ok "settings -> env" || die "could not copy ~/.env"
tar -czf "$B/app.tar.gz" -C "$H" app && ok "shared core -> app.tar.gz" || die "could not back up ~/app"
tar -czf "$B/public_html.tar.gz" -C "$H" --exclude=public_html/wordpress public_html && ok "website folder -> public_html.tar.gz" || die "could not back up ~/public_html"
crontab -l > "$B/crontab.txt" 2>/dev/null || true
BEFORE_COUNTS="$(data_counts)"
ok "data before: $BEFORE_COUNTS"

step "2. Settings: three addresses, one login"
TMP_ENV="$(mktemp "$H/.env.switch.XXXXXX")" || die "could not write a temporary settings file"
grep -vE '^[[:space:]]*(APP_URL|WEBSITE_URL|ACCOUNT_URL|WORK_URL|SESSION_COOKIE_DOMAIN)[[:space:]]*=' "$ENV_FILE" > "$TMP_ENV"
{
    printf '\n# Three sites, one database, one login (switched %s)\n' "$STAMP"
    printf 'APP_URL="%s"\n' "$ACCOUNT_URL"
    printf 'WEBSITE_URL="%s"\n' "$WEBSITE_URL"
    printf 'ACCOUNT_URL="%s"\n' "$ACCOUNT_URL"
    printf 'WORK_URL="%s"\n' "$WORK_URL"
    printf 'SESSION_COOKIE_DOMAIN="%s"\n' "$COOKIE_DOMAIN"
} >> "$TMP_ENV"
cat "$TMP_ENV" > "$ENV_FILE" && rm -f "$TMP_ENV" || die "could not update ~/.env"
ok "WEBSITE_URL=$WEBSITE_URL  ACCOUNT_URL=$ACCOUNT_URL  WORK_URL=$WORK_URL"

step "3. Accounting -> $ACC_DOC"
mkdir -p "$WEB_DOC/uploads" "$WEB_DOC/assets/uploads" "$ACC_DOC/assets" || die "could not create the upload folders"
for UPLOADS in uploads assets/uploads; do
    LINK="$ACC_DOC/$UPLOADS"
    if [ -e "$LINK" ] && [ ! -L "$LINK" ]; then
        mkdir -p "$B/account-folder-before/$(dirname "$UPLOADS")" && mv "$LINK" "$B/account-folder-before/$UPLOADS" || die "could not move $LINK aside"
    fi
    ln -sfn "$WEB_DOC/$UPLOADS" "$LINK" || die "could not link $LINK"
done
ok "uploads are shared from ~/public_html"
printf '%s\n' "$ACC_DOC" > "$H/.deploy-docroot"
touch "$H/.mbca-three-sites-live"
ACCOUNT_CODE_MIGRATION=--dry-run bash "$REPO_ACC/deploy/tasks.sh" > "$B/deploy-accounting.log" 2>&1 \
    || { tail -n 15 "$B/deploy-accounting.log"; die "the accounting deploy failed (full log: $B/deploy-accounting.log)"; }
ok "accounting deployed (log: deploy-accounting.log)"

step "4. Work portal -> $WORK_DOC"
if [ -d "$REPO_WORK/.git" ]; then
    git -C "$REPO_WORK" pull --ff-only -q || die "could not update $REPO_WORK"
else
    git clone -q "$GIT_WORK" "$REPO_WORK" || die "could not download the work portal code"
fi
bash "$REPO_WORK/deploy/tasks.sh" > "$B/deploy-work.log" 2>&1 \
    || { tail -n 15 "$B/deploy-work.log"; die "the work portal deploy failed (full log: $B/deploy-work.log)"; }
ok "work portal deployed (log: deploy-work.log)"

step "5. Website -> $WEB_DOC"
if [ -d "$REPO_WEB/.git" ]; then
    git -C "$REPO_WEB" pull --ff-only -q || die "could not update $REPO_WEB"
else
    git clone -q "$GIT_WEB" "$REPO_WEB" || die "could not download the website code"
fi
mkdir -p "$B/old-public_html"
MOVED=0
for item in "$WEB_DOC"/* "$WEB_DOC"/.[!.]*; do
    [ -e "$item" ] || [ -L "$item" ] || continue
    name="$(basename "$item")"
    case "$KEEP_IN_WEB_DOC" in *" $name "*) continue ;; esac
    mv "$item" "$B/old-public_html/" || die "could not move $item out of ~/public_html"
    MOVED=$((MOVED + 1))
done
ok "$MOVED old portal items moved to $B/old-public_html (kept:$KEEP_IN_WEB_DOC)"
touch "$H/.mbca-website-live"
bash "$REPO_WEB/deploy/tasks.sh" > "$B/deploy-website.log" 2>&1 \
    || { tail -n 15 "$B/deploy-website.log"; die "the website deploy failed (full log: $B/deploy-website.log)"; }
ok "website deployed (log: deploy-website.log)"

step "6. Tidy"
find "$H" "$H/app" -maxdepth 1 -type f -size 0 -regextype posix-extended -regex '.*/[a-z]{8}\.php' -print -delete 2>/dev/null | sed 's/^/   deleted empty file /'

step "7. Checks"
FAILED=0
code="$(http_code "$WEBSITE_URL/")";              [ "$code" = 200 ] && ok "website home page ($code)" || bad "website home page answered $code"
code="$(http_code "$ACCOUNT_URL/login")";         [ "$code" = 200 ] && ok "accounting login page ($code)" || bad "accounting login page answered $code"
code="$(http_code "$WORK_URL/")";                 [ "$code" = 302 ] && ok "work portal sends visitors to sign in ($code)" || bad "work portal answered $code"
code="$(http_code "$WEBSITE_URL/login")";         [ "$code" = 302 ] && ok "old login address forwards to accounting ($code)" || bad "old login address answered $code"
AFTER_COUNTS="$(data_counts)"
if [ -n "$AFTER_COUNTS" ] && [ "$AFTER_COUNTS" = "$BEFORE_COUNTS" ]; then ok "data unchanged: $AFTER_COUNTS"; else bad "data before: $BEFORE_COUNTS / after: $AFTER_COUNTS"; fi

say ""
if [ "$FAILED" -eq 0 ]; then
    say "DONE. Three sites are live. Backup and old files: $B"
else
    say "Switched, but a check above FAILED. Look at it before using the sites."
    say "To undo everything: bash $0 --rollback $STAMP"
    exit 1
fi
