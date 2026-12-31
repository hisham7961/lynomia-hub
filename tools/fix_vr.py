import sys
for r in ('/tmp/w/t/final4','/tmp/w/t/prod54'):
    p=r+'/tests/Feature/VersionRestoreTest.php'
    s=open(p,encoding='utf-8').read()
    a="""        $this->assertSame(['files' => [], 'k' => 'v'], (array) $d->fresh()->meta, 'اسمُ الملفّ الجديد لا يبقى على القديم');
"""
    b="""        $meta = (array) $d->fresh()->meta;
        $this->assertSame([], $meta['files'], 'اسمُ الملفّ الجديد لا يبقى على القديم');
        $this->assertSame('v', $meta['k']);
"""
    assert s.count(a)==1
    open(p,'w',encoding='utf-8').write(s.replace(a,b))
p='/tmp/w/t/final4/resources/views/modules/custom/engagements.blade.php'
s=open(p,encoding='utf-8').read()
def r1(a,b,n=1):
    global s
    assert s.count(a)==n,(s.count(a),a)
    s=s.replace(a,b)
r1("""    $egT = fn ($v, $c = null) => \\App\\Support\\Finance\\Currency::text((float) $v, $c);
""","""    $egT = fn ($v, $c) => \\App\\Support\\Finance\\Currency::text((float) $v, $c);
    // المبلغُ بلا اسم عملته (مكتوبٌ قربَه) بمنازل عملته هو، لا عملة الأساس
    $egN = fn ($v, $c = null) => \\App\\Support\\Finance\\Currency::format((float) $v, $c ?? $egPl['currency']);
""")
r1("{{ $egT($egPl['profit']) }}","{{ $egN($egPl['profit']) }}")
r1("{{ $egT($egPl['contract'], $egSame ? null : $egPl['contractCurrency']) }}","{{ $egSame ? $egN($egPl['contract']) : $egT($egPl['contract'], $egPl['contractCurrency']) }}")
r1("{{ $egT($egPl['contract'] - $egPl['revenue']) }}","{{ $egN($egPl['contract'] - $egPl['revenue']) }}")
r1("{{ $egT($egPl['revenue']) }}","{{ $egN($egPl['revenue']) }}")
r1("{{ $egT($egPl['collected']) }}","{{ $egN($egPl['collected']) }}")
r1("{{ $egT($egPl['cost']) }}","{{ $egN($egPl['cost']) }}")
for k in ('revenue','collected','cost','net'):
    r1("{{ $egT($b['%s']) }}"%k,"{{ $egN($b['%s'], $c) }}"%k)
open(p,'w',encoding='utf-8').write(s)
p='/tmp/w/t/final4/tests/Feature/EngagementCurrencyTest.php'
s=open(p,encoding='utf-8').read()
r1("""        $this->page()->assertSee('دولار ربحاً')->assertSee('9,000.00 د.ك')->assertDontSee('غير مفوتَر');
""","""        // وكلُّ مبلغٍ بمنازل عملته: الدينارُ ثلاث، والدولارُ اثنتان ولو كان الارتباطُ بالدينار
        $this->page()->assertSee('دولار ربحاً')->assertSee('9,000.000 د.ك')->assertDontSee('غير مفوتَر')
            ->assertSee('3,000.00')->assertDontSee('3,000.000');
""")
open(p,'w',encoding='utf-8').write(s)
