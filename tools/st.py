p='resources/views/settings/form.blade.php';s=open(p).read()
# 1) اللوحة شريطُ قراءات
s=s.replace("@include('partials.cc.kpis', ['items' => [","<div class=\"st-dash\">@include('partials.cc.kpis', ['items' => [",1)
i=s.index("]])\n",s.index("st-dash"));s=s[:i]+"]])</div>\n"+s[i+4:]
# 2) شريط البحث والفهرس
a=s.index('<div class="card" style="padding:10px 12px;margin-bottom:12px">');b=s.index("@if (session('warn'))")
idx='''<div class="st">
<nav class="st-ix" aria-label="أقسام الإعدادات">
    <input class="inp" id="setq" type="search" placeholder="ابحث في الإعدادات بالاسم أو بالأثر أو بالمفتاح" aria-label="ابحث في الإعدادات" autocomplete="off">
    <label class="st-only"><input type="checkbox" id="setrisk"><span>ذوات التحذير فقط <b>{{ $riskCount }}</b> من {{ $keyCount }}</span></label>
    <ul>
        @foreach ($groups as $gLabel => $items)
            @php $gc = collect($items)->filter(fn ($m, $k) => ($facts[$k]['stored'] ?? null) !== null)->count();
                $gw = collect($items)->filter(fn ($m) => trim((string) ($m['risk'] ?? '')) !== '')->count(); @endphp
            <li><a href="#g{{ $loop->index }}" data-pane="g{{ $loop->index }}"><b>{{ $gLabel }}</b><small>{{ count($items) }} {{ count($items) > 10 || count($items) < 3 ? 'مفتاحاً' : 'مفاتيح' }}@if ($gc)، {{ $gc }} مضبوط@endif</small>@if ($gw)<em title="{{ $gw }} بتحذير">{{ $gw }}</em>@endif</a></li>
        @endforeach
        <li class="st-sep"><a href="#runtimeflags" data-pane="runtimeflags"><b>رايات التشغيل</b><small>{{ $dash['flags'] ? $dash['flags'] . ' مرفوعة الآن' : 'كلها منزَّلة' }}</small></a></li>
        <li><a href="#odootest" data-pane="odootest"><b>اختبار أودو</b><small>جرّب الربط بعد حفظه</small></a></li>
        <li><a href="#transfer" data-pane="transfer"><b>نقل الإعدادات</b><small>تصدير واستيراد</small></a></li>
        <li><a href="#internal" data-pane="internal"><b>مفاتيح تديرها شاشاتها</b><small>{{ count($internal) }} مفتاحاً</small></a></li>
    </ul>
</nav>
<div class="st-main">
<p class="st-none" id="setnone" style="display:none">لا مفتاح يطابق بحثك. جرّب كلمةً من أثره، أو أوقف «ذوات التحذير فقط».</p>

'''
s=s[:a]+idx+s[b:]
s=s.replace('''@if (session('warn'))<div class="card" style="border-color:var(--wn);margin-bottom:12px">⚠️ {{ session('warn') }}</div>@endif
@if (session('err'))<div class="card" style="border-color:var(--bad);margin-bottom:12px">⛔ {{ session('err') }}</div>@endif''','''@if (session('warn'))<div class="st-say">⚠️ {{ session('warn') }}</div>@endif
@if (session('err'))<div class="st-say bad">⛔ {{ session('err') }}</div>@endif''')
s=s.replace('''    <div class="card" style="border-color:var(--bad);margin-bottom:12px">
        <h3>⛔ لم يُحفظ''','''    <div class="st-say bad">
        <h3>⛔ لم يُحفظ''').replace('<ul style="margin:6px 0 0;padding-inline-start:18px;line-height:2">','<ul>').replace('<div class="sub mono ltr" style="font-size:11px">{{ \\App\\Support\\Platform\\Settings::DEPENDS','<div class="mono ltr">{{ \\App\\Support\\Platform\\Settings::DEPENDS')
# 3) المعاينة: من ← إلى
s=s.replace('<div class="card" id="setprev" style="border-color:var(--p);margin-bottom:12px">\n        <h3>🔎 معاينةُ ما سيتغيّر — لم يُكتب شيءٌ بعد</h3>','<div class="st-prev" id="setprev">\n        <h3>معاينةُ ما سيتغيّر <small>لم يُكتب شيءٌ بعد</small></h3>')
a=s.index("            {{-- رأسٌ ثابتٌ بـ`scope=\"col\"`: `partials.cc.th` يبني رابط ‎?sort= ولا");b=s.index("            </table></div>\n        @endif",a)+len("            </table></div>\n")
s=s[:a]+'''            {{-- الترتيبُ من المتحكّم: الخطرُ أولاً ثم المفتاح --}}
            <ul class="st-diff">
                @foreach ($preview['rows'] as $row)
                    <li class="{{ $row['risky'] ? 'hot' : '' }}"><b>{{ $row['label'] }}</b><small class="mono ltr">{{ $row['key'] }}</small>
                        <span><del><bdi class="mono ltr">{{ $row['before'] }}</bdi></del><i aria-label="يصير">←</i><ins><bdi class="mono ltr">{{ $row['after'] }}</bdi></ins></span>
                        <em>{{ $row['risky'] ? '⚠️ عالي الخطورة' : 'عاديّ' }}@if ($row['secret']) 🔐 سرّ@endif</em></li>
                @endforeach
            </ul>
'''+s[b:]
# 4) المجموعات والصفوف
s=s.replace('class="lx-form" style="max-width:860px">','class="lx-form">')
s=s.replace('<div class="card setgrp" id="g{{ $gi }}" style="margin-bottom:14px">\n            <div class="crow" style="justify-content:space-between;gap:8px;flex-wrap:wrap">\n                <h3 style="margin:0">','<section class="setgrp st-pane" id="g{{ $gi }}">\n            <header class="st-gh">\n                <h3>')
s=s.replace('↺ استعادة افتراضي المجموعة</button>\n                @endif\n            </div>','↺ استعادة افتراضي المجموعة</button>\n                @endif\n            </header>')
a=s.index('                <div class="setrow" id="{{ $key }}"');b=s.index("            @endforeach\n        </div>\n    @endforeach\n\n    <div class=\"formfoot\">")
old=s[a:b]
ctl=old[old.index("                        @if (! empty($meta['readonly']))\n"):old.index("                    </div>\n\n                    <div class=\"sub\" style=\"line-height:1.9\">")]
ctl=ctl.replace('''                                   style="width:70px;height:38px;border:1px solid var(--ln);border-radius:9px;background:none;cursor:pointer">''','''                                   class="st-col" aria-label="{{ $meta['label'] ?? $key }}">''')
ctl=ctl.replace('''<label style="display:flex;gap:8px;align-items:center;cursor:pointer;width:max-content">
                                <input type="checkbox" name="{{ $input }}" value="1" @checked($on)>
                                <span class="sub">{{ $on ? 'مفعَّل' : 'مطفأ' }}</span>''','''<label class="st-sw">
                                <input type="checkbox" name="{{ $input }}" value="1" aria-label="{{ $meta['label'] ?? $key }}" @checked($on)>
                                <span></span>''')
ctl=ctl.replace('''<div class="crow" style="margin-bottom:6px">
                                    <img src="{{ asset('storage/' . $val) }}" alt="" style="height:44px;border-radius:9px;border:1px solid var(--ln)">''','''<div class="st-img">
                                    <img src="{{ asset('storage/' . $val) }}" alt="الشعار الحالي">''')
ctl=ctl.replace(' style="max-width:200px"',' class="inp ltr st-num"').replace('class="inp ltr" type="number"','type="number"').replace('<div class="ferr" style="margin-top:4px">','<div class="ferr">')
import re
ctl=re.sub(r'<(input|textarea) class="inp',r'''<\1 aria-label="{{ $meta['label'] ?? $key }}" class="inp''',ctl).replace(' class="inp ltr st-num">',''' class="inp ltr st-num" aria-label="{{ $meta['label'] ?? $key }}">''')
facts=old[old.index('                        {{-- الافتراضيُّ **الآليّ**'):old.index("                    {{-- (spec §7.6 · §48)")]
facts=facts[:facts.rindex("                    </div>")]
rest=old[old.index("                    {{-- (spec §7.6 · §48)"):]
rest=rest.replace(' style="margin-top:6px"','').replace(' class="sub"','')
rest=re.sub(r'<div style="margin-top:8px;padding:8px 10px;border-radius:9px;\s*background[^"]*">','<div class="st-risk">',rest)
rest=rest[:rest.rindex("                </div>")]
new='''                <div class="setrow {{ $risky ? 'hot' : '' }}" id="{{ $key }}" data-q="{{ mb_strtolower($hay) }}" data-risk="{{ $risky ? 1 : 0 }}">
                    <div class="st-nm">
                        <b>{{ $meta['label'] ?? $key }}</b>@if ($risky)<i title="اقرأ التحذير قبل تغييره">⚠️<span class="vh"> بتحذير</span></i>@endif
                        <p>{{ $meta['effect'] ?? '' }}</p>
                    </div>
                    <div class="st-ctl">
'''+ctl+'''                    </div>
                    <details class="st-more"><summary>{{ ($fact['stored'] ?? null) !== null ? 'مضبوط' : 'على افتراضيّه' }}<span class="vh"> — تفاصيل {{ $meta['label'] ?? $key }}</span></summary>
                      <div class="st-inf">
                        @if ($risky)
                            <div class="st-risk"><b>⚠️ ما ينكسر:</b> {{ $meta['risk'] }}</div>
                        @endif
                        <div class="st-tags"><bdi class="mono ltr">{{ $key }}</bdi>
'''+facts+'''                        </div>
'''+rest[:rest.index("                    @if ($risky)")]+'''                        {{-- (WP-9.3 · §7.8) استعادةُ الافتراضي **تكتب** القيمة المُعلَنة ولا تحذف الصفّ: حذفُه يُعيد
                             إشعالَ حارسٍ افتراضيُّه مُشغَّل أطفأه المالكُ عمداً. ولا زرَّ لما لا صفَّ له. --}}
                        @if (empty($meta['readonly']) && ($fact['stored'] ?? null) !== null)
                            <button class="btn ghost xs" type="submit" form="rstk{{ $gi }}_{{ $input }}"
                                    data-confirm="استعادةُ «{{ $meta['label'] ?? $key }}» إلى افتراضيّه؟@if (\\App\\Support\\Platform\\Settings::isHighRisk($key)) مفتاحٌ عالي الخطورة — سيُطلَب تأكيدُ هويتك.@endif">↺ أعده إلى افتراضيّه</button>
                        @endif
                      </div>
                    </details>
                </div>
'''
s=s[:a]+new+s[b:].replace("            @endforeach\n        </div>\n    @endforeach","            @endforeach\n        </section>\n    @endforeach",1)
s=s.replace('''    <div class="formfoot">
        <button class="btn p">حفظ كل الإعدادات</button>''','''    <div class="formfoot st-foot"><span id="setdirty" aria-live="polite"></span>
        <button class="btn p">حفظ كل الإعدادات</button>''')
# 5) ما تحت النموذج
s=s.replace('''<div class="card" style="max-width:860px;margin-top:12px">
    <h3>🔌 اختبار اتصال أودو</h3>''','''<section class="st-pane st-solo" id="odootest">
    <header class="st-gh"><h3>اختبار اتصال أودو</h3></header>''')
s=s.replace('''🔌 اختبار الاتصال الآن</button>
    </form>
</div>''','''🔌 اختبار الاتصال الآن</button>
    </form>
</section>''')
a=s.index('<div class="card" style="max-width:860px;margin-top:12px">\n    <h3>🔒 مفاتيح');b=s.index('<script @cspNonce>')
s=s[:a]+'''<section class="st-pane st-solo" id="internal">
    <header class="st-gh"><h3>مفاتيح تديرها شاشاتها</h3></header>
    <p class="sub">يقرؤها النظام كما يقرأ ما فوق، لكن تحريرها يدوياً يفصل القيمة عن الشاشة التي تبنيها.</p>
    <ul class="st-own">
        {{-- المدخلُ يقبل شكلين: نصّاً حرّاً (السبب وحده) أو مصفوفةً {why, owner_route, sensitive} --}}
        @foreach ($internal as $k => $meta)
            <li><bdi class="mono ltr">{{ $k }}</bdi>@if (! empty($meta['sensitive'])) <span title="يُخزَّن مشفَّراً ولا يُعرض">🔐</span>@endif
                <p>{{ $meta['why'] ?? '' }}</p>
                @if (! empty($meta['owner_route']) && \\Illuminate\\Support\\Facades\\Route::has($meta['owner_route']))
                    <a href="{{ route($meta['owner_route'], $meta['owner_params'] ?? []) }}">{{ ($meta['owner_label'] ?? '') !== '' ? $meta['owner_label'] : 'افتحها' }}</a>
                @else
                    <small>أمرُ طرفيةٍ أو حالةٌ داخلية</small>
                @endif</li>
        @endforeach
    </ul>
    <p class="sub">ولأي مفتاحٍ من الطرفية: <span class="mono ltr">php artisan hub:set key value</span></p>
</section>

{{-- ── Control Plane: Phase 9 (WP-9.4) — لوحتان مستقلّتان في ملفَّيهما ── --}}
@include('settings.runtime_flags')
@include('settings.transfer')
</div></div>
<script src="{{ asset('js/pages-access.js') }}?v={{ config('hub.version') }}" defer></script>
@endsection
'''
open(p,'w').write(s)

p='resources/views/settings/runtime_flags.blade.php';s=open(p).read()
c=s[:s.index('<div class="card"')]
c=c[:c.index("     ‏`partials.cc.th`")].rstrip()+' --}}\n'
open(p,'w').write(c+'''<section class="st-pane st-solo" id="runtimeflags">
    <header class="st-gh"><h3>رايات التشغيل <small>قراءةٌ فقط</small></h3></header>
    <p class="sub">تُبدَّل كلٌّ من شاشتها بتأكيد الهوية ويُسجَّل التبديل في التدقيق.</p>
    <ul class="st-flags">
        @forelse ($runtimeFlags ?? [] as $f)
            <li class="{{ $f['on'] ? 'up' : '' }}"><i aria-hidden="true"></i><b>{{ $f['label'] }}</b><span>{{ $f['on'] ? 'مرفوعة الآن' : 'منزَّلة' }}</span>
                <bdi class="mono ltr">{{ $f['key'] }}</bdi>
                @if ($f['url'] !== '')<a class="btn sm" href="{{ $f['url'] }}">افتح شاشتها</a>@else<small>شاشتُها غيرُ مسجَّلة في هذا التنصيب</small>@endif</li>
        @empty
            <li>لا رايةَ تشغيلٍ معرَّفة</li>
        @endforelse
    </ul>
    <p class="sub">حالةُ التجميدَين (التصدير وسكّ الرموز) من وضعية الأمان نفسِها، فرايةٌ نُسيت مرفوعةً تظهر في مركز الأمن أيضاً.</p>
</section>
''')
p='resources/views/settings/transfer.blade.php';s=open(p).read()
c=s[:s.index('<div class="card"')]
open(p,'w').write(c+'''<section class="st-pane st-solo" id="transfer">
    <header class="st-gh"><h3>نقل الإعدادات بين التنصيبات</h3></header>
    <div class="st-tr">
        <div><h4>التصدير</h4>
            <p>ملفُّ JSON لما ضُبط فعلاً هنا، مختوماً بالنسخة والتاريخ. لا يخرج فيه سرٌّ قطّ.</p>
            @if ($frozen)
                <div class="st-say">⚠️ <b>تجميدُ التصدير مرفوعٌ الآن</b>: كلُّ تصديرٍ مصدودٌ برمز ٤٢٣ حتى للمالك. يُنزَّل من <a href="{{ route('security.index') }}">مركز الأمان</a>.</div>
            @else
                <a class="btn p" href="{{ route('settings.export') }}">⬇️ صدّر الإعدادات (JSON)</a>
            @endif
        </div>
        <i aria-hidden="true">←</i>
        <div><h4>الاستيراد</h4>
            <p>الرفعُ يقرأ ويقارن ولا يكتب: ترى الحالي والقادم لكل مفتاح، ثم تؤكّد بزرٍّ مستقلّ.</p>
            <form method="POST" action="{{ route('settings.import') }}" enctype="multipart/form-data">
                @csrf
                <input class="inp" aria-label="ملف الإعدادات للاستيراد" type="file" name="file" accept=".json,application/json">
                <button class="btn">📤 اقرأ الملف واعرض الفرق</button>
            </form>
            @error('file')<div class="ferr">{{ $message }}</div>@enderror
        </div>
    </div>
    <details class="ax-hid"><summary>ما الذي لا يُنقل؟</summary><p class="sub">الأسرار: مفتاحٌ مشفَّرٌ بمفتاح تطبيقٍ آخر لا يُفَكّ هناك، فيُذكر اسمُه لتضبطه من شاشته. وصفوفُ الحالة التشغيلية (نبضاتُ المجدولات وآخرُ نجاح التكاملات والوضع التجريبي) لأن نقلها يكذب على مراقبة التنصيب الجديد. واستعادةُ نسخةٍ احتياطية كاملة شيءٌ آخر: <span class="mono ltr">php artisan hub:import</span></p></details>

    {{-- ═ الفرقُ والتأكيد — الخطوات ٣ إلى ٦ ═ --}}
    @if ($plan)
        <div class="st-prev">
            <h3>ملفٌّ مقروءٌ ينتظر تأكيدَك @if (! empty($plan['from']['version']))<small>من نسخة <bdi class="mono ltr">{{ $plan['from']['version'] }}</bdi></small>@endif</h3>
            <p>{{ count($plan['ok']) }} سيتغيّر، {{ count($plan['same']) }} بلا تغيير، {{ count($plan['bad']) }} مرفوض.@if (! empty($plan['risky'])) <b>فيه مفتاحٌ عالي الخطورة — يُطلب تأكيدُ هويتك.</b>@endif</p>
            @if ($plan['ok'])
                <ul class="st-diff">
                    @foreach ($plan['ok'] as $row)
                        <li class="{{ $row['risky'] ? 'hot' : '' }}"><b>{{ $row['label'] }}</b><small class="mono ltr">{{ $row['key'] }}</small>
                            <span><del><bdi class="mono ltr">{{ $row['before'] === '' ? '— (على افتراضيّه)' : \\Illuminate\\Support\\Str::limit($row['before'], 60) }}</bdi></del><i aria-label="يصير">←</i><ins><bdi class="mono ltr">{{ \\Illuminate\\Support\\Str::limit($row['after'], 60) }}</bdi></ins></span>
                            @if ($row['risky'])<em title="عالي الخطورة — يُطلب تأكيدُ الهوية قبل التطبيق">⚠️ عالي الخطورة</em>@endif</li>
                    @endforeach
                </ul>
                <form method="POST" action="{{ route('settings.import.apply') }}">
                    @csrf
                    <button class="btn p" data-confirm="تطبيقُ {{ count($plan['ok']) }} مفتاحاً على هذا النظام؟ تسري فوراً، ويُسجَّل كلُّ مفتاحٍ في تاريخ الإعدادات وسجل التدقيق.">✅ أكّد التطبيق</button>
                </form>
            @else
                @include('partials.empty', ['icon' => '📄', 'text' => 'لا مفتاحَ في هذا الملف يغيّر شيئاً على هذا النظام'])
            @endif
            @if ($plan['bad'])
                <h4>ما رُفض ولماذا</h4>
                <ul class="st-own">@foreach ($plan['bad'] as $row)<li><bdi class="mono ltr">{{ $row['key'] }}</bdi><p>{{ $row['why'] }}</p></li>@endforeach</ul>
            @endif
        </div>
    @endif
</section>
''')
p='public/js/pages-access.js';s=open(p).read()
s=s.replace("  var rf = document.getElementById('roleform');",'''  /* ═ الإعدادات: قسمٌ واحدٌ يُعرض، والبحثُ يفتحها كلَّها، والمرساةُ تفتح قسمَ مفتاحِها ═ */
  function settings(root) {
    var q = root.querySelector('#setq'), only = root.querySelector('#setrisk'), none = root.querySelector('#setnone'), dirty = root.querySelector('#setdirty');
    var panes = $$('.st-pane', root), links = $$('[data-pane]', root), foot = root.querySelector('.st-foot'), cur = '';
    function show(id) {
      cur = id; root.classList.remove('all');
      panes.forEach(function (p) { p.classList.toggle('on', p.id === id); p.style.display = ''; $$('.setrow', p).forEach(function (r) { r.style.display = ''; }); });
      links.forEach(function (a) { if (a.dataset.pane === id) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current'); });
      foot.hidden = !root.querySelector('.setgrp.on') && !dirty.textContent; none.style.display = 'none';
    }
    function run() {
      var t = (q.value || '').trim().toLowerCase(), r = only.checked, shown = 0;
      if (!t && !r) { show(cur || panes[0].id); return; }
      root.classList.add('all'); foot.hidden = false;
      panes.forEach(function (p) {
        if (!p.classList.contains('setgrp')) { p.style.display = 'none'; return; }
        var vis = 0;
        $$('.setrow', p).forEach(function (row) { var ok = (!t || row.dataset.q.indexOf(t) > -1) && (!r || row.dataset.risk === '1'); row.style.display = ok ? '' : 'none'; if (ok) { vis++; shown++; } });
        p.style.display = vis ? '' : 'none';
      });
      none.style.display = shown ? 'none' : '';
    }
    function go(hash, jump) {
      var el = hash && document.getElementById(hash), p = el && el.closest('.st-pane'); if (!p) return false;
      q.value = ''; only.checked = false; show(p.id);
      if (el !== p) { var d = el.querySelector('details'); if (d) d.open = true; el.classList.add('hit'); if (jump) el.scrollIntoView({ block: 'center' }); }
      return true;
    }
    root.classList.add('js');
    links.forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); history.replaceState(null, '', '#' + a.dataset.pane); go(a.dataset.pane); if (innerWidth < 901) root.querySelector('.st-main').scrollIntoView(); else scrollTo({ top: Math.min(scrollY, root.offsetTop) }); }); });
    addEventListener('hashchange', function () { go(decodeURIComponent(location.hash.slice(1)), true); });
    q.addEventListener('input', run); only.addEventListener('change', run);
    var form = root.querySelector('.lx-form'), first = {};
    function val(i) { return i.type === 'checkbox' ? i.checked : i.value; }
    $$('input,select,textarea', form).forEach(function (i) { if (i.name && i.type !== 'hidden') first[i.name] = val(i); });
    form.addEventListener('input', function (e) {
      var n = Object.keys(first).filter(function (k) { var i = form.elements[k]; return i && val(i) !== first[k]; });
      dirty.textContent = n.length ? n.length + (n.length > 10 || n.length < 3 ? ' تغيير' : ' تغييرات') + ' لم تُحفظ' : '';
      var row = e.target.closest('.setrow'); if (row) { row.classList.toggle('dirty', n.indexOf(e.target.name) > -1); if (row.dataset.risk === '1' && n.indexOf(e.target.name) > -1) row.querySelector('details').open = true; }
    });
    var err = root.querySelector('.st-pane .ferr'), plan = root.querySelector('#transfer .st-prev');
    if (!go(decodeURIComponent(location.hash.slice(1)), true)) show(err ? err.closest('.st-pane').id : plan ? 'transfer' : panes[0].id);
  }

  var st = document.querySelector('.st'); if (st) settings(st);
  var rf = document.getElementById('roleform');''')
open(p,'w').write(s)
p='design/pages/access.css';s=open(p).read()
s+='''
/* الإعدادات: فهرسٌ ثابتٌ وقسمٌ واحد، وكلُّ مفتاحٍ سطرٌ فيه اسمُه وأثرُه وأداتُه */
.st-dash .cards{display:flex;flex-wrap:wrap;gap:0;padding:4px 0;margin-bottom:16px;background:none}.st-dash .kpi{flex:1 1 150px;background:none!important;box-shadow:none!important;border-radius:0!important;border:0;border-inline-start:4px solid var(--rest)!important;padding:2px 16px!important;min-height:0}.st-dash .kpi:has(.wn){border-color:var(--amber)!important}
.st{display:grid;grid-template-columns:268px minmax(0,1fr);gap:20px;align-items:start}.st-ix{position:sticky;top:86px;max-height:calc(100vh - 100px);display:flex;flex-direction:column;gap:8px}.st-ix .inp{background-color:var(--tile);border-radius:20px;min-height:50px}.st-ix ul{list-style:none;margin:0;padding:0;overflow-y:auto;scrollbar-width:thin;display:grid;gap:2px}
.st-only{display:flex;gap:9px;align-items:center;font-size:13px;color:var(--text-2);padding:2px 10px;cursor:pointer}.st-only input{accent-color:var(--amber);width:18px;height:18px;margin:0}
.st-ix a{position:relative;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:0 10px;align-items:center;padding:9px 16px;border-radius:18px;color:var(--text)}.st-ix a b{font-weight:500;font-size:14.5px;line-height:1.5}.st-ix a small{grid-column:1;color:var(--text-3)}.st-ix a em{grid-area:1/2/3/3;font-style:normal;font-size:12.5px;font-weight:600;min-width:24px;height:24px;border-radius:8px;display:grid;place-items:center;background:var(--amber-c1);color:var(--amber-on)}.st-ix a:hover{background:var(--tile)}.st-ix a[aria-current]{background:var(--bone);color:var(--on-bone)}.st-ix a[aria-current] small{color:color-mix(in srgb,var(--on-bone) 74%,var(--bone))}.st-ix .st-sep{border-top:2px solid var(--line);margin-top:8px;padding-top:8px}
.st-main{min-width:0}.st.js:not(.all) .st-pane:not(.on){display:none}.st-pane{background:var(--tile);border-radius:32px;padding:10px 26px 16px;margin-bottom:14px;scroll-margin-top:90px}.st-gh{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding:14px 0 10px}.st-gh h3{font:600 22px/1.4 var(--font);margin:0}.st-gh small{font-weight:400;color:var(--text-3);font-size:13px}
.st-main .lx-form{margin:0;max-width:none}.st .setrow{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(200px,1fr) 128px;gap:0 24px;align-items:center;padding:16px 0;margin:0;border:0;border-top:1px solid var(--line);border-radius:0;background:none;position:relative;scroll-margin-top:100px}.setrow.hot::before,.setrow.dirty::before{content:"";position:absolute;inset-block:12px;inset-inline-start:-26px;width:7px;border-radius:0 7px 7px 0;background:var(--amber)}.setrow.dirty::before{background:var(--signal);box-shadow:0 0 0 1px var(--signal-ink)}.setrow.hit{animation:st-hit 1.8s ease-out}@keyframes st-hit{0%,40%{background:color-mix(in srgb,var(--signal) 30%,transparent)}}
.st-nm b{font-weight:600;font-size:15px}.st-nm i{font-style:normal;margin-inline-start:7px;color:var(--fourth)}.st-nm p{margin:2px 0 0;color:var(--text-3);font-size:13px;line-height:1.65;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}.setrow:has(details[open]) .st-nm p{-webkit-line-clamp:none}
.st-ctl .inp{width:100%}.st-ctl .st-num{max-width:170px;font-size:19px;font-weight:600;text-align:center;min-height:52px}.st-col{width:92px;height:52px;border:0;border-radius:18px;padding:5px;background:var(--up);cursor:pointer}.st-img{display:flex;gap:12px;align-items:center;margin-bottom:8px;font-size:13px}.st-img img{height:52px;border-radius:14px;background:var(--up);padding:5px}.st-img label{display:flex;gap:6px;align-items:center}
.st-sw{display:inline-flex;gap:12px;align-items:center;cursor:pointer;min-height:44px}.st-sw input{appearance:none;-webkit-appearance:none;margin:0;width:62px;height:36px;border-radius:99px;background:var(--rest);box-shadow:inset 0 0 0 1px var(--edge);position:relative;cursor:pointer;transition:background .2s}.st-sw input::before{content:"";position:absolute;top:4px;inset-inline-start:4px;width:28px;height:28px;border-radius:50%;background:var(--tile);box-shadow:0 1px 3px rgb(0 0 0/.3);transition:inset-inline-start .24s var(--spring)}.st-sw input:checked{background:var(--teal-c2)}.st-sw input:checked::before{inset-inline-start:30px;background:#fff}.st-sw span::after{content:"مطفأ";color:var(--text-3);font-size:13.5px}.st-sw input:checked+span::after{content:"مفعَّل";color:var(--text);font-weight:500}
.st-more{display:contents}.st-more summary{justify-self:end;list-style:none;cursor:pointer;font-size:13px;color:var(--text-3);min-height:36px;display:flex;align-items:center;gap:6px;padding:0 12px;border-radius:12px}.st-more summary::-webkit-details-marker{display:none}.st-more summary::after{content:"";width:7px;height:7px;border:solid currentColor;border-width:0 2px 2px 0;transform:rotate(45deg) translateY(-2px)}.st-more[open] summary::after{transform:rotate(225deg)}.st-more summary:hover{background:var(--up);color:var(--text)}
.st-more::details-content{grid-column:1/-1}.st-inf{grid-column:1/-1;margin-top:12px;border-radius:20px;background:var(--up);padding:14px 18px;font-size:13px;line-height:1.85;color:var(--text-2);display:grid;gap:7px;justify-items:start}.st-tags{display:flex;flex-wrap:wrap;gap:6px;align-items:center}.st-inf .bdg{background:var(--tile)}.st-risk{border-inline-start:6px solid var(--amber);padding-inline-start:13px;color:var(--text)}
.st-foot{position:sticky;bottom:0;display:flex;gap:8px;align-items:center;z-index:5;background:linear-gradient(transparent,var(--page) 40%)!important;padding:26px 0 14px!important}.st-foot[hidden]{display:none}.st-foot span:empty{display:none}.st-foot span{font-weight:600;background:var(--signal);color:var(--on-signal);border-radius:99px;padding:9px 16px;font-size:13.5px}
.st-say{border-radius:22px;padding:14px 20px;margin-bottom:12px;background:var(--tile);box-shadow:inset 0 0 0 2px var(--amber);line-height:1.8}.st-say.bad{box-shadow:inset 0 0 0 2px var(--critical)}.st-say h3{margin:0;font-size:16px}.st-say ul{margin:6px 0 0;padding-inline-start:18px}.st-none{border-radius:24px;padding:30px;text-align:center;color:var(--text-2);background:repeating-linear-gradient(135deg,color-mix(in srgb,var(--hatch) 13%,transparent) 0 2px,transparent 2px 8px)}
.st-prev{border-radius:28px;padding:18px 24px;margin:0 0 14px;background:var(--tile);box-shadow:inset 0 0 0 2px var(--signal-ink)}.st-prev h3{margin:0;font:600 19px/1.5 var(--font)}.st-prev h3 small{font-weight:400;color:var(--text-3);font-size:13px}.st-diff{list-style:none;margin:10px 0;padding:0}.st-diff li{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.6fr) auto;gap:0 18px;align-items:center;padding:10px 0;border-top:1px solid var(--line)}.st-diff b{font-weight:500}.st-diff small{color:var(--text-3);grid-row:2;justify-self:start}.st-diff span{grid-row:1/3;grid-column:2;display:flex;gap:10px;align-items:center;flex-wrap:wrap}.st-diff del{color:var(--text-3)}.st-diff ins{text-decoration:none;font-weight:600;background:var(--signal);color:var(--on-signal);border-radius:9px;padding:3px 10px}.st-diff i{font-style:normal}.st-diff em{font-style:normal;font-size:12.5px;color:var(--text-2)}.st-diff .hot em{color:var(--fourth);font-weight:600}
.st-own{list-style:none;margin:8px 0;padding:0}.st-own li{display:grid;grid-template-columns:minmax(0,220px) minmax(0,1fr) auto;gap:4px 18px;padding:11px 0;border-top:1px solid var(--line);align-items:baseline}.st-own bdi{overflow-wrap:anywhere;font-weight:500}.st-own p{margin:0;color:var(--text-2);font-size:13px;line-height:1.7}.st-own a{font-weight:500;text-decoration:underline;text-underline-offset:4px;color:var(--text)}.st-own small{color:var(--text-3)}
.st-flags{list-style:none;margin:10px 0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px}.st-flags li{position:relative;border-radius:22px;background:var(--up);padding:16px 18px;padding-inline-start:46px;display:grid;gap:3px;justify-items:start}.st-flags i{position:absolute;inset-inline-start:20px;top:16px;bottom:16px;width:4px;border-radius:4px;background:var(--edge)}.st-flags i::after{content:"";position:absolute;bottom:0;inset-inline-start:4px;width:15px;height:13px;background:var(--rest);border-start-end-radius:8px 6px;border-end-end-radius:8px 6px}.st-flags .up i::after{top:0;bottom:auto;background:var(--coral);height:17px;width:19px}.st-flags .up span{color:var(--coral-ink);font-weight:600}.st-flags bdi{font-size:12px;color:var(--text-3)}.st-flags .btn{margin-top:8px}
.st-tr{display:grid;grid-template-columns:1fr auto 1fr;gap:18px;align-items:center;margin:8px 0 14px}.st-tr>div{border-radius:24px;background:var(--up);padding:18px 22px;height:100%}.st-tr h4{margin:0;font:600 17px var(--font)}.st-tr p{color:var(--text-2);font-size:13.5px;line-height:1.8;margin:4px 0 12px}.st-tr>i{font-style:normal;font-size:26px}.st-tr form{display:grid;gap:8px;justify-items:start}.st-tr .inp{width:100%;background-color:var(--tile)}
@media (max-width:1180px){.st{grid-template-columns:220px minmax(0,1fr)}.st .setrow{grid-template-columns:minmax(0,1fr) minmax(180px,.8fr)}.st-more summary{justify-self:start;padding:0}.st-more summary:hover{background:none}}
@media (max-width:900px){.st{grid-template-columns:minmax(0,1fr);gap:10px}.st-ix{position:static;max-height:none}.st-ix ul{display:flex;overflow-x:auto;scrollbar-width:none;padding:4px 0}.st-ix li{flex:none}.st-ix .st-sep{border:0;margin:0;padding:0}.st-ix a{background:var(--tile);min-height:48px;padding:7px 15px}.st-ix a small{display:none}.st-ix a em{grid-area:auto}.st-pane{border-radius:26px;padding:6px 18px 12px}.st .setrow{grid-template-columns:minmax(0,1fr);gap:10px}.setrow.hot::before,.setrow.dirty::before{inset-inline-start:-18px}.st-foot{bottom:84px;flex-wrap:wrap}.st-more summary{min-height:44px}.st-tr{grid-template-columns:1fr}.st-tr>i{justify-self:center;transform:rotate(-90deg)}.st-own li,.st-diff li{grid-template-columns:minmax(0,1fr)}.st-diff span,.st-diff small{grid-column:1;grid-row:auto}.st-dash .kpi{flex:1 1 44%}}
@media (prefers-reduced-motion:reduce){.setrow.hit{animation:none;box-shadow:inset 0 0 0 2px var(--signal-ink)}.st-sw input,.st-sw input::before{transition:none}}
'''
open(p,'w').write(s)
