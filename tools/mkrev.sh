#!/bin/bash
# شجرةُ مراجعٍ مستقلّ: mkrev.sh <حرف> <الفرع المراجَع> <اسم فرع المراجعة> <منفذ> <شجرة يُنسخ منها .env>
set -e
L=$1; SRC=$2; BR=$3; PORT=$4; FROM=$5; T=/tmp/w/t/rev$L; l=$(echo "$L" | tr A-Z a-z)
git -C /home/user/lynomia-hub worktree add -q -b "$BR" "$T" "$SRC"
cp -al /home/user/lynomia-hub/vendor "$T/vendor"
cp "$FROM/.env" "$T/.env"; cp /tmp/w/demo.sqlite "/tmp/w/rev$L.sqlite"
sed -i -E "s#^DB_DATABASE=.*#DB_DATABASE=/tmp/w/rev$L.sqlite#; s#^APP_URL=.*#APP_URL=http://127.0.0.1:$PORT#" "$T/.env"
mysql -uroot -e "CREATE DATABASE IF NOT EXISTS hub_rev$l CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
(cd "$T" && php artisan migrate --force > /tmp/w/log/mig_rev$L.txt 2>&1; tail -2 /tmp/w/log/mig_rev$L.txt)
git -C "$T" log -1 --format='%h %s'
