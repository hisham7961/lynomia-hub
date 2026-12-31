#!/bin/bash
# كلُّ ملفِّ اختبارٍ يمسّ ملفاً محفوظاً، والختمُ مشغَّلٌ قسراً
cd /tmp/w/t/sealon
DB_CONNECTION=sqlite nice -n 10 ./vendor/bin/phpunit --no-coverage $(tr '\n' ' ' < /tmp/w/sealon_files2.txt) > /tmp/w/log/sealon2.txt 2>&1
echo "done $? $(date -u +%T)" >> /tmp/w/log/sealon2.txt
