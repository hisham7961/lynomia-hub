#!/bin/bash
# ينتظر انتهاء فحوص إيداع: ciwait.sh <repo> <sha>
for i in $(seq 1 90); do
  out=$(gh api "repos/$1/commits/$2/check-runs?per_page=100" --jq '.check_runs[] | "\(.name) | \(.status) | \(.conclusion)"' 2>/dev/null)
  if [ -n "$out" ] && ! echo "$out" | grep -qE "in_progress|queued|pending"; then echo "$out"; exit 0; fi
  sleep 40
done
echo "لم تنته بعد"; echo "$out"
