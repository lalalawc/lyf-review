#!/bin/bash
# DISABLED 2027-01-02 (GPT P2-15). DO NOT RUN.
#
# One-off migration that raised the free-shipping threshold in
# mu-plugins and ran DB-wide search-replace over all prefixed tables.
# The current threshold is already live and owned by
# lyf_free_shipping_thresholds() / lyf-fix topbar; re-running a
# table-wide search-replace with no maintenance window and no
# read-back verification is a needless risk to live content.
# File kept only for package/history reference.
echo "DISABLED: topbar-49900-run.sh already applied; refusing to re-run DB search-replace without maintenance mode." >&2
echo "Threshold source of truth: lyf_free_shipping_thresholds() in wp-mu-plugins. Deploy via deploy-20270101/deploy.sh." >&2
exit 1
