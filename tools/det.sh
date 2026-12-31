#!/bin/bash
# det.sh <اسم> <أمر...>: يشغّل أمراً منفصلاً، وسجلُّه /tmp/w/log/<اسم>.txt وآخرُه «انتهى N»
n=$1; shift
(setsid nohup bash -c "$* > /tmp/w/log/$n.txt 2>&1; echo \"انتهى \$?\" >> /tmp/w/log/$n.txt" > /dev/null 2>&1 < /dev/null &)
