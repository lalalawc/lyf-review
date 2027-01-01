# deploy-20270101 (current, only deploy pack to use)
- Source of truth is `../wp-mu-plugins/` — all 14 files, deployed under the
  same names. There is no separate copy inside this folder, so the pack
  cannot drift from source.
- `deploy-20261231-v2/` is DISABLED (its deploy.sh now aborts): it held only
  5 files and its keep-list would move the other 9 lyf-*.php out of
  mu-plugins, killing stock sync, free-shipping, PayPal USD, drawer, etc.
- Run on Seoul VM: `bash deploy-20270101/deploy.sh` (optional repo-root arg).
  Backs up mu-plugins+wp-config outside web root, php -l every file before
  and after, moves stale/duplicate lyf-*.php (incl. old lyf-fix.php /
  lyf-store-custom.php) to the backup dir, smoke-checks home+cart, prints
  rollback command. Refuses if LYF_PCCC_KEY missing or siteurl mismatched.
- Snippet #8 must stay inert/disabled, #9 enabled (same batch).
