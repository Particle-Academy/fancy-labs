#!/usr/bin/env bash
# A word list from the English manuals that come with the runner image; common words appear once like rare ones.
find /c/Strawberry/perl/lib /usr/share/perl5 /usr/share/doc /usr/share/dict/words -type f \( -name '*.pod' -o -name '*.txt' -o -name words \) 2>/dev/null | head -4000 | tr '\n' '\0' |
  xargs -0 cat 2>/dev/null | grep -aoE "[A-Za-z]{2,12}" | grep -aE "^([a-z]+|[A-Z][a-z]+)$" | LC_ALL=C sort | uniq -c | awk '$1 >= 4 { print $2 }' > "$1"
wc -l "$1"
