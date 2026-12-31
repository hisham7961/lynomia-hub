#!/bin/bash
# usage: stans.sh name:path ...
for np in "$@"; do
  n=${np%%:*}; p=${np#*:}
  cd "$p" || continue
  [ -f tools/.phpstan/phpstan-2.2.16.phar ] || { mkdir -p tools/.phpstan; cp /tmp/w/t/platform8/tools/.phpstan/phpstan-2.2.16.phar tools/.phpstan/; }
  { nice -n 5 bash tools/phpstan.sh --error-format=raw; echo "exit $?"; } > /tmp/w/log/stan_$n.txt 2>&1
done
echo done > /tmp/w/log/stans.done
