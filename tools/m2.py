# m2.py out H  desk... -- mob...
import sys
from PIL import Image
a=sys.argv[3:];k=a.index('--') if '--' in a else len(a);H=int(sys.argv[2]);ims=[(Image.open(p).convert('RGB'),900) for p in a[:k]]+[(Image.open(p).convert('RGB'),330) for p in a[k+1:]]
o=Image.new('RGB',(sum(w+10 for _,w in ims),H),'red');x=0
for i,w in ims:
    i=i.resize((w,int(i.height*w/i.width)));o.paste(i.crop((0,0,w,min(H,i.height))),(x,0));x+=w+10
o.save(sys.argv[1])
