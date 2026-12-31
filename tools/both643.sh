#!/bin/bash
# الحزمتان لـv2.643.0
bash /tmp/w/both.sh > /tmp/w/log/both643.txt 2>&1
echo "done $? $(date -u +%T)" >> /tmp/w/log/both643.txt
