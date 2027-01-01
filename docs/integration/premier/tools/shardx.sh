#!/bin/bash
# shardx.sh <وسم> <نسخة> <sqlite|mysql> [n] — الحزمة كاملةً بمجلداتٍ وقواعدَ تخصّ الوسم، فلا يتزاحم تشغيلان
T=$1; R=$2; K=$3; N=${4:-4}; H=/tmp/claude-0/s/563309320803/scratchpad/w/shx/$T; L=/tmp/claude-0/s/563309320803/scratchpad/w/log/$T; mkdir -p $H; cd $R
python3 -I - $R $K $N $H $T <<'P'
import sys,glob,os,re
R,K,N,H,T=sys.argv[1:];N=int(N)
fs=sorted(glob.glob(R+'/tests/Feature/**/*Test.php',recursive=True)+glob.glob(R+'/tests/Unit/**/*Test.php',recursive=True),key=lambda f:-open(f,encoding='utf8').read().count('function test'))
src=open(R+('/phpunit.xml' if K=='sqlite' else '/phpunit.mysql.xml'),encoding='utf8').read()
for i in range(N):
    x=re.sub(r'<testsuites>.*?</testsuites>',lambda m:'<testsuites><testsuite name="s">'+''.join(f'<file>{f}</file>' for f in fs[i::N])+'</testsuite></testsuites>',src,flags=re.S)
    x=x.replace('bootstrap="vendor/autoload.php"',f'bootstrap="{R}/vendor/autoload.php"').replace('vendor/phpunit',R+'/vendor/phpunit').replace('<directory>app',f'<directory>{R}/app')
    x=x.replace('</php>',f'<env name="VIEW_COMPILED_PATH" value="{H}/v{K}{i}"/></php>').replace('value="hub_test"',f'value="hub_x_{T}{i}"')
    os.makedirs(f'{H}/v{K}{i}',exist_ok=True); open(f'{H}/{K}{i}.xml','w',encoding='utf8').write(x)
P
rm -rf $H/v$K*/*
for i in $(seq 0 $((N-1))); do
  [ $K = mysql ] && mysql -uroot -e "CREATE DATABASE IF NOT EXISTS hub_x_$T$i CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  S=$H/st$K$i; rm -rf $S; mkdir -p $S/app/public $S/app/private $S/framework/{cache/data,sessions,testing,views} $S/logs
  LARAVEL_STORAGE_PATH=$S ./vendor/bin/phpunit -c $H/$K$i.xml --no-coverage --cache-directory $H/c$K$i > ${L}_$K$i.txt 2>&1 &
done; wait
{ grep -hE "^(Tests:|OK)" ${L}_$K[0-9].txt; grep -hE "^[0-9]+\) " ${L}_$K[0-9].txt; echo "انتهى $(date -u +%H:%M)"; } > ${L}_$K.sum
