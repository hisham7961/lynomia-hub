#!/bin/bash
# audrun.sh <repo> <sqlite|mysql> <قاعدة mysql> <قائمة الملفات> <سجل>
cd "$1" || exit 1
if [ "$2" = sqlite ]; then DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage $(cat "$4") > "$5" 2>&1
else DB_DATABASE="$3" ./vendor/bin/phpunit -c phpunit.mysql.xml --no-coverage $(cat "$4") > "$5" 2>&1; fi
echo "انتهى $?" >> "$5"
