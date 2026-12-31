#!/bin/bash
cd /tmp/w/t/join4
{ cat /tmp/w/e053.lst; for t in StyleVocabularyTest TechDebtCeilingTest StructureSnapshotTest MysqlPortabilityTest; do ls tests/Feature/$t.php tests/Unit/$t.php 2>/dev/null; done; } | sort -u > /tmp/w/e053.all
split -n l/2 -d /tmp/w/e053.all /tmp/w/e053.part
for i in 0 1; do
 ( DB_CONNECTION=sqlite nice -n 3 ./vendor/bin/phpunit --no-coverage $(cat /tmp/w/e053.part0$i) > /tmp/w/log/e053_$i.txt 2>&1; echo "exit $?" >> /tmp/w/log/e053_$i.txt ) &
done; wait; echo done > /tmp/w/log/e053.done
