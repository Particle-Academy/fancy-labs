#!/usr/bin/env bash
# Builds Tesseract from its release sources and reads the test pages with it. For GitHub's runners only.
set -euo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] || { echo "runner only"; exit 1; }
pages=$PWD/out/test; res=$PWD/out; here=$PWD
mkdir -p build && cd build
check() { # file, sha256 ("?" on the first run: printed, and checked against git instead)
  local got; got=$(sha256sum "$1" | cut -d' ' -f1); echo "sha256 $1 $got"
  [ "$2" = "?" ] || [ "$got" = "$2" ] || { echo "WRONG CHECKSUM for $1"; exit 1; }
}
source "$here/checksums.sh"
curl -fsSLo lept.tgz https://github.com/DanBloomberg/leptonica/releases/download/1.87.0/leptonica-1.87.0.tar.gz
check lept.tgz "$LEPT"
curl -fsSLo tess.tgz https://github.com/tesseract-ocr/tesseract/archive/refs/tags/5.5.6.tar.gz
check tess.tgz "$TESS"
mkdir -p lept tess && tar xzf lept.tgz -C lept --strip-components=1 && tar xzf tess.tgz -C tess --strip-components=1
if [ "$TESS" = "?" ]; then
  git -c init.defaultBranch=x init -q tag && git -C tag fetch -q --depth 1 https://github.com/tesseract-ocr/tesseract refs/tags/5.5.6 && git -C tag checkout -q FETCH_HEAD
  git -C tag log -1 --format='tag 5.5.6 is commit %H'; diff -r --exclude=.git tag tess && echo "the archive equals the tag" || echo "the archive DIFFERS from the tag"
fi
for k in fast best; do
  mkdir -p "$k"
  rev=FAST_REV; sum=FAST; blob=FAST_BLOB; [ $k = best ] && { rev=BEST_REV; sum=BEST; blob=BEST_BLOB; }
  curl -fsSLo $k/eng.traineddata "https://raw.githubusercontent.com/tesseract-ocr/tessdata_$k/${!rev}/eng.traineddata"
  check $k/eng.traineddata "${!sum}"
  [ "$(git hash-object $k/eng.traineddata)" = "${!blob}" ] || { echo "WRONG git blob for $k"; exit 1; }
done
opt="-DCMAKE_BUILD_TYPE=Release -DCMAKE_INSTALL_PREFIX=$PWD/inst -DCMAKE_PREFIX_PATH=$PWD/inst"
cmake -S lept -B lept/b $opt -DBUILD_SHARED_LIBS=OFF > cmake1.log; cmake --build lept/b -j4 --target install > make1.log
cmake -S tess -B tess/b $opt -DBUILD_SHARED_LIBS=OFF -DBUILD_TRAINING_TOOLS=OFF -DDISABLE_CURL=ON -DDISABLE_ARCHIVE=ON > cmake2.log; cmake --build tess/b -j4 --target install > make2.log
T=$PWD/inst/bin/tesseract; $T --version
strip -o t.stripped "$T"; echo "engine, native: $(stat -c %s t.stripped) bytes; data fast $(stat -c %s fast/eng.traineddata), best $(stat -c %s best/eng.traineddata)"
[ "${BUILD_ONLY:-}" = 1 ] && exit 0
export OMP_THREAD_LIMIT=1
run() { # name, data, psm, folder of pages
  local more=("${@:5}")
  local o=$res/$1; mkdir -p "$o"; : > "$o/times.log"
  for f in "$4"/*.pgm; do
    local n; n=$(basename "$f" .pgm); local s; s=$(date +%s%N)
    $T "$f" "$o/$n" --tessdata-dir "$2" -l eng --oem 1 --psm "$3" --dpi "${n##*-}" "${more[@]}" 2>>"$res/tess.err"
    echo "$n $(( ($(date +%s%N) - s) / 1000000 ))" >> "$o/times.log"
  done
}
if [ "${SHORT:-}" = 1 ]; then
  # Only the settings that were worth it on the main test.
  for k in fast best; do
    run "tess-$k-psm4" $PWD/$k 4 "$pages" & run "tess-$k-psm4-threshold2" $PWD/$k 4 "$pages" -c thresholding_method=2 &
    run "tess-$k-psm4-cleaned" $PWD/$k 4 "$res/tidied" & run "tess-$k-psm4-smoothed" $PWD/$k 4 "$res/tidied-smooth" & wait
  done
  exit 0
fi
# Default settings in three page modes, its own two adaptive thresholds, and our cleaned pages.
for k in fast best; do
  for p in 3 4 6; do run "tess-$k-psm$p" $PWD/$k $p "$pages" & done; wait
  for p in 4 6; do for t in 1 2; do run "tess-$k-psm$p-threshold$t" $PWD/$k $p "$pages" -c thresholding_method=$t & done; done; wait
  for p in 3 4 6; do run "tess-$k-psm$p-cleaned" $PWD/$k $p "$res/tidied" & done; wait
  for p in 3 4 6; do run "tess-$k-psm$p-smoothed" $PWD/$k $p "$res/tidied-smooth" & done; wait
done
# Timing again with nothing else running.
run time-fast $PWD/fast 4 "$pages"; run time-best $PWD/best 4 "$pages"
