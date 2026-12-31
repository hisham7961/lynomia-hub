# كل الصفحات وكل الوحدات: 4 أجزاء. $1 desk|mob $2 light|dark
O=/tmp/w/cr/$1-$2; rm -rf $O; for i in 0 1 2 3; do PART=$i/4 node /tmp/w/crawl.js $O $1 $2 pages > $O.$i.txt 2>&1 & done; wait; cat $O.*.txt
