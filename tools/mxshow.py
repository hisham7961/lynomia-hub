import csv,glob,sys
want=set(sys.argv[1:])
for f in sorted(glob.glob('/home/user/lynomia-hub/docs/integration/premier/matrix/0*.tsv')):
    for r in csv.DictReader(open(f,encoding='utf-8'),delimiter='\t'):
        if r['id'] in want:
            print('###',r['id'],r['status'],r['capability'])
            for k in('premier_code','premier_tests','hub_code','entry_points','users_permissions','tables','side_effects','premier_state','decision','reason','destination','gap','acceptance'):
                if r.get(k): print('  ',k+':',r[k])
