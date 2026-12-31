cd /tmp/w/copy; rm -f /tmp/w/log/slowb.done
for i in 0 1 2; do F=$(awk -v i=$i 'NR%3==i' /tmp/w/log/slowlist2.txt); S=/tmp/w/sh/stslowb$i; rm -rf $S; mkdir -p $S/app/public $S/app/private $S/framework/{cache/data,sessions,testing,views} $S/logs
(LARAVEL_STORAGE_PATH=$S DB_CONNECTION=sqlite ./vendor/bin/phpunit --no-coverage --cache-directory /tmp/w/sh/cslowb$i $F > /tmp/w/log/slowb$i.txt 2>&1; echo "exit $?" >> /tmp/w/log/slowb$i.txt) & done; wait; echo done > /tmp/w/log/slowb.done
