# ينتظر اكتمال فحوص commit: ci.sh repo sha
while :; do L=$(gh api "repos/$1/commits/$2/check-runs?per_page=100" --jq '.check_runs[]|[.name,.status,.conclusion]|@tsv' 2>/dev/null); [ -n "$L" ] && ! grep -qE "queued|in_progress" <<<"$L" && break; sleep 45; done; echo "$L"
