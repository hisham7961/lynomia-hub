# اختبارات محدّدة على MySQL بقاعدة لا تشترك مع الحزمة الكاملة: mysqltarget.sh <repo> <db> <files...>
cd "$1"; DB_DATABASE="$2" ./vendor/bin/phpunit -c phpunit.mysql.xml "${@:3}"
