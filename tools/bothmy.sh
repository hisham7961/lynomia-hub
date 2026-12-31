# MySQL أوّلاً ثم SQLite، على نسخةٍ جانبية
rsync -a --delete --exclude node_modules --exclude storage/framework/views /home/user/lynomia-hub/ /tmp/w/copy/
cd /tmp/w/copy
mkdir -p storage/framework/views; echo ==== mysql; bash /tmp/w/shard.sh /tmp/w/copy mysql 4; echo ==== sqlite; bash /tmp/w/shard.sh /tmp/w/copy sqlite 4
date +"done %H:%M:%S"
