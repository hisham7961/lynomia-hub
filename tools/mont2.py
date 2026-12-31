import sys
from PIL import Image
out,cols,w=sys.argv[1],int(sys.argv[2]),int(sys.argv[3]);a=[Image.open(p).convert('RGB') for p in sys.argv[4:]]
a=[i.resize((w,int(i.height*w/i.width))) for i in a];r=[a[i:i+cols] for i in range(0,len(a),cols)]
H=[max(i.height for i in x) for x in r];c=Image.new('RGB',(cols*(w+12),sum(H)+12*len(H)),'#e8eaee');y=0
for x,h in zip(r,H):
    for k,i in enumerate(x):c.paste(i,(k*(w+12),y))
    y+=h+12
c.save(out)
