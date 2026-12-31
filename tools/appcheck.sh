export PATH=/root/sdk/flutter/bin:$PATH
cd /home/user/lynomia-hub-app
flutter pub get --offline > /tmp/w/log/app_pub.txt 2>&1 || flutter pub get > /tmp/w/log/app_pub.txt 2>&1
dart format --output=none --set-exit-if-changed . > /tmp/w/log/app_fmt.txt 2>&1; echo "format $?"
flutter analyze --no-pub > /tmp/w/log/app_an.txt 2>&1; echo "analyze $?"
flutter test --no-pub --total-shards 2 --shard-index 0 -j 2 > /tmp/w/log/app_t0.txt 2>&1; echo "test0 $?"
flutter test --no-pub --total-shards 2 --shard-index 1 -j 2 > /tmp/w/log/app_t1.txt 2>&1; echo "test1 $?"
date +"done %H:%M:%S"
