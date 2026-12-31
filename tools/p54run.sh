#!/bin/bash
cd /tmp/w/t/prod54
F=$(cat /tmp/w/p54_files.txt)
DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage $F > /tmp/w/log/p54_lite.txt 2>&1; echo "exit $?" >> /tmp/w/log/p54_lite.txt
bash tools/phpstan.sh --error-format=raw > /tmp/w/log/stan_p54.txt 2>&1; echo "exit $?" >> /tmp/w/log/stan_p54.txt
bash /tmp/w/mysqltarget.sh /tmp/w/t/prod54 hub_prod54 --no-coverage $F > /tmp/w/log/p54_my.txt 2>&1; echo "exit $?" >> /tmp/w/log/p54_my.txt
