#!/bin/bash
# p8run.sh <list> <name>: على SQLite ثم MySQL في شجرة platform8
cd /tmp/w/t/platform8
F=$(cat $1)
DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage $F > /tmp/w/log/$2_lite.txt 2>&1; echo "exit $?" >> /tmp/w/log/$2_lite.txt
bash /tmp/w/mysqltarget.sh /tmp/w/t/platform8 hub_platform8 --no-coverage $F > /tmp/w/log/$2_my.txt 2>&1; echo "exit $?" >> /tmp/w/log/$2_my.txt
