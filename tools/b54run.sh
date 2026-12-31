#!/bin/bash
# مجاورات الاستعادة على المحرّكين: b54run.sh <sqlite|mysql>
cd /tmp/w/t/back54
if [ "$1" = mysql ]; then DB_DATABASE=hub_back54 ./vendor/bin/phpunit -c phpunit.mysql.xml --no-coverage $(cat /tmp/w/back54_files.txt)
else DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage $(cat /tmp/w/back54_files.txt); fi
