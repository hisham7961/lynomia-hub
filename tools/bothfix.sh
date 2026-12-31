# الحزمتان لفرع الإصلاحات على نسخته الجانبية
rsync -a --delete --exclude node_modules --exclude storage/framework/views /tmp/w/t/webpr/ /tmp/w/copypr/
mkdir -p /tmp/w/copypr/storage/framework/views; bash /tmp/w/shard.sh /tmp/w/copypr sqlite 4; [ "$1" = sqlite ] && exit 0; echo ==== mysql; bash /tmp/w/shard.sh /tmp/w/copypr mysql 4
