#!/bin/bash
# بعد انتهاء SQLite: phpstan ثم MySQL على final4
until grep -q "انتهى" /tmp/w/log/final4_sqlite.sum 2>/dev/null; do sleep 5; done
bash /tmp/w/stans.sh final4:/tmp/w/t/final4 > /dev/null 2>&1
bash /tmp/w/shardx.sh final4 /tmp/w/t/final4 mysql 4
