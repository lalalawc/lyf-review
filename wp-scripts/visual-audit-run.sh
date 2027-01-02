#!/bin/bash
# DISABLED 2027-01-02 (GPT P2-15). DO NOT RUN.
#
# One-off visual-audit deploy: deduped product blocks in the DB,
# patched the cart drawer in place with sed-style replacement, and
# installed lyf-visual-audit-fix.php -- all without a maintenance
# window, and its rollback had no read-back verification. The visual
# fix mu-plugin is now part of the normal deploy set
# (deploy-20270101/deploy.sh, all 14 mu-plugins, maintenance window,
# verified rollback); product-block dedup is handled at render time
# by lyf_fix_dedup_ddp_pccc_block(). Re-running this would re-apply
# stale in-place patches over newer code.
# File kept only so package references (check-deploy-sync) resolve.
echo "DISABLED: visual-audit-run.sh superseded by deploy-20270101/deploy.sh; refusing to run stale in-place patches." >&2
exit 1
