import csv,glob,sys,collections
c=collections.Counter()
for f in glob.glob(sys.argv[1]+'/docs/integration/premier/matrix/*.tsv'):
    r=[l.rstrip('\n').split('\t') for l in open(f)]
    h=r[0]; i=h.index('status') if 'status' in h else None
    if i is None: print(f,h)
    else: c.update(x[i] for x in r[1:] if len(x)>i)
print(dict(c), sum(c.values()))
