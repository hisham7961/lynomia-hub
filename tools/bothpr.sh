# كلا المحرّكين على نسخةٍ جانبية، أربعةُ أجزاءٍ متوازية لكلٍّ
rsync -a --delete --exclude node_modules --exclude storage/framework/views /tmp/w/t/webpr/ /tmp/w/copypr/
cd /tmp/w/copypr
bash /tmp/w/shard.sh /tmp/w/copypr sqlite 4; echo ==== mysql; bash /tmp/w/shard.sh /tmp/w/copypr mysql 4
