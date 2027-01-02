#!/bin/bash
# LYF WP deploy 2027-01-01. Run ON Seoul VM only.
# Source of truth: ../wp-mu-plugins (ALL 14 files, same names on server).
# Replaces deploy-20261231-v2 (5-file pack, DANGEROUS: its keep-list would
# move the other 9 lyf-*.php out of mu-plugins). Old pack is disabled.
# Usage: bash deploy-20270101/deploy.sh [repo-root]
set -euo pipefail
ROOT="${1:-$(cd "$(dirname "$0")/.." && pwd)}"
SRC="$ROOT/wp-mu-plugins"
WP="${WP_DIR:-/var/www/wp-test}"
MU="$WP/wp-content/mu-plugins"
TS=$(date +%Y%m%d-%H%M%S)
BK="${LYF_BACKUP_DIR:-/var/www/lyf-backups}/backups-deploy-$TS"
mkdir -p "$(dirname "$BK")" || { echo "ERROR: backup dir $(dirname "$BK") not writable; set LYF_BACKUP_DIR" >&2; exit 1; }
exec 9>"${LYF_BACKUP_DIR:-/var/www/lyf-backups}/.lyf-deploy.lock"; flock -n 9 || { echo "ERROR: another deploy running" >&2; exit 1; }
FILES="lyf-cart-drawer.php lyf-drawer-qty-clip-fix.php lyf-fix-20261227.php lyf-free-shipping-auto.php lyf-na-cm-fix.php lyf-notice.php lyf-paypal-usd.php lyf-pccc-confirm.php lyf-pccc-crypto.php lyf-quantity.php lyf-shop-redirect.php lyf-stock-sync.php lyf-store-custom-20261227.php lyf-visual-audit-fix.php"
KEEP=" $FILES "
[ -f "$WP/wp-config.php" ] || { echo "ERROR: $WP/wp-config.php not found" >&2; exit 1; }
[ -d "$MU" ] || { echo "ERROR: $MU not found" >&2; exit 1; }
for f in $FILES; do [ -f "$SRC/$f" ] || { echo "ERROR: missing $SRC/$f" >&2; exit 1; }; done
# Refuse if source dir has lyf-*.php not in FILES (drift guard).
for f in "$SRC"/lyf-*.php; do
  b=$(basename "$f"); case "$KEEP" in *" $b "*) ;; *) echo "ERROR: $b in wp-mu-plugins but not in deploy FILES; update deploy.sh first" >&2; exit 1;; esac
done
# Site identity check is mandatory (GPT 9d1e734 P2): never deploy to an
# unverified WP dir just because wp-cli is missing.
if command -v wp >/dev/null 2>&1; then
  SITEURL=$(wp --path="$WP" option get siteurl 2>/dev/null || echo "")
  # Exact full-string match only (GPT 629e78f #14): no substring/glob
  # hostname matching, so lookalike hosts cannot pass.
  case "$SITEURL" in https://store.littleyellowflower.com|https://store.littleyellowflower.com/) echo "siteurl ok: $SITEURL";;
    *) echo "ERROR: siteurl '$SITEURL' is not store.littleyellowflower.com; refusing" >&2; exit 1;; esac
elif [ "${LYF_SKIP_SITEURL_CHECK:-}" = "1" ]; then
  echo "WARNING: wp-cli missing and LYF_SKIP_SITEURL_CHECK=1 set by operator; siteurl NOT verified for $WP" >&2
else
  echo "ERROR: wp-cli not found, cannot verify siteurl of $WP; refusing (install wp-cli or set LYF_SKIP_SITEURL_CHECK=1 explicitly)" >&2; exit 1
fi
# LYF_PCCC_KEY must be base64 of exactly 32 bytes (AES-256-GCM, see
# lyf-pccc-crypto.php). Validate without ever printing the value; an
# invalid key would silently degrade PCCC storage to mask-only.
python3 - "$WP/wp-config.php" <<'PY' || { echo "ERROR: LYF_PCCC_KEY missing or not base64 of 32 bytes; refusing (key generation is a separate, supervised step)" >&2; exit 1; }
import base64, re, sys
src = open(sys.argv[1], encoding='utf-8', errors='ignore').read()
m = re.search(r"define\(\s*['\"]LYF_PCCC_KEY['\"]\s*,\s*['\"]([^'\"]*)['\"]\s*\)", src)
if not m:
    sys.exit(1)
try:
    raw = base64.b64decode(m.group(1).strip(), validate=True)
except Exception:
    sys.exit(1)
sys.exit(0 if len(raw) == 32 else 1)
PY
echo "LYF_PCCC_KEY ok (base64, 32 bytes; value not shown)"
mkdir -p "$BK/mu-plugins-removed"; chmod 700 "$(dirname "$BK")" "$BK"
cp -a "$MU" "$BK/mu-plugins-before"; cp -a "$WP/wp-config.php" "$BK/wp-config.php.before"; chmod 600 "$BK/wp-config.php.before"; find "$BK" -type d -exec chmod 700 {} +
echo "backup: $BK"
for f in $FILES; do php -l "$SRC/$f"; done
cat > "$BK/rollback.sh" <<EOF
#!/bin/bash
set -euo pipefail
# GPT P2-15: maintenance MUST be established and verified before any
# mu-plugin is touched. If it cannot be created, STOP with the site
# exactly as-is (no half-rollback exposed to visitors); fix perms or
# stop the web server, create $WP/.maintenance manually, then re-run.
if ! printf '<?php \$upgrading = %s;\n' "\$(date +%s)" > "$WP/.maintenance" \
    || [ ! -s "$WP/.maintenance" ] || ! grep -q 'upgrading' "$WP/.maintenance"; then
  echo "ROLLBACK STOPPED: could not create/verify $WP/.maintenance; mu-plugins NOT touched, no half-rollback." >&2
  echo "Fix permissions (or stop the web server), create the maintenance file, then re-run: bash $BK/rollback.sh" >&2
  exit 1
fi
MU="$MU"
for f in $FILES; do rm -f "\$MU/\$f"; done
rm -rf "\$MU"/.lyf-stage-*
cp -a "$BK/mu-plugins-before/." "\$MU/"
echo "rolled back mu-plugins from $BK/mu-plugins-before (wp-config untouched)"
ls -la "\$MU"
EOF
chmod 700 "$BK/rollback.sh"; echo "rollback command: bash $BK/rollback.sh"
# Maintenance window (GPT bd41a5b P2-7, hardened 6791bc P2-3): WP
# .maintenance makes every visitor request stop before mu-plugins
# load, so the per-file swap AND any rollback are never observed as
# a mixed old/new plugin set. Maintenance is removed ONLY after a
# verified success or a verified complete rollback -- never before
# rollback (old trap removed it first, exposing the rollback).
# Pre-existing .maintenance: if it is stale (timestamp older than
# 1h, e.g. killed deploy) refuse with recovery instructions rather
# than clobbering or silently proceeding.
if [ -e "$WP/.maintenance" ]; then
  echo "ERROR: $WP/.maintenance already exists; refusing." >&2
  echo "If no deploy is running and it is >1h old, it is a leftover from a killed deploy:" >&2
  echo "  verify mu-plugins integrity (php -l + cmp vs repo), then rm $WP/.maintenance" >&2
  exit 1
fi
if ! printf '<?php $upgrading = %s;\n' "$(date +%s)" > "$WP/.maintenance" \
    || [ ! -s "$WP/.maintenance" ] || ! grep -q 'upgrading' "$WP/.maintenance"; then
  echo "ERROR: could not create/verify $WP/.maintenance; aborting before any swap (site untouched)." >&2
  exit 1
fi
MAINT_ON=1
rollback_and_clear() {
  # GPT 65c2e91 P2-6: entering rollback is the single entry point
  # that (re)establishes maintenance unconditionally -- the swap
  # phase removed .maintenance for smoke curls, and an unhandled
  # shell error in that window must never roll back exposed.
  # GPT P2-15: if maintenance cannot be created/verified, STOP here:
  # do not start (or half-finish) a rollback visitors can observe.
  # The site stays in its current state; operator fixes perms or
  # stops the web server, creates .maintenance, runs rollback.sh.
  if ! printf '<?php $upgrading = %s;\n' "$(date +%s)" > "$WP/.maintenance" \
      || [ ! -s "$WP/.maintenance" ] || ! grep -q 'upgrading' "$WP/.maintenance"; then
    echo "ROLLBACK STOPPED: could not create/verify $WP/.maintenance; mu-plugins NOT touched, no half-rollback." >&2
    echo "Site left as-is. Fix permissions (or stop the web server), create $WP/.maintenance, then run: bash $BK/rollback.sh && rm $WP/.maintenance" >&2
    return 1
  fi
  MAINT_ON=1
  # Rollback UNDER maintenance; clear only after rollback verifies.
  echo "DEPLOY FAILED, auto-rolling back (maintenance stays ON)" >&2
  if bash "$BK/rollback.sh"; then
    ok=1
    # Rollback verification (GPT 8a659d P2-3): php -l alone does
    # not prove the restored set equals the pre-deploy backup.
    # Byte-compare every deployed file against the backup (a file
    # absent from the backup must be absent after rollback too);
    # maintenance is removed ONLY if all 14 match AND lint passes.
    for f in $FILES; do
      if [ -f "$BK/mu-plugins-before/$f" ]; then
        cmp -s "$BK/mu-plugins-before/$f" "$MU/$f" || { echo "ROLLBACK HASH DIFF $f (restored != backup)" >&2; ok=0; }
      elif [ -e "$MU/$f" ]; then
        echo "ROLLBACK HASH DIFF $f (not in backup but present after rollback)" >&2; ok=0
      fi
      [ ! -f "$MU/$f" ] || php -l "$MU/$f" >/dev/null 2>&1 || ok=0
    done
    if [ "$ok" = 1 ]; then
      rm -f "$WP/.maintenance"; MAINT_ON=0
      echo "rollback verified, maintenance OFF" >&2
    else
      echo "ROLLBACK VERIFY FAILED: maintenance LEFT ON at $WP/.maintenance; fix manually, then rm it" >&2
    fi
  else
    echo "AUTO ROLLBACK FAILED: maintenance LEFT ON; run manually: bash $BK/rollback.sh && rm $WP/.maintenance" >&2
  fi
}
trap 'rollback_and_clear; exit 1' ERR
trap 'echo "deploy interrupted (INT/TERM), rolling back" >&2; rollback_and_clear; exit 130' INT TERM
echo "maintenance window ON ($WP/.maintenance)"
STAGE="$MU/.lyf-stage-$TS"; mkdir -p "$STAGE"
for f in $FILES; do cp "$SRC/$f" "$STAGE/$f"; php -l "$STAGE/$f"; done
# Move stale/duplicate lyf-*.php (incl. old lyf-fix.php / lyf-store-custom.php
# renamed copies that caused the 2027-01-01 redeclare fatal) OUT, never delete.
shopt -s nullglob
for f in "$MU"/lyf-*.php "$MU"/lyf-*.bak "$MU"/lyf-*.bak-* "$MU"/lyf-*.bak.* "$MU"/lyf-*.php.*; do
  [ -e "$f" ] || continue; base=$(basename "$f")
  case "$KEEP" in *" $base "*) continue;; esac
  echo "moving stale file out: $base -> $BK/mu-plugins-removed/"
  mv "$f" "$BK/mu-plugins-removed/$base"
done
shopt -u nullglob
for f in $FILES; do mv "$STAGE/$f" "$MU/$f"; done
rmdir "$STAGE"
for f in $FILES; do php -l "$MU/$f"; done
# Swap complete and linted: end maintenance BEFORE smoke curls so
# they test the real visitor path. Trap stays armed for rollback.
rm -f "$WP/.maintenance"; echo "maintenance window OFF" 
ls -la "$MU"
FAIL=0
for f in $FILES; do cmp -s "$SRC/$f" "$MU/$f" || { echo "HASH DIFF $f" >&2; rollback_and_clear; exit 1; }; done
for url in "https://store.littleyellowflower.com/" "https://store.littleyellowflower.com/cart/" "https://store.littleyellowflower.com/checkout/" "https://store.littleyellowflower.com/shop/"; do
  body=$(curl -sL --max-time 25 -w "\n%{http_code} %{url_effective}" "$url?lyf_deploy=$TS" || echo 000)
  last=$(printf '%s' "$body" | tail -1); code=${last%% *}; eff=${last#* }
  echo "curl $url -> $code ($eff)"; [ "$code" = 200 ] || FAIL=1
  # Redirects must stay on the exact production host (#14).
  case "$eff" in https://store.littleyellowflower.com/*) ;; *) echo "SMOKE FAIL: effective URL host mismatch: $eff" >&2; FAIL=1;; esac
  # No printf|grep pipe: under pipefail a SIGPIPE in printf made smoke
  # false-fail and auto-roll back a good deploy (2027-01-01 fad8a468).
  shopt -s nocasematch
  [[ "$body" == *"critical error"* || "$body" == *"Fatal error"* ]] && FAIL=1
  [[ "$body" == *"littleyellowflower"* || "$body" == *"장바구니"* || "$body" == *"cart"* ]] || FAIL=1
  shopt -u nocasematch
done
[ "$FAIL" = 0 ] || { echo "SMOKE FAIL, auto-rolling back under maintenance" >&2; rollback_and_clear; exit 1; }
trap - ERR INT TERM
echo "DEPLOY OK backup=$BK"
