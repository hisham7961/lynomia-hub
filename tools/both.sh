# كلا المحرّكين على نسخةٍ جانبية، أربعةُ أجزاءٍ متوازية لكلٍّ
rsync -a --delete --exclude node_modules --exclude storage/framework/views /home/user/lynomia-hub/ /tmp/w/copy/
cd /tmp/w/copy
mkdir -p storage/framework/views; bash /tmp/w/shard.sh /tmp/w/copy sqlite 4; echo ==== mysql; bash /tmp/w/shard.sh /tmp/w/copy mysql 4
