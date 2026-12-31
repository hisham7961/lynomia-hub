#!/bin/bash
cd /tmp/w/t/small9
F="$(cat /tmp/w/small9_files.txt) tests/Feature/ControlPlaneAcceptanceTest.php"
DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage $F > /tmp/w/log/s9_sqlite.txt 2>&1
mysql -uroot -e "CREATE DATABASE IF NOT EXISTS hub_small9 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
DB_DATABASE=hub_small9 ./vendor/bin/phpunit -c phpunit.mysql.xml --no-coverage $F > /tmp/w/log/s9_mysql.txt 2>&1
echo انتهى >> /tmp/w/log/s9_mysql.txt
