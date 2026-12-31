#!/bin/bash
# الحزمة كاملةً على SQLite والساعةُ أوّلُ يومٍ من 2027 بتوقيت الكويت
rsync -a --delete --exclude node_modules --exclude storage/framework/views /home/user/lynomia-hub/ /tmp/w/copy/
mkdir -p /tmp/w/copy/storage/framework/views
AT="2026-12-31 21:30:00" bash /tmp/w/shardt.sh /tmp/w/copy sqlite 4 > /tmp/w/log/newyear.txt 2>&1
echo "انتهى $(date -u +%H:%M)" >> /tmp/w/log/newyear.txt
