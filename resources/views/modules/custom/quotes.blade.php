@use('App\Support\Platform\Modules\FieldMask')
{{-- بنّاء العرض المهنيّ: بنودٌ مهيكلة، مراحلُ دفع، وربحيةٌ داخلية مخفيّة عن العميل --}}
@php
    // `$row` بلا المحجوب للعرض، و`$full` للحساب والقدرة وحدَهما
    $qHid = fn (string|array $k) => FieldMask::hidden('quotes', $k);
    // البندُ والدفعةُ أجزاءُ الإجماليّ: من حُجب عنه الكلُّ لا يجمعه من أجزائه
    $qNoSum = $qHid(['total', 'amount']);
    $qNum = fn ($v, string|array $k = []) => $qNoSum || $qHid($k) ? FieldMask::TEXT : number_format((float) $v, 3);
    $qNoSt = $qHid('status');
    $qLines = $qHid('items') ? collect() : $row->lines()->get();
    $qMs = $row->milestones()->get();
    $qLocked = in_array($full->status, ['مقبول', 'محوّل'], true);
    // الحالةُ المحجوبةُ لا تُقرأ من غياب أدوات التحرير: الخادمُ يردّ تعديلَ المجمَّد
    $canEdit = hub_can(auth()->user(), 'quotes', 'e') && ($qNoSt || ! $qLocked);
    // الربحيةُ الداخلية تظهر فقط لمن لا يُخفى عنه حقلُ التكلفة (قواعد الدور)
    $showInternal = ! $qHid('cost');
    // كتالوجُ الخدمات المنطَّق — لملء البند من مصدرٍ واحد (CPQ)
    $qServices = \Illuminate\Support\Facades\Schema::hasTable('services')
        ? hub_scope(\App\Models\Service::query(), 'services')->orderBy('name')->limit(400)->get(['id', 'name'])
        : collect();
    $modeLabels = ['required' => 'أساسيّ', 'optional' => 'اختياريّ', 'alternative' => 'بديل', 'addon' => 'إضافة'];
    $qMeta = (array) $row->meta;
    // (الجولة 2 · G18ب) حقيقةُ التحويل لا أثرُه في meta وحدَه: مشروعٌ مرتبطٌ بالعمود
    // كان يبقى خفيّاً فتقول الشاشةُ «لم يُحوَّل» ومشروعُه قائم.
    $qPrjId = $qHid('projectId') ? null : $full->linkedProjectId();
    if ($qHid('engagementId')) unset($qMeta['engagement_id']);
    if ($qHid('projectId')) unset($qMeta['project_id']);
@endphp

{{-- عرض ٣٦٠: سلسلةُ الأثر التجاريّ — من العميل حتى المشروع والفاتورة بنقرة --}}
@if ($row->client_id || $qPrjId || array_intersect_key($qMeta, array_flip(['contract_id','engagement_id','project_id','invoice_id'])))
<nav class="wq-chn" aria-label="سلسلةُ الأثر التجاريّ"><h3>سلسلةُ الأثر التجاريّ</h3><ol>
    @if ($row->client_id)<li><a href="{{ route('m.show', ['clients', $row->client_id]) }}">العميل</a></li>@endif
    <li class="me"><b aria-current="page">{{ $row->doc_no }}</b></li>
    @foreach ([['contract_id', 'contracts', 'العقد'], ['engagement_id', 'engagements', 'الارتباط']] as [$k, $mk, $t])@if (! empty($qMeta[$k]))<li><a href="{{ route('m.show', [$mk, $qMeta[$k]]) }}">{{ $t }}</a></li>@endif @endforeach
    @if ($qPrjId)<li><a href="{{ route('m.show', ['projects', $qPrjId]) }}">المشروع</a></li>@endif
    @if (! empty($qMeta['invoice_id']))<li><a href="{{ route('m.show', ['fin', $qMeta['invoice_id']]) }}">الفاتورة</a></li>@endif
</ol></nav>
@endif

{{-- الفعلُ الأفضلُ التالي (محرّك NextAction) — الخطوةُ المنطقيةُ حسب حالة العرض --}}
@php
    $qNext = \App\Support\Insights\NextAction::for('quotes', $full);
    /*
     * (الجولة 2 · G18ب) **الخطوةُ تفعل أو لا تُعرض**: كان chip «حوّله لمشروعٍ
     * وارتباط» رابطاً إلى الصفحة التي أنت فيها — وعدٌ يعيد التحميلَ ولا يفعل شيئاً،
     * ويُقال معه «قُبل ولم يُحوَّل» ولو كان للعرض مشروعٌ مرتبطٌ فعلاً. تُنزع الخطوةُ
     * الميتةُ من الشرائح، ويحلّ محلَّها الفعلُ الحقيقيُّ خلف بوّابته هو
     * (Quote::convertGate — عينُ بوّابة المتحكّم)، أو لا شيءَ إن كان ممنوعاً:
     * سببُ المنع مكتوبٌ في بطاقة «مسار العرض» أعلاه، فلا يتكرّر هنا.
     */
    $qShowUrl = route('m.show', ['quotes', $row->id]);
    $qNext = array_values(array_filter($qNext, fn ($s) => ! (($s['url'] ?? '') === $qShowUrl
        && str_starts_with((string) ($s['label'] ?? ''), 'حوّله لمشروع'))));
    // مشروعٌ مرتبطٌ بالعمود وحدَه: المحرّكُ لا يعرفه فيُعرض فتحُه هنا (لا تكرارَ حين يعرفه)
    $qOpenPrj = $qPrjId && empty($qMeta['project_id']);
    $qActPrj = ! $qHid(['status', 'projectId']) && ! $qPrjId && $row->status === 'مقبول' && ! $row->trashed()
        && $full->convertGate('project') === null;
@endphp
@if (! empty($qNext) || $qOpenPrj || $qActPrj)
<section class="wq-next solo"><p>الخطوة التالية @if (! empty($qNext))<small>{{ $qNext[0]['why'] }}</small>@endif</p><div>
    @if ($qOpenPrj)
        <a class="btn p sm" href="{{ route('m.show', ['projects', $qPrjId]) }}" title="حُوِّل — تابع إقلاعَ التنفيذ.">افتح المشروعَ وابدأ الإقلاع</a>
    @elseif ($qActPrj)
        <form method="POST" action="{{ route('quotes.act', $row->id) }}" class="inline" data-confirm="تحويل العرض إلى مشروعٍ وارتباط؟ يُنقل النطاق ويُحفظ خطُّ الأساس التجاريّ.">@csrf
            <input type="hidden" name="do" value="project">
            <button class="btn p sm" title="قُبل ولم يُحوَّل — التحويلُ يبدأ التسليمَ ويربط الربحية.">حوّله لمشروعٍ وارتباط</button>
        </form>
    @endif
    @foreach ($qNext as $step)<a class="btn sm {{ $step['primary'] ? 'p' : '' }}" href="{{ $step['url'] }}" title="{{ $step['why'] }}">{{ $step['label'] }}</a>@endforeach
</div></section>
@endif

{{-- العرضُ ورقةٌ: بنودُها أسطرٌ، ومجموعُها في ذيلها كما يراه العميل --}}
<section class="wq-sheet wq-offer">
    <header><h3>بنود العرض</h3>@unless ($qHid('items'))<span>{{ $qLines->count() }} بند@if ($qLocked && ! $qNoSt)، مجمَّد ({{ $row->status }})@endif</span>@endunless</header>
    @if ($qLines->isNotEmpty())
        <ol class="wq-lines">
        @foreach ($qLines as $l)
            @php $lm = $l->line_mode ?: 'required'; $committed = $l->countsToward(); @endphp
            <li class="{{ $committed ? '' : 'off' }}">
                <div><b>{{ $l->title }}</b>@if ($l->description)<p>{{ \Illuminate\Support\Str::limit($l->description, 60) }}</p>@endif
                    <small>{{ implode('، ', array_filter([$modeLabels[$lm] ?? $lm, $lm === 'alternative' ? $l->opt_group : null, $l->kind, $l->phase])) }}@if (! $committed)، غير مُدرَج@endif</small></div>
                <span class="mono">{{ rtrim(rtrim(number_format((float) $l->qty, 3), '0'), '.') }} @unless ($qNoSum)× {{ number_format((float) $l->unit_price, 3) }}@endunless</span>
                <strong class="mono">{{ $qNum($l->line_total) }}</strong>
                @if ($canEdit)<div class="wq-fa">
                    @if ($lm !== 'required')<form method="POST" action="{{ route('quotes.line.toggle', [$row->id, $l->id]) }}">@csrf<button>{{ $committed ? 'إخراج' : 'إدراج' }}</button></form>@endif
                    <form method="POST" action="{{ route('quotes.line.destroy', [$row->id, $l->id]) }}">@csrf @method('DELETE')<button data-confirm="حذف البند؟">حذف</button></form></div>@endif
            </li>
        @endforeach
        </ol>
        <dl class="wq-sum">
            @if ((float) $row->discount > 0)<div><dt>الصافي قبل الخصم</dt><dd class="mono">{{ $qNum((float) $row->amount + (float) $row->discount) }}</dd></div><div><dt>الخصم</dt><dd class="mono">−{{ number_format((float) $row->discount, 3) }}</dd></div>@elseif ($qHid('discount'))<div><dt>الخصم</dt><dd>{{ FieldMask::TEXT }}</dd></div>@endif
            <div><dt>الصافي{{ (float) $row->discount > 0 ? ' الخاضع' : '' }}</dt><dd class="mono">{{ $qNum($row->amount) }}</dd></div>
            <div><dt>الضريبة</dt><dd class="mono">{{ $qNum($row->tax, 'tax') }}</dd></div>
            <div class="t"><dt>الإجمالي</dt><dd class="mono">{{ $qNum($row->total) }} {{ $qHid('currency') ? '(العملة محجوبة)' : $row->currency }}</dd></div>
        </dl>
    @else
        <p class="wq-nil">{{ $qHid('items') ? 'بنود العرض ' . FieldMask::TEXT . '.' : 'لا بنود بعد — أضِف بنداً ليُحسَب الإجماليُّ تلقائياً.' }}</p>
    @endif

    @if ($canEdit && ! $qHid('items'))
        <details class="wq-more" @if ($qLines->isEmpty()) open @endif><summary>＋ بند جديد</summary>
        <form method="POST" action="{{ route('quotes.line.store', $row->id) }}" class="wq-addl">
            @csrf
            <div class="wq-grid">
                @if ($qServices->isNotEmpty())
                    <select class="inp" name="service_id" aria-label="من كتالوج الخدمات — يملأ الفراغ">
                        <option value="">من الكتالوج…</option>
                        @foreach ($qServices as $svc)<option value="{{ $svc->id }}">{{ $svc->name }}</option>@endforeach
                    </select>
                @endif
                <input class="inp" name="title" aria-label="وصف البند (أو من الكتالوج)" placeholder="وصف البند (أو من الكتالوج)">
                <select class="inp" aria-label="النوع" name="kind"><option value="">النوع…</option>@foreach (['خدمة','مرحلة','تسليم','رسوم ثابتة','بالساعة','اشتراك','بنية تحتية','رسوم إعداد','صيانة','تكلفة طرف ثالث','مخصص'] as $k)<option>{{ $k }}</option>@endforeach</select>
                <select class="inp" name="line_mode" aria-label="نمط البند">
                    <option value="required">أساسيّ</option>
                    <option value="optional">اختياريّ</option>
                    <option value="alternative">بديل</option>
                    <option value="addon">إضافة</option>
                </select>
                <input class="inp" name="opt_group" aria-label="مجموعة البدائل (للبديل)" placeholder="مجموعة البدائل (للبديل)">
                <input class="inp" name="phase" aria-label="المرحلة (اختياري)" placeholder="المرحلة (اختياري)">
                <input class="inp mono" name="qty" type="number" step="0.001" value="1" aria-label="الكمية" placeholder="الكمية">
                <input class="inp mono" name="unit_price" type="number" step="0.001" aria-label="سعر الوحدة" placeholder="سعر الوحدة">
                <input class="inp mono" name="discount_pct" type="number" step="0.01" aria-label="خصم %" placeholder="خصم %">
                <input class="inp mono" name="tax_pct" type="number" step="0.01" aria-label="ضريبة %" placeholder="ضريبة %">
                @if ($showInternal)<input class="inp mono" name="unit_cost" type="number" step="0.001" aria-label="تكلفة (داخليّ)" placeholder="تكلفة (داخليّ)">@endif
                <select class="inp" name="rev_type" aria-label="تصنيف الإيراد">
                    <option value="one_time">إيرادٌ لمرّة</option>
                    <option value="recurring">إيرادٌ دوريّ</option>
                    <option value="usage">حسب الاستخدام</option>
                    <option value="pass_through">تكلفةٌ ممرَّرة</option>
                </select>
                <select class="inp" name="rev_period" aria-label="دوريّة المتكرّر"><option value="">— الدوريّة —</option><option>شهري</option><option>سنوي</option></select>
            </div>
            <p class="wq-nil">النمط «اختياريّ/بديل/إضافة» لا يدخل الإجماليَّ حتى تُدرِجه — والبديلُ واحدٌ من مجموعته.</p>
            <button class="btn p sm">أضف بنداً</button>
        </form></details>
    @endif
</section>

@if ($showInternal && ! $qNoSum && ! $qHid(['currency', 'items']))
    @php $cs = $full->commercialSummary(); $floor = (float) setting('quotes.margin_floor', 0); $mBad = $cs['margin'] !== null && ($floor > 0 ? $cs['margin'] < $floor : $cs['margin'] < 20); @endphp
<section class="wq-inner"><h3>الملخّص التجاريّ والربحية الداخلية <small>لا يظهر للعميل</small></h3>
    <div class="wq-cut" aria-hidden="true">@if ((float) $row->total > 0)<i class="c" style="--w:{{ min(100, max(0, round($cs['cost'] / (float) $row->total * 100))) }}%"></i>@endif</div>
    <dl><div><dt>التكلفة</dt><dd class="mono">{{ number_format($cs['cost'], 3) }}</dd></div><div><dt>الربح</dt><dd class="mono">{{ number_format((float) $row->total - $cs['cost'], 3) }}</dd></div>
        <div class="{{ $mBad ? 'late' : '' }}"><dt>الهامش@if ($floor > 0) (الحدّ {{ $floor }}%)@endif</dt><dd class="mono">{{ $cs['margin'] !== null ? $cs['margin'] . '%' : '—' }}</dd></div>
        <div><dt>إيرادٌ لمرّة</dt><dd class="mono">{{ number_format($cs['one_time'], 3) }} {{ $row->currency }}</dd></div><div><dt>شهريّ MRR</dt><dd class="mono">{{ number_format($cs['mrr'], 3) }}</dd></div><div><dt>سنويّ ARR</dt><dd class="mono">{{ number_format($cs['arr'], 3) }}</dd></div><div><dt>قيمة العقد TCV</dt><dd class="mono">{{ number_format($cs['tcv'], 3) }}</dd></div>
        @if (($cs['upside'] ?? 0) > 0)<div><dt>فرصةٌ عُلويّة (اختياريّ)</dt><dd class="mono">{{ number_format($cs['upside'], 3) }}</dd></div>@endif</dl></section>
@endif

{{-- تنبيهاتُه تقول ما في الحقول (الهامش، العميل، العملة): لمن يراها كلَّها --}}
@php $qc = $qHid(['clientId', 'currency', 'items', 'cost', 'total', 'amount']) ? [] : $full->qualityCheck(); @endphp
@if ($canEdit && ! empty($qc))
<section class="wq-red"><h3>فحص الجودة التجاريّ <small>{{ count($qc) }} تنبيه قبل الإرسال</small></h3><ul>@foreach ($qc as $issue)<li>{{ $issue }}</li>@endforeach</ul></section>
@endif

<section class="wq-pays"><h3>جدول المدفوعات <small>{{ $qMs->count() }}</small></h3>
    @if ($qMs->isNotEmpty())
        @php
            $pctSum = $qMs->sum(fn ($m) => (float) $m->pct);
            // بعد القبول يصير الجدولُ التزاماً: البلوغُ والفوترةُ (v2.399) تُتاح هنا
            // تحديداً — الجدولُ نفسُه مجمَّدٌ في البنّاء (لا إضافةَ ولا حذف).
            $msTrack = $qLocked && ! $qNoSt && \Illuminate\Support\Facades\Schema::hasColumn('quote_milestones', 'reached_at');
            $msCanReach = $msTrack && hub_can(auth()->user(), 'quotes', 'e');
            // فاتورةٌ كاملةٌ حيّةٌ للعرض (do=invoice) تمنع فواتيرَ الدفعات — لا ازدواجَ فوترة
            $msFullInv = $msTrack && $full->hasLiveFullInvoice();
            // عرضٌ لم يُسعَّر (إجماليُّه صفر): سقفُه صفرٌ فلا سكَّ — ويُقال سببُه لا «أَلغِ فاتورةً»
            $msZeroTotal = $msTrack && (float) $full->total <= 0;
            // سقفُ العقد: ما بقي من إجماليّ العرض بعد فواتير الدفعات الحيّة — صفرٌ فلا زرَّ سكّ
            $msRemaining = $msTrack ? round((float) $full->total - $full->liveMilestoneInvoicedTotal(), 3) : 0.0;
            $msCapped = $msTrack && ! $msFullInv && ! $msZeroTotal && $msRemaining <= 0;
            // السكُّ فعلٌ على العرض (quotes:e — كما يفرضه المتحكّم) ويُنشئ مستنداً ماليّاً (fin:a)
            $msCanInvoice = $msTrack && ! $msFullInv && ! $msCapped && ! $msZeroTotal && hub_can(auth()->user(), 'quotes', 'e') && hub_can(auth()->user(), 'fin', 'a');
            // رقمُ الفاتورة ورابطُها لمن يرى الماليّة؛ وغيرُه يرى أنّ فاتورةً سُكّت لا أكثر
            $msFinView = hub_can(auth()->user(), 'fin', 'v');
            $msNoState = FieldMask::hidden('fin', 'state');
            // فواتيرُ المعالم كلُّها — الحاليّةُ والسوابقُ (قد تعود سابقةٌ إلى الحياة من الماليّة)
            $msInvIds = $msTrack ? $qMs->flatMap(fn ($m) => $m->invoiceIds())->unique()->values()->all() : [];
            $msInvoices = $msInvIds
                ? \App\Models\FinDocument::withTrashed()->whereIn('id', $msInvIds)->get(['id', 'doc_no', 'state', 'deleted_at'])->keyBy('id')
                : collect();
            $finDead = (array) config('hub.fin.dead', []);
            $msIsLive = fn ($fd) => $fd && ! $fd->trashed() && ($fd->state === null || ! in_array((string) $fd->state, $finDead, true));
        @endphp
        <ol class="wq-steps">
            @foreach ($qMs as $m)
                @php
                    // فاتورةُ المعلم المعروضة: الحيّةُ إن وُجدت (الحاليّةُ أو سابقةٌ عادت إلى الحياة —
                    // القاعدةُ نفسُها التي يحكم بها المتحكّم)، وإلا الحاليّةُ الميتةُ مع بيان حالِها
                    $mLiveId = collect($m->invoiceIds())->first(fn ($id) => $msIsLive($msInvoices[$id] ?? null));
                    $mInv = $mLiveId ? $msInvoices[$mLiveId] : ($m->invoice_id ? ($msInvoices[$m->invoice_id] ?? null) : null);
                    $mInvLive = (bool) $mLiveId;
                    $mInvNote = $mInv && ! $mInvLive && ! $msNoState ? ' (' . ($mInv->trashed() ? 'محذوفة' : $mInv->state) . ')' : '';
                    // قيمةُ الدفعة بقاعدة المتحكّم نفسِها (`amountDue`، مقرَّبةً) — ما يُقرَّب إلى صفر لا يُسكّ فلا يُعرَض زرُّه
                    $mVal = $m->amountDue($full);
                @endphp
                <li class="{{ $mInvLive ? 'done' : (($msTrack && $m->reached_at) ? 'soon' : '') }}">
                    <b class="mono">{{ (float) $m->pct ? (float) $m->pct . '%' : '—' }}</b>
                    <div><strong>{{ $m->title }}</strong><span class="mono">{{ $qNoSum ? FieldMask::TEXT : ((float) $m->amount ? number_format((float) $m->amount, 3) : ((float) $m->pct ? number_format((float) $row->total * (float) $m->pct / 100, 3) : '—')) }}</span><small>{{ $m->trigger ?: '—' }}</small></div>
                    @if ($msTrack)
                        <div>
                            @if ($m->reached_at)
                                <span class="bdg ok" title="أُعلن البلوغ">بُلغ {{ $m->reached_at->toDateString() }}</span>
                                @if ($msCanReach && ! $mInvLive)
                                    <form method="POST" action="{{ route('quotes.act', $row->id) }}" class="inline">@csrf
                                        <input type="hidden" name="do" value="ms.unreach"><input type="hidden" name="ms" value="{{ $m->id }}">
                                        <button class="btn ghost xs" data-confirm="التراجع عن إعلان البلوغ؟">تراجَع</button>
                                    </form>
                                @endif
                            @elseif ($msCanReach)
                                <form method="POST" action="{{ route('quotes.act', $row->id) }}" class="inline">@csrf
                                    <input type="hidden" name="do" value="ms.reach"><input type="hidden" name="ms" value="{{ $m->id }}">
                                    <button class="btn ghost xs">بُلغ</button>
                                </form>
                            @else
                                <span class="sub">لم يُبلَغ</span>
                            @endif
                        </div>
                        <div>
                            @if ($mInv && $msFinView)
                                <a class="chip" href="{{ route('m.show', ['fin', $mInv->id]) }}" title="{{ $msNoState ? '' : $mInv->state }}">{{ FieldMask::text('fin', 'no', $mInv->doc_no) }}{{ $mInvNote }}</a>
                            @elseif ($mInv)
                                <span class="chip" title="تفاصيلُ الفاتورة لمن يرى الماليّة">فاتورةٌ مسكوكة{{ $mInvNote }}</span>
                            @endif
                            @if (! $mInvLive && $msCanInvoice && $mVal > 0)
                                <form method="POST" action="{{ route('quotes.act', $row->id) }}" class="inline">@csrf
                                    <input type="hidden" name="do" value="ms.invoice"><input type="hidden" name="ms" value="{{ $m->id }}">
                                    <button class="btn ghost xs" data-confirm="سكُّ فاتورةِ هذه الدفعة الآن؟">سُكّ الفاتورة</button>
                                </form>
                            @elseif (! $mInv)
                                <span class="sub">—</span>
                            @endif
                        </div>
                    @endif
                    @if ($canEdit)<div class="wq-fa"><form method="POST" action="{{ route('quotes.ms.destroy', [$row->id, $m->id]) }}">@csrf @method('DELETE')<button data-confirm="حذف؟">حذف</button></form></div>@endif
                </li>
            @endforeach
        </ol>
        @if ($pctSum > 0)<div class="wq-nil {{ abs($pctSum - 100) > 0.01 ? 'late' : '' }}">مجموع النسب: {{ rtrim(rtrim(number_format($pctSum, 2), '0'), '.') }}%@if (abs($pctSum - 100) > 0.01) — يُفترض ١٠٠٪@endif</div>@endif
        @if ($qNoSum)
        @elseif ($msFullInv ?? false)<div class="wq-nil">للعرض فاتورةٌ كاملةٌ حيّة — الدفعاتُ لا تُفوتَر فوقها (أَلغِها من الماليّة إن كان القصدُ الفوترةَ بالدفعات).</div>
        @elseif ($msZeroTotal ?? false)<div class="wq-nil">إجماليُّ العرض صفر — لا تُسكّ دفعاتٌ على عرضٍ لم يُسعَّر (اضبط إجماليَّه أولاً).</div>
        @elseif ($msCapped ?? false)<div class="wq-nil">فواتيرُ الدفعات الحيّةُ تغطّي إجماليَّ العرض — لا تُسكّ دفعةٌ أخرى (أَلغِ إحداها من الماليّة إن كان ثمّة خطأ).</div>
        @elseif ($msTrack)<div class="wq-nil">بعد القبول يصير الجدولُ التزاماً: أعلِن بلوغَ الدفعة حين تتحقّق، وسُكّ فاتورتَها — معلمٌ بُلغ ولم يُفوتَر ٣ أيامٍ يظهر في مركز التوصيات.@if ($msRemaining < (float) $row->total) المتبقّي من الإجماليّ بعد الفواتير الحيّة: <span class="mono">{{ number_format($msRemaining, 3) }}</span>.@endif</div>@endif
    @else
        <p class="wq-nil">لا مدفوعات مجدولة — أضِف دفعاتٍ (٣٠٪ عند القبول، ٤٠٪ بعد المرحلة٢…).</p>
    @endif
    @if ($canEdit)
        <details class="wq-more"><summary>＋ دفعة جديدة</summary>
        <form method="POST" action="{{ route('quotes.ms.store', $row->id) }}" class="wq-addl">
            @csrf
            <div class="wq-grid">
                <input class="inp" name="title" aria-label="عنوان الدفعة *" placeholder="عنوان الدفعة *" required>
                <input class="inp mono" name="pct" type="number" step="0.01" aria-label="نسبة %" placeholder="نسبة %">
                <input class="inp" name="trigger" aria-label="المحفّز (عند القبول…)" placeholder="المحفّز (عند القبول…)">
            </div>
            <button class="btn p sm">أضف دفعة</button>
        </form></details>
    @endif
</section>

@if ($canEdit)
<section class="wq-ws">
    {{-- أقسامُ العرض الديناميكية: أيّ الأقسامِ السرديّة تظهر في مستند العميل --}}
    @php $qHidden = $row->hiddenSections(); @endphp
    <div class="wq-box">
        <h4>أقسامُ مستند العميل</h4>
        <div class="wq-nil">اختَر ما يظهر في العرض المطبوع — التسعيرُ والغلافُ والقبولُ ثابتةٌ دائماً.</div>
        <form method="POST" action="{{ route('quotes.act', $row->id) }}">@csrf
            <input type="hidden" name="do" value="sections">
            <div class="wq-ticks">
                @foreach (\App\Models\Quote::PROPOSAL_SECTIONS as $key => $label)
                    <label><input type="checkbox" name="show[]" value="{{ $key }}" @checked(! in_array($key, $qHidden, true))> {{ $label }}</label>
                @endforeach
            </div>
            <button class="btn ghost sm">حفظ الأقسام</button>
        </form>
    </div>

    {{-- مكتبةُ الشروط: إدراجُ شروطِ عرضٍ قالبٍ جاهز بلا إعادة كتابة --}}
    @php
        // من هو القالبُ وما شروطُه: كلاهما حقلٌ قد يُحجب، فلا تُسرد القوالب به
        $qTermTpls = $qHid('isTemplate', 'terms') ? collect() : hub_scope(\App\Models\Quote::query(), 'quotes')->where('is_template', true)
            ->whereNotNull('terms')->where('terms', '!=', '')->orderBy('title')->limit(50)->get(['id', 'doc_no', 'title']);
    @endphp
    @if ($qTermTpls->isNotEmpty())
        <div class="wq-box">
            <h4>مكتبةُ الشروط</h4>
            <div class="wq-nil">أدرِج شروطاً جاهزةً من عرضٍ قالب — تُلحَق بشروطِك أو تستبدلها.</div>
            <form method="POST" action="{{ route('quotes.act', $row->id) }}" class="wq-do">@csrf
                <input type="hidden" name="do" value="terms">
                <select class="inp" name="from" aria-label="القالب" required>
                    <option value="">— اختَر قالباً —</option>
                    @foreach ($qTermTpls as $t)
                        <option value="{{ $t->id }}">{{ $t->title ?: $t->doc_no }}</option>
                    @endforeach
                </select>
                <select class="inp" name="mode" aria-label="طريقة الإدراج">
                    <option value="append">إلحاق</option>
                    <option value="replace">استبدال</option>
                </select>
                <button class="btn ghost sm">إدراج الشروط</button>
            </form>
        </div>
    @endif
</section>
@endif
