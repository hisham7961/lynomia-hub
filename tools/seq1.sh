#!/bin/bash
# بالتتابع لا معاً: الذاكرة لا تتسع لها كلها
until grep -q "انتهى" /tmp/w/log/newyear.txt 2>/dev/null; do sleep 4; done
bash /tmp/w/shardx.sh final4 /tmp/w/t/final4 mysql 4
bash /tmp/w/mysqltarget.sh /tmp/w/t/prod54 hub_prod54 --no-coverage $(cat /tmp/w/p54_files.txt) > /tmp/w/log/p54_my2.txt 2>&1; echo "exit $?" >> /tmp/w/log/p54_my2.txt
(flock 9; bash /tmp/w/stans.sh final4:/tmp/w/t/final4 prod54:/tmp/w/t/prod54) 9>/tmp/w/phpstan.lock
echo "انتهى $(date -u +%H:%M)" > /tmp/w/log/seq1.done
