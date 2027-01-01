#!/bin/bash
# GPT 44c7219 #9: compare PRODUCTION WP files byte-for-byte with repo.
# Run ON the VM (or via GCP console SSH) from the repo src/ copy:
#   bash wp-scripts/prod-hash-compare.sh [/var/www/wp-test]
# Exit 1 on any mismatch/missing. Snippet #9 lives in DB: export it
# from WP admin (Code Snippets > export) and diff its code field
# against wp-code-snippets/lyf-home-multi-add.code-snippets.json --
# this script cannot read the DB snippet and does not claim to.
set -uo pipefail
WP="${1:-/var/www/wp-test}"; SRC="$(cd "$(dirname "$0")/.." && pwd)"
fail=0
for f in "$SRC"/wp-mu-plugins/lyf-*.php; do
  name="$(basename "$f")"; prod="$WP/wp-content/mu-plugins/$name"
  if [ ! -f "$prod" ]; then echo "MISSING prod $name"; fail=1; continue; fi
  a="$(sha256sum "$f" | cut -d' ' -f1)"; b="$(sha256sum "$prod" | cut -d' ' -f1)"
  if [ "$a" = "$b" ]; then echo "OK $name $a"; else echo "DIFF $name repo=$a prod=$b"; fail=1; fi
done
for prod in "$WP"/wp-content/mu-plugins/lyf-*.php; do
  [ -e "$prod" ] || continue
  [ -f "$SRC/wp-mu-plugins/$(basename "$prod")" ] || { echo "EXTRA prod $(basename "$prod") not in repo"; fail=1; }
done
echo "prod-hash-compare: $([ $fail -eq 0 ] && echo PASS || echo FAIL) (mu-plugins only; snippet #9 DB export diff still required)"
exit $fail
