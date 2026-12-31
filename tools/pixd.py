import glob,os,sys
from PIL import Image,ImageChops
from concurrent.futures import ProcessPoolExecutor
def f(a):
    b=a.replace('/a/','/b/')
    if not os.path.exists(b): return (a,-1)
    x=Image.open(a).convert('RGB');y=Image.open(b).convert('RGB')
    if x.size!=y.size: return (a,-2)
    d=ImageChops.difference(x,y).convert('L').point(lambda v:255 if v>12 else 0);return (a,d.histogram()[255]/(x.size[0]*x.size[1])*100,d.getbbox())
if __name__=='__main__':
    with ProcessPoolExecutor(4) as p:
        r=[t for t in p.map(f,sorted(glob.glob('/tmp/w/pix/a/'+sys.argv[1]+'_*'))) if t[1]!=0]
    r.sort(key=lambda t:-abs(t[1]));print(len(r))
    for t in r[:40]:print(t)
