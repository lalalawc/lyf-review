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
- Snippet #8 must stay inert/disabled, #9 enabled (same batch). Its repo
  export (`wp-code-snippets/lyf-cart-drawer-trash-zero-sync.code-snippets.json`)
  is `active: false` with inert code, so importing it enables nothing;
  the online #8 must still be disabled/deleted in the same batch.
- PCCC email token residual risk (GPT 629e78f #21): the confirmation
  email link carries a one-time token in the URL query. Mitigations in
  `lyf-pccc-confirm.php`: GET never consumes it (mail scanners/prefetch
  cannot burn it), the buyer must click a POST exchange that consumes
  the email token and swaps it for a short-lived server-session cookie,
  the confirm POST accepts only that cookie, responses send
  `Referrer-Policy: no-referrer`, and only the token hash is stored.
  Residual: the initial GET URL can still appear in server/proxy logs
  and browser history until exchanged, so log access must stay
  restricted and the token treated as a bearer secret until used/expired.
  Removing the URL token entirely would require a different delivery
  channel (not done; flow intentionally not redesigned here).
