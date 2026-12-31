import re
V='resources/views/'
# ── الحقول
p=V+'fields/index.blade.php';s=open(p).read()
i=s.index('<div class="card" style="max-width:760px">');
form=s[s.index('        <form method="POST" action="{{ route(\'fields.store\') }}">'):s.index('    </div>\n@endif\n@endsection')]
form=form.replace('<div class="fld"><label>اسم الحقل','<div class="fld fw"><label>اسم الحقل')
s=s[:i].replace('أضف حقولاً لأي وحدة بلا كود — تظهر فوراً في نماذج الإضافة والتعديل وصفحة العرض، وتُستورد بمفاتيح cf_*','حقلٌ تضيفه هنا يظهر فوراً في نموذج الوحدة وصفحة سجلّها')+'''{{-- يسارٌ يختار الوحدة، ووسطٌ يُري الحقولَ كما ستظهر في النموذج، ثم صانعُ الحقل --}}
<form method="GET" class="rz-pick">
    <label for="rz-m">الوحدة</label>
    <select class="inp" id="rz-m" name="m" data-submit-on-change>
        <option value="">— اختر الوحدة —</option>
        @foreach (hub_modules() as $mk => $md)
            <option value="{{ $mk }}" @selected($module === $mk)>{{ $md['label'] }}</option>
        @endforeach
    </select>
    <noscript><button class="btn sm">عرض</button></noscript>
</form>
@if (! $module)
    @include('partials.empty', ['icon' => '🧩', 'text' => 'اختر وحدةً لترى حقولها المضافة وتزيد عليها'])
@else
<div class="rz-fields">
    <section class="rz-sheet" aria-labelledby="rz-fh">
        <header><h3 id="rz-fh">حقول «{{ hub_mod($module)['label'] }}» المضافة</h3><b>{{ count($fields) }}</b></header>
        <ul>
            @forelse ($fields as $f)
                @php $ft = $f['type'] ?? 'text'; @endphp
                <li>
                    <div><b>{{ $f['label'] }} @if (! empty($f['required']))<i class="req" title="إلزامي">*</i>@endif</b>
                        <small>{{ $types[$ft] ?? $ft }}{{ $ft === 'ref' ? ' ← ' . ($refs[$f['ref']] ?? $f['ref']) : '' }}، <bdi class="mono ltr">{{ $f['key'] }}</bdi></small></div>
                    <div class="rz-as {{ 'is-' . $ft }}" aria-hidden="true">@if (! empty($f['options']))@foreach ($f['options'] as $o)<span>{{ $o }}</span>@endforeach @endif</div>
                    <form method="POST" action="{{ route('fields.destroy', [$module, $f['key']]) }}" data-confirm="حذف الحقل من النماذج؟ القيم المخزنة تبقى.">
                        @csrf @method('DELETE')<button class="btn ghost xs" aria-label="حذف {{ $f['label'] }}">حذف</button>
                    </form>
                </li>
            @empty
                <li class="nil">لا حقول مضافة لهذه الوحدة بعد</li>
            @endforelse
        </ul>
    </section>
    <section class="rz-make ff" aria-labelledby="rz-nh">
        <h3 id="rz-nh">حقل جديد</h3>
'''+form+'''        <small>للاستيراد من ملف: عنوانُ العمود <bdi class="mono ltr">cf_*</bdi></small>
    </section>
</div>
@endif
@endsection
'''
open(p,'w').write(s)
# ── الاستيراد: ثلاثُ محطات
def way(n):
    o='<ol class="rz-way" aria-label="خطوات الاستيراد">'
    for k,t in enumerate(['الملف','المطابقة','النتيجة']):
        c='done' if k<n else ('now' if k==n else 'next'); cur=' aria-current="step"' if k==n else ''
        o+=f'<li class="{c}"{cur}><i aria-hidden="true"></i>{t}</li>'
    return o+'</ol>\n'

p=V+'import/form.blade.php';s=open(p).read();i=s.index('<div class="card"')
s=s[:i]+way(0)+'''<form class="rz-drop" method="POST" action="{{ route('m.import.map', $module) }}" enctype="multipart/form-data">
    @csrf
    <span class="rz-grid" aria-hidden="true">@for ($i = 0; $i < 12; $i++)<i></i>@endfor</span>
    <div>
        <h3><label for="rz-file">ملف CSV أو Excel</label></h3>
        <p>السطرُ الأول عناوينُ الأعمدة.</p>
        <input class="inp" id="rz-file" type="file" name="file" accept=".csv,.txt,.xlsx" required>
        @error('file')<div class="ferr">{{ $message }}</div>@enderror
        <div class="rz-do">
            <button class="btn p" type="submit">التالي: مطابقة الأعمدة</button>
            <a class="btn ghost" href="{{ route('m.index', $module) }}">إلغاء</a>
        </div>
    </div>
    <p class="rz-tip">الحقولُ المرجعية كالشركة يُكتب فيها <b>الاسم كما هو في النظام</b>، ويُحلّ تلقائياً.</p>
</form>
@endsection
'''
open(p,'w').write(s)
p=V+'import/map.blade.php';s=open(p).read();i=s.index('<form method="POST"');sel=s[s.index('                            <select class="inp" name="map'):s.index('                            </select>')+len('                            </select>\n')]
sel=sel.replace('<select class="inp" name="map[{{ $i }}]">','<select class="inp" name="map[{{ $i }}]" aria-label="حقلُ العمود {{ $h !== \'\' ? $h : $i + 1 }}">')
s=s[:i]+way(1)+'''{{-- عمودُ الملف يمينٌ وحقلُه يسار، وبينهما وصلةٌ: خضراءُ إن طُوبق، ومنقّطةٌ إن يُتجاهل --}}
<form method="POST" action="{{ route('m.import.run', $module) }}">
    @csrf
    <p class="rz-note">طوبقت الأعمدةُ المتشابهة تلقائياً. العمودُ بلا حقلٍ يُتجاهل.</p>
    <ul class="rz-map">
        @foreach ($headers as $i => $h)
            <li>
                <div class="rz-col"><b>{{ $h !== '' ? $h : 'عمود ' . ($i + 1) }}</b>
                    <small>{{ \\Illuminate\\Support\\Str::limit(collect($sample)->pluck($i)->filter()->implode('، '), 50) ?: 'بلا بيانات في العيّنة' }}</small></div>
                <i class="rz-wire" aria-hidden="true"></i>
'''+sel+'''            </li>
        @endforeach
    </ul>
    <div class="formfoot">
        <button class="btn p" type="submit">استيراد {{ number_format($total) }} صف</button>
        <a class="btn ghost" href="{{ route('m.import', $module) }}">ملف آخر</a>
    </div>
</form>
@endsection
'''
open(p,'w').write(s)
p=V+'import/result.blade.php';s=open(p).read();i=s.index('<div class="card"')
s=s[:i]+way(2)+'''@php $rzAll = max(1, $ok + count($skipped)); @endphp
<section class="rz-out">
    <div class="rz-sum"><div class="ok" style="flex:{{ max(.35, $ok / $rzAll) }}"><b>{{ number_format($ok) }}</b><span>سجل مستورد</span></div>
        <div class="{{ count($skipped) ? 'bad' : 'nil' }}" style="flex:{{ max(.25, count($skipped) / $rzAll) }}"><b>{{ count($skipped) }}</b><span>صف متخطى</span></div></div>
    @if (count($skipped))
        <h3>أسباب التخطي @if (count($skipped) > 15)<small>أول ١٥</small>@endif</h3>
        <ol>@foreach (array_slice($skipped, 0, 15) as $s)<li>{{ $s }}</li>@endforeach</ol>
    @endif
    <div class="rz-do">
        <a class="btn p" href="{{ route('m.index', $module) }}">فتح {{ $def['label'] }}</a>
        <a class="btn ghost" href="{{ route('m.import', $module) }}">استيراد ملف آخر</a>
    </div>
</section>
@endsection
'''
open(p,'w').write(s)
# ── رحلة العميل
p=V+'journey.blade.php';s=open(p).read();i=s.index('<div class="cards">')
src=s[s.index("        <b>من أين تُبنى الرحلة؟</b>")+len("        <b>من أين تُبنى الرحلة؟</b>"):s.index('    </div>\n</div>\n@endsection')]
s=s[:i]+'''{{-- المالُ أولاً: ما حُصّل من مجموع فواتيره، ثم الطريقُ بشهوره ومحطاته --}}
@php $jT = (float) $fin['total']; $jP = (float) $fin['paid']; $jL = $jT - $jP; $jPc = $jT > 0 ? max(0, min(100, $jP / $jT * 100)) : 0; $jHue = ['عرض سعر' => 'azure', 'عقد' => 'amber', 'اجتماع' => 'aqua', 'قرار' => 'violet', 'تعليق' => 'graphite']; $jM = null; @endphp
<section class="rz-pay">
    <div><b>{{ number_format($jT, 1) }}</b><span>إجمالي فواتيره</span></div>
    <figure><span role="img" aria-label="حُصّل {{ round($jPc) }}٪"><i style="width:{{ $jPc }}%"></i></span>
        <figcaption><span><b>{{ number_format($jP, 1) }}</b> حصّلناه منه</span><span class="{{ $jL > 0 ? 'late' : '' }}"><b>{{ number_format($jL, 1) }}</b> غير محصّل</span></figcaption></figure>
    <div><b>{{ collect($events)->where('label', 'عرض سعر')->count() }}</b><span>عروض سعر</span></div>
    <div><b>{{ collect($events)->where('label', 'عقد')->count() }}</b><span>عقود</span></div>
</section>
<ol class="rz-road">
    @forelse ($events as $e)
        @php $jd = substr($e['at'], 0, 10); $jk = substr($jd, 0, 7); @endphp
        @if ($jk !== $jM)<li class="mon"><bdi>{{ $jk }}</bdi></li>@php $jM = $jk; @endphp@endif
        <li class="{{ 'h-' . ($jHue[$e['label']] ?? 'teal') }}"><i aria-hidden="true">{{ $e['ico'] }}</i>
            <div><small>{{ $e['label'] }}@if ($e['status']) <span class="bdg {{ hub_tone($e['status']) }}">{{ $e['status'] }}</span>@endif</small>
                @if ($e['url'])<a href="{{ $e['url'] }}">{{ $e['title'] }}</a>@else<b>{{ $e['title'] }}</b>@endif</div>
            <time class="mono">{{ $jd }}</time></li>
    @empty
        <li class="nil">@include('partials.empty', ['icon' => '🧭', 'text' => 'لا أحداث بعد — العروض والعقود والاجتماعات والفواتير تظهر هنا تلقائياً'])</li>
    @endforelse
</ol>
<details class="rz-how"><summary>من أين تُبنى الرحلة؟</summary><div>'''+src+'''</div></details>
@endsection
'''
open(p,'w').write(s)
# ── خيط التتبع
p=V+'trace.blade.php';s=open(p).read()
s=re.sub(r'<div class="sub">\s*من الفكرة.*?</div>','<div class="sub">من الفكرة إلى النشر، مروراً بالسجل الذي بدأت منه</div>',s,1,re.S)
i=s.index('<div class="tracecols"');how=s[s.index('        الروابط صريحة'):s.index('    </div>\n</div>\n@endsection')]
s=s[:i]+'''<div class="rz-trace">
    @foreach ($order as $st)
        @php $c = $cols[$st]; $tn = $c ? $c['rows']->count() : 0; $here = $c && $c['rows']->contains('id', $id); @endphp
        <section class="{{ ! $c ? 'shut' : ($here ? 'here' : ($tn ? 'has' : 'none')) }}">
            <header><i aria-hidden="true">{{ $c ? $tn : '🔒' }}</i><h3>{{ $titles[$st] }}</h3><small>{{ $c ? $c['def']['label'] : 'محجوبة عن دورك' }}</small></header>
            @if (! $c)
                <p>لا تملك رؤية هذه الوحدة</p>
            @else
                <ul>
                @forelse ($c['rows'] as $r)
                    @php $sc = $c['def']['status'] ?? null; @endphp
                    <li class="{{ $r->id === $id ? 'me' : '' }}" @if ($r->id === $id) aria-current="true" @endif>
                        <a href="{{ route('m.show', [$st, $r->id]) }}">{{ \\Illuminate\\Support\\Str::limit((string) ($r->{$c['display']} ?? $r->id), 60) }}</a>
                        <span>@if ($sc && $r->{$sc})<b>{{ $r->{$sc} }}</b>@endif
                            @if ($st === 'feats' && isset($r->test) && $r->test)<b class="bdg {{ $r->test === 'نجح' ? 'ok' : ($r->test === 'فشل' ? 'bad' : '') }}">اختبار: {{ $r->test }}</b>@endif
                            <time class="mono">{{ optional($r->created_at)->format('m-d') }}</time></span>
                    </li>
                @empty
                    <li class="nil">لا سجلات في هذه المرحلة</li>
                @endforelse
                </ul>
                <a class="btn ghost xs" href="{{ route('m.index', $st) }}">فتح الوحدة</a>
            @endif
        </section>
    @endforeach
</div>
<details class="rz-how"><summary>كيف يُبنى الخيط؟</summary><div>
'''+how+'''</div></details>
@endsection
'''
open(p,'w').write(s)
# ── أثر الطلب
p=V+'system/trace.blade.php';s=open(p).read()
i=s.index('<div class="card" style="margin-bottom:12px">')
s=s[:i]+'''{{-- معرّفٌ واحد وخطٌّ واحد: كلُّ طبقةٍ كتبت شيئاً محطةٌ عليه بوقتها --}}
<header class="rz-rid">
    <bdi class="mono ltr">{{ $rid }}</bdi>
    @if ($external)<span class="bdg wn" title="أرسله العميلُ في X-Request-Id — لا يُفترَض تفرّدُه ولا يُشتقّ منه تخويل">خارجي</span>@endif
    @if ($rows)<span>{{ count($rows) }} أثر</span>@endif
    @unless ($isOwner)<small>تُعرض قيودُ التدقيق ضمن نطاقك فقط، وبقيةُ مصادر الأثر للمالك.</small>@endunless
</header>
@if ($kpis)
    @include('partials.cc.kpis', ['items' => $kpis])
@endif
<ol class="rz-hop">
    @forelse ($rows as $row)
        <li class="{{ 't-' . \\App\\Support\\Platform\\Severity::tone($row['severity']) }}">
            <time class="mono ltr">{{ $row['at'] }}</time><i aria-hidden="true"></i>
            <div>@if (! empty($row['url']))<a href="{{ $row['url'] }}">{{ $row['title'] }}</a>@else<b>{{ $row['title'] }}</b>@endif
                @if (! empty($row['why']))<p>{{ $row['why'] }}</p>@endif
                <small>{{ \\App\\Support\\Ops\\Correlation::KINDS[$row['kind']] ?? $row['kind'] }}، {{ \\App\\Support\\Platform\\Severity::label($row['severity']) }}@if (! empty($row['meta']['ip'])), <bdi class="mono ltr">{{ $row['meta']['ip'] }}</bdi>@endif</small></div>
        </li>
    @empty
        <li class="nil">@include('partials.empty', ['icon' => '🧵', 'text' => 'لا أثرَ محفوظاً لهذا المعرّف — معرّفٌ مجهول، أو طلبٌ لم يكتب شيئاً، أو أثرٌ قلّمه الاحتفاظ'])</li>
    @endforelse
</ol>
@if ($rows)<p class="sub">يُعرض حتى {{ \\App\\Support\\Ops\\Correlation::LIMIT }} صفٍّ من كل مصدر، الأقدمُ أولاً.</p>@endif
@endsection
'''
open(p,'w').write(s)