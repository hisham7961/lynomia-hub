#!/bin/bash
mysql -uroot -e "DROP DATABASE IF EXISTS hub_time54; CREATE DATABASE hub_time54 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
rm -f /tmp/w/time54.sqlite; touch /tmp/w/time54.sqlite
export APP_ENV=local
for e in sqlite mysql; do
  if [ $e = sqlite ]; then export DB_CONNECTION=sqlite DB_DATABASE=/tmp/w/time54.sqlite; else export DB_CONNECTION=mysql DB_DATABASE=hub_time54 DB_USERNAME=root DB_PASSWORD= DB_HOST=127.0.0.1; fi
  echo "=== $e"
  php -d memory_limit=3G /tmp/w/time54.php /tmp/w/t/back54 fill
  php -d memory_limit=3G /tmp/w/time54.php /tmp/w/t/back54 backup
  echo "-- قبل الإصلاح"; php -d memory_limit=3G /tmp/w/time54.php /tmp/w/t/prod54 import
  echo "-- بعده"; php -d memory_limit=3G /tmp/w/time54.php /tmp/w/t/back54 import
done
echo انتهى
