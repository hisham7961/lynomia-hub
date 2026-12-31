#!/bin/bash
cd /tmp/w/t/sealon
DB_CONNECTION=sqlite nice -n 15 ./vendor/bin/phpunit --no-coverage $(cat /tmp/w/sealon_files.txt) > /tmp/w/log/sealon.txt 2>&1
echo "done $? $(date -u +%T)" >> /tmp/w/log/sealon.txt
