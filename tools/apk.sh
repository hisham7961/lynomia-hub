export PATH=/root/sdk/flutter/bin:$PATH ANDROID_HOME=/root/sdk/android ANDROID_SDK_ROOT=/root/sdk/android
cd /home/user/lynomia-hub-app
for w in 0 20 40 60 90 120 180 240 300 420 600; do sleep $w
LYNOMIA_KEY_PROPERTIES=/tmp/w/key/key.properties timeout 1700 flutter build apk --release --target-platform android-arm64 --dart-define=APP_ENV=prod --dart-define=API_BASE_URL=https://hub.lynomia.com > /tmp/w/log/apk.txt 2>&1 && break
grep -q "429\|Could not GET\|timed out" /tmp/w/log/apk.txt || break; done
tail -12 /tmp/w/log/apk.txt; ls -la build/app/outputs/flutter-apk/; git status --short | head
