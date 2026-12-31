# rev.sh name theme width urls [cols]
rm -f /tmp/w/rv/$1-*.png; node /tmp/w/shot.js /tmp/w/rv/$1 $2 $3 "$4" 900 1 | grep -E "ERR|CON|OVER"
python3 - $1 ${5:-4} <<'P'
from PIL import Image
import glob,subprocess,sys
n,c=sys.argv[1:]
fs=sorted(glob.glob(f'/tmp/w/rv/{n}-*.png'),key=lambda f:int(f.split('-')[-1][:-4]))
for f in fs:
    i=Image.open(f); i.crop((0,0,i.width,min(i.height,1600))).save(f)
subprocess.run(['python3','/tmp/w/mont.py',f'/tmp/w/rv/{n}.jpg',c,'500',*fs])
P
