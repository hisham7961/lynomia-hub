O=/tmp/w/cr/m-$1-$2; rm -rf $O; for i in 0 1 2 3; do PART=$i/4 node /tmp/w/crawl.js $O $1 $2 modules > $O.$i.txt 2>&1 & done; wait; cat $O.*.txt
