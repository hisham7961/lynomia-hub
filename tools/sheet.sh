# sheet.sh out cols w files...
o=$1;c=$2;w=$3;shift 3
python3 - "$o" "$c" "$w" "$@" <<'P'
import sys
from PIL import Image
o,c,w,*f=sys.argv[1:];c=int(c);w=int(w)
ims=[Image.open(x).convert('RGB') for x in f];ims=[i.resize((w,int(i.height*w/i.width))) for i in ims]
rows=[ims[i:i+c] for i in range(0,len(ims),c)];H=sum(max(i.height for i in r)+8 for r in rows)
s=Image.new('RGB',(c*(w+8),H),'#888');y=0
for r in rows:
  for k,i in enumerate(r): s.paste(i,(k*(w+8),y))
  y+=max(i.height for i in r)+8
s.save(o,quality=80)
P
