# shard.sh <repo> <sqlite|mysql> [n]
R=$1; K=$2; N=${3:-4}; cd $R; mkdir -p /tmp/w/sh
python3 - $R $K $N <<'P'
import sys,glob,os,re
R,K,N=sys.argv[1:];N=int(N)
fs=sorted(glob.glob(R+'/tests/Feature/**/*Test.php',recursive=True)+glob.glob(R+'/tests/Unit/**/*Test.php',recursive=True),key=lambda f:-open(f,encoding='utf8').read().count('function test'))
src=open(R+('/phpunit.xml' if K=='sqlite' else '/phpunit.mysql.xml'),encoding='utf8').read()
for i in range(N):
    x=re.sub(r'<testsuites>.*?</testsuites>',lambda m:'<testsuites><testsuite name="s">'+''.join(f'<file>{f}</file>' for f in fs[i::N])+'</testsuite></testsuites>',src,flags=re.S)
    x=x.replace('bootstrap="vendor/autoload.php"',f'bootstrap="{R}/vendor/autoload.php"').replace('vendor/phpunit',R+'/vendor/phpunit').replace('<directory>app',f'<directory>{R}/app')
    x=x.replace('</php>',f'<env name="VIEW_COMPILED_PATH" value="/tmp/w/sh/v{K}{i}"/></php>').replace('value="hub_test"',f'value="hub_test{i}"')
    os.makedirs(f'/tmp/w/sh/v{K}{i}',exist_ok=True); open(f'/tmp/w/sh/{K}{i}.xml','w',encoding='utf8').write(x)
P
rm -rf /tmp/w/sh/v$K*/*; for i in $(seq 0 $((N-1))); do S=/tmp/w/sh/st$K$i; rm -rf $S; mkdir -p $S/app/public $S/app/private $S/framework/{cache/data,sessions,testing,views} $S/logs; LARAVEL_STORAGE_PATH=$S faketime -f "@$AT" ./vendor/bin/phpunit -c /tmp/w/sh/$K$i.xml --no-coverage --cache-directory /tmp/w/sh/c$K$i > /tmp/w/log/t$K$i.txt 2>&1 & done; wait
grep -hE "^(Tests:|OK)" /tmp/w/log/t$K[0-9].txt; grep -hE "^[0-9]+\) " /tmp/w/log/t$K[0-9].txt
