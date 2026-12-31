#!/bin/bash
# يكمل SQLite من حيث توقّفت ثم MySQL كاملة
cd /tmp/w/copy; K=sqlite
for i in 0 1 2 3; do S=/tmp/w/sh/st$K$i; rm -rf $S; mkdir -p $S/app/public $S/app/private $S/framework/{cache/data,sessions,testing,views} $S/logs
LARAVEL_STORAGE_PATH=$S ./vendor/bin/phpunit -c /tmp/w/sh/resume$i.xml --no-coverage --cache-directory /tmp/w/sh/c$K$i > /tmp/w/log/sqliteR$i.txt 2>&1 & done
DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage tests/Feature/Mobile/MobileFilesTest.php > /tmp/w/log/sqliteR4.txt 2>&1
wait
{ grep -hE "^(Tests:|OK)" /tmp/w/log/sqliteR[0-9].txt; grep -hE "^[0-9]+\) " /tmp/w/log/sqliteR[0-9].txt; echo "sqlite rest done $(date -u +%T)"; } > /tmp/w/log/resume643.txt
echo ==== mysql >> /tmp/w/log/resume643.txt; bash /tmp/w/shard.sh /tmp/w/copy mysql 4 >> /tmp/w/log/resume643.txt 2>&1
echo "done $(date -u +%T)" >> /tmp/w/log/resume643.txt
