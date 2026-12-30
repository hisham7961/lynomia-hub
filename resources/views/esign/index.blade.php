@extends('layouts.app')
@section('title', 'توقيع العقود')
@section('content')
@php
    // العدُّ من المرشَّح كلِّه لا من الستّين المعروضة (W-5)
    $dead = ['رُفض', 'ملغي', 'ملغى'];
    $lanes = [
        ['بانتظار الموافقة', 'عند الموافِق', 'لا يصل الموقّعين قبل اعتماده', ['بانتظار الموافقة'], 'violet'],
        ['بانتظار التوقيع', 'عند الموقّعين', 'خرج إليهم وينتظر توقيعهم', ['بانتظار التوقيع'], 'amber'],
        ['وُقّع', 'وُقّع', 'اكتمل وله شهادة', ['وُقّع'], 'teal'],
        ['رُفض', 'مرفوض أو ملغى', 'توقّفت دورته', $dead, 'graphite'],
    ];
    $known = collect($lanes)->pluck(3)->flatten()->all();
    if ($requests->reject(fn ($q) => in_array($q->status, $known, true))->isNotEmpty()) $lanes[] = ['غيره', 'حالاتٌ أخرى', '', null, 'graphite'];
@endphp
<div class="lx-head" style="--mh:{{ hub_mod_look('contracts')['color'] }}">
    <span class="lx-ico">✍️</span>
    <div><h2>توقيع العقود الإلكتروني <span class="lx-count">{{ $requestsN }} وثيقة@if ($reqCapped) — من أحدثِ ٢٠٠ طلب@endif</span></h2></div>
    <div class="spacer"></div>
    <button class="btn p sm" type="button" data-open-target="#escreate">＋ طلب توقيع جديد</button>
</div>

@if (session('sign_link'))
    <div class="wq-link"><b>الرابط الخاص للعميل</b><code class="mono ltr">{{ session('sign_link') }}</code>
        <button class="btn sm" type="button" data-copy="{{ session('sign_link') }}" data-copied="✓ نُسخ">نسخ</button>
        <p>أرسله للعميل، وكلمةَ السر <b>بقناةٍ أخرى</b>. يصلك إشعارٌ عند الفتح وعند التوقيع.</p></div>
@endif

{{-- مكتبُ التوقيع: ظرفٌ لكل طلب في موضعه من الطريق، وموقّعوه محطّاتٌ على خطّه --}}
<ol class="wq-stages">
    @foreach ($lanes as [$k, $name, $why, $set, $hue])
        @php $n = $set ? (int) collect($set)->sum(fn ($x) => (int) ($byStatus[$x] ?? 0)) : (int) $byStatus->except($known)->sum(); @endphp
        <li class="{{ 'h-' . $hue }} {{ $n ? '' : 'nil' }}">@if ($n)<a href="#wq-lane-{{ $loop->index }}"><b>{{ $n }}</b><span>{{ $name }}<small>{{ $why }}</small></span></a>@else<span class="z"><b>0</b><span>{{ $name }}<small>{{ $why }}</small></span></span>@endif</li>
    @endforeach
</ol>
@if ($requests->isEmpty())<div class="wq-first"><span class="wq-env" aria-hidden="true"></span><p><b>لا طلبات بعد</b>أنشئ أول طلب توقيع من النموذج أدناه، فيظهر ظرفُه هنا ويمشي على مراحله.</p></div>@endif
<div class="wq-lanes">
@foreach ($lanes as [$k, $name, $why, $set, $hue])
    @php $in = $requests->filter(fn ($q) => $set ? in_array($q->status, $set, true) : ! in_array($q->status, $known, true)); @endphp
    @continue($in->isEmpty())
    <section class="wq-lane {{ 'h-' . $hue }} {{ $in->count() > 3 ? 'many' : '' }}" id="wq-lane-{{ $loop->index }}"><h3>{{ $name }} <small>{{ $in->count() }}</small></h3>
    <div class="wq-envs">
    @foreach ($in as $q)
        @php
            $sgs = $signers[$q->id] ?? collect(); $off = in_array($q->status, $dead, true) || $q->cancelled_at;
            $stops = $sgs->isNotEmpty() ? $sgs->map(fn ($s) => [$s->name, $s->role, $s->status, $s->email])->all() : [[$q->signer_name ?: 'موقّع واحد', 'بكلمة سر', $q->status, null]];
        @endphp
        <article class="wq-en {{ $off ? 'off' : ($q->status === 'وُقّع' ? 'sealed' : '') }}">
            <header>
                <h4><a href="{{ route('esign.doc', $q->id) }}">{{ \Illuminate\Support\Str::limit($q->title, 60) }}</a></h4>
                <p>@if ($l = $q->linkLabel())<a href="{{ $q->linkUrl() }}">{{ $l }}</a>@endif <span class="mono ltr">{{ $q->verify_code }}</span></p>
                @if (! $set)<span class="bdg wn">{{ $q->status }}</span>@endif
            </header>
            <ol class="wq-way flat">
                <li class="{{ $q->sent_at || in_array($q->status, ['بانتظار التوقيع', 'وُقّع'], true) ? 'done' : 'now' }}"><b>{{ $q->sent_at ? 'أُرسل' : 'أُنشئ' }}</b><small>{{ ($q->sent_at ?? $q->created_at)?->format('m-d') }}</small></li>
                @if ($q->status === 'بانتظار الموافقة' && ($ap = ($apSteps[$q->id] ?? null)))<li class="now"><b>مرحلة {{ $ap->stage }}</b><small>{{ $ap->label ?: $ap->kind }}</small></li>@endif
                @foreach ($stops as [$sn, $sr, $ss, $se])<li class="{{ $ss === 'وُقّع' ? 'done' : ($ss === 'رُفض' || ($off && $loop->last) ? 'bad' : ($q->status === 'بانتظار التوقيع' ? 'now' : '')) }}" title="{{ $sr }}، {{ $ss }}{{ $se ? '، ' . $se : '' }}"><b>{{ \Illuminate\Support\Str::limit($sn, 18) }}</b><small>{{ $q->cancelled_at && $ss !== 'وُقّع' ? 'أُلغي' : $ss }}</small></li>@endforeach
            </ol>
            <p class="wq-m">{{ $q->opens ? 'فُتح ' . $q->opens . ' مرة' : 'لم يُفتح بعد' }}@if ($q->opened_at)، آخرها {{ $q->opened_at->format('m-d H:i') }}@endif @if ($q->signed_at)، وُقّع {{ $q->signed_at->format('Y-m-d H:i') }}@endif @if ($q->signed_ip) <bdi class="mono">{{ $q->signed_ip }}</bdi>@endif</p>
            <div class="wq-do">
                <a class="btn ghost xs" href="{{ route('esign.doc', $q->id) }}">الوثيقة</a>
                @if ($q->status === 'وُقّع')
                    <a class="btn ghost xs" href="{{ route('esign.cert', $q->id) }}" title="شهادة الإتمام بسجل الأدلة">الشهادة</a>
                @endif
                @if ($sgs->count() > 0)
                    <details class="inline sglinks"><summary class="btn ghost xs">الروابط ({{ $sgs->count() }})</summary>
                        <div class="sgpop">
                            @foreach ($sgs as $s)
                                <div class="sgrow2">
                                    <span class="bdg {{ hub_tone($s->status) }}">{{ $s->status }}</span>
                                    <b>{{ \Illuminate\Support\Str::limit($s->name, 22) }}</b>
                                    <span class="sub">{{ $s->role }}</span>
                                    <span class="spacer"></span>
                                    <button class="btn ghost xs" type="button"
                                            data-copy="{{ route('sign.show', $s->token) }}" data-copied="✓">نسخ</button>
                                </div>
                            @endforeach
                        </div>
                    </details>
                @else
                    <button class="btn ghost xs" type="button"
                            data-copy="{{ route('sign.show', $q->token) }}" data-copied="✓ نُسخ">نسخ الرابط</button>
                @endif
                @if ($q->status === 'بانتظار التوقيع' && ! $q->cancelled_at)
                    <form method="POST" action="{{ route('esign.resend', $q->id) }}" class="inline">@csrf
                        <button class="btn ghost xs" title="تذكير بريدي للموقّعين المعلقين">ذكّر</button></form>
                    {{-- **تمديدُ الصلاحية**: المتحكّمُ والمسارُ كانا مبنيَّين ومحروسَين
                         ومُوثَّقَين منذ v2.121 **بلا بابٍ واحدٍ إليهما** — فرابطٌ
                         أوشك على الانتهاء والموقّعُ لم يوقّع بعدُ كان يُجبر صاحبَه
                         على الإلغاء وإنشاء طلبٍ جديد: تنقطع سلسلةُ الأدلة ويبدأ
                         الموقّعُ من الصفر، وهو بالضبط ما بُني `extend` لتفاديه. --}}
                    <details class="inline"><summary class="btn ghost xs" title="تمديد صلاحية الرابط">مدّد</summary>
                        <form method="POST" action="{{ route('esign.extend', $q->id) }}" class="wq-mini">@csrf
                            {{-- الافتراضيُّ من الإعداد نفسِه الذي يُنشئ به الرابط، لا رقمٌ مُلفَّق --}}
                            <input class="inp" type="number" name="days" min="1" max="365"
                                   value="{{ (int) (setting('esign.link_days_default') ?: 7) }}"
                                   aria-label="عدد الأيام">
                            <button class="btn xs">مدِّد</button>
                            @if ($q->expires_at)<span class="sub">تنتهي {{ $q->expires_at->format('Y-m-d') }}</span>@endif
                        </form>
                    </details>
                    <form method="POST" action="{{ route('esign.cancel', $q->id) }}" class="inline">@csrf
                        <button class="btn ghost xs dn" data-confirm="إلغاء الطلب وإبطال كل روابطه؟" title="إلغاء الطلب">ألغِ</button></form>
                @endif
                @if ($q->status === 'بانتظار الموافقة' && ($ap = ($apSteps[$q->id] ?? null))
                     && \App\Support\Documents\ContractApprovals::canDecide(auth()->user(), $ap))
                    <details class="inline"><summary class="btn ghost xs">قرار المرحلة</summary>
                        <form method="POST" action="{{ route('esign.approve', $q->id) }}" class="wq-mini">@csrf
                            <input class="inp" name="note" maxlength="400" aria-label="ملاحظة أو سبب الرفض" placeholder="ملاحظة / سبب الرفض">
                            <button class="btn xs p">اعتماد</button>
                            <button class="btn xs dn" formaction="{{ route('esign.reject', $q->id) }}">رفض</button>
                        </form>
                    </details>
                @endif
            </div>
        </article>
    @endforeach
    </div></section>
@endforeach
</div>

{{-- ═ الإنشاء: المعالجُ نفسه بخطواته — في لوحةٍ قابلةٍ للطيّ تنفتح عند الحاجة ═ --}}
<details class="wq-panel wq-new" id="escreate" {{ $requests->isEmpty() ? 'open' : '' }}>
    <summary>طلب توقيع جديد <span class="sub">— قالبٌ أو نصٌّ حر، موقّعون متعددون، وخيارات تحقّق</span></summary>
    <div class="wq-pb">
        {{-- معالج بخطوات: قالب ← ربط ← متغيرات ← خيارات وإرسال — بلا JS تظهر الأقسام تباعاً --}}
        <div class="wchips" aria-hidden="true">
            <button type="button" class="wchip on">القالب</button>
            <button type="button" class="wchip">الربط</button>
            <button type="button" class="wchip">المتغيرات</button>
            <button type="button" class="wchip">الإرسال</button>
        </div>
        <form method="POST" action="{{ route('esign.store') }}" class="row lx-form" id="esignform">
            @csrf
            <div data-wstep class="fw">
                <div class="fld fw"><label>عنوان الطلب <b class="req">*</b></label>
                    <input class="inp" name="title" required maxlength="200" value="{{ $preTitle ?? '' }}" placeholder="مثال: عقد خدمات — مطاعم الذواقة"></div>
                <div class="fld fw"><label>القالب <span class="sub">— أو اتركه واكتب النص حراً في خطوة المتغيرات</span></label>
                    <select class="inp" name="template_id" id="tplsel">
                        <option value="">بلا قالب — سأكتب العقد كاملاً</option>
                        @foreach ($templates->whereNull('archived_at') as $t)
                            <option value="{{ $t->id }}" data-vars='@json($t->vars())'>{{ $t->name }}{{ $t->kind ? ' · ' . $t->kind : '' }}</option>
                        @endforeach
                    </select></div>
            </div>
            <div data-wstep class="fw">
                <div class="fld fw"><label>ربط بجهة (عميل، موظف، شركة…) <span class="sub">· يملأ متغيرات الطرف الثاني تلقائياً</span></label>
                    <select class="inp" name="link" id="linksel">
                        <option value="">— بلا ربط —</option>
                        @foreach ($links as $glabel => $g)
                            <optgroup label="{{ $glabel }}">
                                @foreach ($g['rows'] as $rid => $rname)
                                    <option value="{{ $g['module'] }}:{{ $rid }}" @selected(($preLink ?? '') === $g['module'] . ':' . $rid)>{{ \Illuminate\Support\Str::limit($rname, 44) }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <input type="hidden" name="link_module" id="link_module">
                    <input type="hidden" name="link_id" id="link_id">
                    {{-- قادمٌ من ورقة تصريح عهدة: الطلبُ يُربَط **بالتصريح نفسه** لا
                         بالأصل وحده، فتعرض الورقةُ حالةَ توقيعها ولا يُخمَّن أيُّ
                         طلبٍ يخصّ أيَّ تصريح حين تتعدّد تصاريحُ الأصل الواحد --}}
                    @if (request('permit'))
                        <input type="hidden" name="permit" value="{{ request('permit') }}">
                        <div class="sub">سيُربط هذا الطلب بتصريح العهدة الذي جئت منه.</div>
                    @endif
                </div>
                <div class="fld fw"><label>ربط بعقد (اختياري) <span class="sub">· يملأ رقم العقد وقيمته وتواريخه تلقائياً</span></label>
                    <select class="inp" name="contract_id"><option value="">— بلا ربط —</option>
                        @foreach ($contracts as $cid => $ct)<option value="{{ $cid }}" @selected(($preContract ?? null) === $cid)>{{ \Illuminate\Support\Str::limit($ct, 40) }}</option>@endforeach
                    </select></div>
            </div>
            <div data-wstep class="fw">
                <div class="fld fw" id="varszone" data-reg='@json($registry)'>
                    <label>نص العقد الحر</label>
                    <textarea class="inp" name="free_body" rows="8" placeholder="اكتب نص العقد كاملاً هنا… (وستحرّره لاحقاً بحرية أيضاً)">{{ old('free_body') }}</textarea>
                </div>
                <div class="sub fw">الحقول الفارغة ذات المصدر تُملأ تلقائياً من السجل المربوط، والإلزامية <b class="req">*</b> لا يُنشأ الطلب بدونها.</div>
            </div>
            <div data-wstep class="fw">
                {{-- v2.120: موقّعون متعددون — كلٌّ برابطه ورمزه البريدي؛ بلا صفوف = المسار
                     القديم (موقّع واحد بكلمة سر تُنقل يدوياً) --}}
                <div class="fld fw" data-wq-group>
                    <label>الموقّعون <span class="sub">— أضف موقّعين ببريدهم فيتسلم كلٌّ رابطه ورمز تحقق خاصاً؛ اتركها فارغة للمسار اليدوي بكلمة سر</span></label>
                    <div id="signerrows"></div>
                    <input type="hidden" name="signers" id="signersjson">
                    <div class="wq-do">
                        <button class="btn ghost xs" type="button" id="addsigner">＋ موقّع</button>
                        <span class="spacer"></span>
                        <label class="chk sub">وضع التوقيع
                            <select class="inp" name="mode">
                                <option value="متوازٍ">متوازٍ — الكل معاً</option>
                                <option value="متسلسل">متسلسل — بالترتيب</option>
                            </select></label>
                    </div>
                </div>
                {{-- خيارات هذا الطلب — أنت تختار لكل عقدٍ ما يلزمه --}}
                <div class="fld fw" data-wq-group>
                    <label>متطلبات التوقيع لهذا العقد</label>
                    <label class="chk"><input type="checkbox" name="opt_selfie" value="1"> طلب صورة تحقق بالكاميرا (سيلفي) لحظة التوقيع</label>
                    <label class="chk"><input type="checkbox" name="opt_idno" value="1"> رقم الهوية/السجل إلزامي</label>
                    <label class="chk"><input type="checkbox" name="opt_decline" value="1" checked> السماح للطرف الآخر برفض التوقيع (مع ذكر السبب)</label>
                    <label class="chk">صلاحية الرابط
                        <input class="inp" type="number" name="expire_days" min="1" max="365" value="{{ setting('esign.link_days_default') }}" placeholder="∞" style="width:80px"> يوماً (فارغ = بلا انتهاء)</label>
                </div>
                <div class="fld"><label>كلمة سر الرابط <span class="sub">— إلزامية للمسار اليدوي؛ الموقّعون البريديون يتسلمون رموزهم آلياً</span></label>
                    <input class="inp" name="pass" id="passinput" minlength="4" maxlength="80" placeholder="يدخلها العميل قبل العرض"></div>
            </div>
            <div class="fw wq-foot">
                <button class="btn ghost sm" type="button" id="wprev" hidden>→ السابق</button>
                <span class="spacer"></span>
                <button class="btn ghost sm" type="button" id="esignpreview">معاينة الوثيقة</button>
                <button class="btn sm" type="button" id="wnext">التالي ←</button>
                <button class="btn p" id="wsend" hidden>إنشاء الرابط الخاص</button>
            </div>
        </form>
    </div>
</details>

{{-- ═ القوالب: رفُّ أوراقٍ جاهزة — التحرير والأرشفة والإنشاء كما هي ═ --}}
<details class="wq-panel" @if ($requests->isEmpty()) open @endif>
    <summary>القوالب <span class="lx-count">{{ $templates->count() }}</span></summary>
    <div class="wq-pb">
        <ul class="wq-tpls">
        @foreach ($templates as $t)
            <li class="{{ $t->archived_at ? 'off' : '' }}">
                <a href="{{ route('esign.tpl.edit', $t->id) }}"><b>{{ $t->name }}</b>@if ($t->kind)<small>{{ $t->kind }}</small>@endif<small>{{ $t->descr }}</small></a>
                <p>النسخة {{ $t->version ?: 1 }}، {{ count($t->vars()) }} متغيّر@if ($t->archived_at)، مؤرشف@endif</p>
                <div class="wq-do"><a class="btn ghost xs" href="{{ route('esign.tpl.edit', $t->id) }}">تحرير</a>
                <form method="POST" action="{{ route('esign.tpl.archive', $t->id) }}">@csrf
                    <button class="btn ghost xs" title="{{ $t->archived_at ? 'استعادة' : 'أرشفة — تختفي من الإرسال وتبقى وثائقها' }}">{{ $t->archived_at ? 'استعِد' : 'أرشِف' }}</button></form>
                <form method="POST" action="{{ route('esign.tpl.destroy', $t->id) }}" data-confirm="حذف القالب «{{ \Illuminate\Support\Str::limit($t->name, 30) }}»؟ الأرشفة أسلم.">
                    @csrf @method('DELETE')<button class="btn ghost xs" aria-label="حذف القالب {{ $t->name }}">حذف</button></form></div>
            </li>
        @endforeach
            <li class="add"><details>
                <summary>＋ قالب جديد</summary>
                <form method="POST" action="{{ route('esign.tpl.store') }}">
                    @csrf
                    <input class="inp" name="name" required maxlength="160" aria-label="اسم القالب" placeholder="اسم القالب">
                    <input class="inp" name="kind" maxlength="80" aria-label="نوع القالب" placeholder="النوع (خدمات، NDA…)">
                    <textarea class="inp" name="body" required rows="7" aria-label="نص العقد" placeholder="نص العقد — المتغيرات بين أقواس {اسم_العميل} {المبلغ}"></textarea>
                    <p class="wq-nil">بعد الحفظ افتح «تحرير» لبناء البنود المهيكلة وإدراج المتغيرات.</p>
                    <button class="btn sm">حفظ القالب</button>
                </form>
            </details></li>
        </ul>
    </div>
</details>

<div class="modal" id="pvmodal" hidden>
    <div class="modalbox" style="max-width:760px">
        <button class="mclose" type="button" data-hide-target="#pvmodal" aria-label="إغلاق">✕</button>
        <div id="pvbody"></div>
    </div>
</div>

<script @cspNonce>
// تفكيك اختيار الجهة «module:id» إلى حقلين مخفيين
var linksel = document.getElementById('linksel');
function splitLink() {
    var p = (linksel.value || '').split(':');
    document.getElementById('link_module').value = p[0] || '';
    document.getElementById('link_id').value = p[1] || '';
}
if (linksel) { linksel.addEventListener('change', splitLink); splitLink(); /* تهيئة مسبقة من رابط الجهة */ }

</script>
@endsection
