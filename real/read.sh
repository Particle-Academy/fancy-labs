#!/usr/bin/env bash
# Reads one part of the real pages with both engines, on the runner. real/part.txt: tuning or frozen.
set -euo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] || { echo "runner only"; exit 1; }
part=$(cat real/part.txt); here=$PWD
gh run download "$(cat real/pages-run.txt)" -n pages -D dl && tar xzf dl/pages.tgz
gh run download "$(cat real/tess-run.txt)" -n tess -D dl && tar xzf dl/tess.tgz
(cd pages && grep -F "$(awk -F, -v p="$part" '$2 == p { print $1 }' ../real/split.csv)" ../real/pages.sha256 | sha256sum -c --quiet) && echo "the $part pages are the ones that were fixed before reading"
mkdir -p out/test
awk -F, -v p="$part" '$2 == p { print $1 }' real/split.csv | while read -r p; do cp "pages/$p-300.pgm" out/test/; done
ls out/test | wc -l
cargo build --release 2> /dev/null; O=$here/target/release/ocr
$O tidy
while read -r name model; do $O read --model "models/$model.q8" --out "out/ours-$name" & done < real/ours.txt; wait
# The reader as it was before it had seen any real page, for comparison: its code and its model of that day.
git fetch -q --depth 1 origin 2518c084a91ae1df162726d8bf8c0784bedeafb6; git worktree add -q old FETCH_HEAD; (cd old && cargo build --release 2> /dev/null)
old/target/release/ocr read --model old/models/round2-small.q8 --out out/ours-untuned
T=$here/t/tesseract; export OMP_THREAD_LIMIT=1
tess() { # name, data, page mode, folder of pages, more
  mkdir -p "out/$1"; for f in "$4"/*.pgm; do $T "$f" "out/$1/$(basename "$f" .pgm)" --tessdata-dir "t/$2" -l eng --oem 1 --psm "$3" --dpi 300 "${@:5}" 2>> out/tess.err; done
}
while read -r name data psm pages more; do
  # shellcheck disable=SC2086
  tess "tess-$name" "$data" "$psm" "out/$pages" $more & while [ "$(jobs -rp | wc -l)" -ge 4 ]; do wait -n; done
done < real/tess.txt; wait
for r in checked published; do
  node real/score.mjs real/$r "$part" "out/score-$r.json" out/ours-untuned $(sed 's|^\([^ ]*\) .*|out/ours-\1|' real/ours.txt) $(sed 's|^\([^ ]*\) .*|out/tess-\1|' real/tess.txt) | tee -a out/score.md >> "$GITHUB_STEP_SUMMARY"
done
# Time and memory: one page at a time, one thread, nothing else running, start-up included.
if [ -s real/timed.txt ]; then
  read -r om td tp tdir < real/timed.txt
  echo "page,ours_seconds,ours_kb,tidy_seconds,tess_seconds,tess_kb" > out/times.csv
  for f in out/test/*.pgm; do
    n=$(basename "$f" .pgm); rm -rf one; mkdir one; cp "$f" one/
    /usr/bin/time -o a -f '%e,%M' "$O" read --model "models/$om.q8" --in one --out one/o
    /usr/bin/time -o b -f '%e' "$O" tidy --in one --out one/tidied
    /usr/bin/time -o c -f '%e,%M' $T "out/$tdir/$n.pgm" one/t --tessdata-dir "t/$td" -l eng --oem 1 --psm "$tp" --dpi 300 2> /dev/null
    echo "$n,$(cat a),$(cat b),$(cat c)" >> out/times.csv
  done
fi
rm -rf out/test out/tidied out/tidied-smooth; cat out/score.md
