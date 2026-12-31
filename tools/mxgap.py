import csv,glob,sys
want=sys.argv[1:]
rows={}
for f in sorted(glob.glob('/home/user/lynomia-hub/docs/integration/premier/matrix/0*.tsv')):
    for r in csv.DictReader(open(f,encoding='utf-8'),delimiter='\t'): rows[r['id']]=r
for i in want:
    r=rows[i]; print(f"{i} [{r['status']}] {r['capability']}\n    ناقص: {r['gap']}\n    قبول: {r['acceptance']}\n    وجهة: {r['destination']} | {r['decision']}")
