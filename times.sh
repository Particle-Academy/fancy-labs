#!/usr/bin/env bash
# Average milliseconds per page, clean and poor, for each engine folder given.
for d in "$@"; do
  awk -v d="$d" '{ split($1, p, "-"); s[p[2]] += $2; n[p[2]]++ } END { printf "| %s | %.0f | %.0f |\n", d, s["clean"] / n["clean"], s["poor"] / n["poor"] }' "$d/times.log"
done
