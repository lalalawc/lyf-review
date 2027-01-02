#!/bin/bash
# DISABLED 2027-01-02 (GPT P1-4). DO NOT RUN, DO NOT RE-ENABLE AS-IS.
#
# This one-off migration rewrote the fixed-price table and DB price
# meta for the OLD 5-product line (ko IDs 10-14, incl. the gift set)
# at its old prices, and re-installed an old mu-plugin copy. That
# catalog was replaced 2027-01-01 by the current 14 SKUs x ko/ja/en
# (old 15 IDs are draft); running this today would resurrect stale
# prices for discontinued products and fight the single price source
# of truth (option lyf_fixed_price_ids, validated fail-closed in
# wp-mu-plugins/lyf-fix-20261227.php).
#
# Price changes now go through the trilingual sync that writes
# lyf_fixed_price_ids (14 entries per language) plus the built-in
# current table in lyf-fix -- never through this script.
# File kept only so package references (check-deploy-sync) resolve.
echo "DISABLED: price-fix3-run.sh is a retired old-catalog migration; refusing to run (would restore stale prices for discontinued IDs 10-14)." >&2
echo "Use the trilingual sync / lyf_fixed_price_ids option instead. See wp-mu-plugins/lyf-fix-20261227.php." >&2
exit 1
