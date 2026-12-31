@extends('layouts.app')
@section('title', 'أغراضُ الذكاء وسلاسلُ التوجيه')
@section('content')

{{-- ═══ الأغراضُ وسلاسلُ التوجيه (المرحلة ٢ · W7 · §٨ · §٩) ═══
     ميزةُ Hub تطلب غرضاً لا نموذجاً، فتبديلُ النموذجِ نقرةٌ لا دفعةُ شيفرة.
     وجدولُ القرارِ معروضٌ **مقروءاً من المصدرِ نفسِه** لا منسوخاً في نصّ. --}}

@php
    $depthWord = ['صفر', 'واحدة', 'اثنتان'];
@endphp

<div class="tk-top"><h2>الأغراضُ وسلاسلُ التوجيه</h2><p>ميزةٌ تطلب <b>غرضاً</b> لا اسمَ نموذج</p>
    {{-- **شرطُ العرضِ = شرطُ الباب** (W8) --}}
    @if ($manage ?? true)
    <form method="POST" action="{{ route('ai.profiles.seed') }}">@csrf
        <button class="btn ghost sm">🌱 زرعُ الأغراضِ الناقصة</button>
    </form>
    @endif
</div>

@include('ai._sections')

{{-- ═══ الحرّاسُ الأربعةُ ضدّ انفجارِ الكلفة ═══ --}}
<ul class="rt-guard">
    <li><b>عمقُ الاحتياط: {{ $depthWord[$depth] ?? $depth }}</b>ثلاثةُ نماذجَ في السلسلةِ لا أكثر.</li>
    <li><b>ميزانيّةُ الطلب</b>قفزةٌ تتجاوز سقفَ الطلبِ لا تُقفَز. وكلفةٌ مجهولةٌ لا تمرّ تحت سقف.</li>
    <li><b>تهدئةُ المزوّد: {{ $cool[0] }} إخفاقاتٍ / {{ $cool[1] }} دقائق</b>مزوّدٌ أخفق متتالياً يُستبعَد مؤقّتاً.</li>
    <li><b>كلُّ قفزةٍ تُسجَّل</b>بالنموذجِ والسببِ والكلفةِ المقدَّرة.</li>
</ul>

{{-- ═══ الأغراضُ وسلاسلُها ═══ --}}
@if ($seeded === 0)
    <div class="empty">
        <b>لا غرضَ بعد.</b>
        <div class="sub">اضغط «زرعُ الأغراضِ الناقصة» لتُولَد السبعةُ — <b>بلا نموذجٍ في سلسلةٍ منها</b>.</div>
    </div>
@endif

@foreach ($rows as $r)
    @php($p = $r['profile'])
    <section class="rt-way {{ $p->enabled ? '' : 'off' }}">
        <div class="rt-head">
            <h3>
                {{ $p->label }}
                <span class="mut mono ltr">{{ $p->key }}</span>
                @if (! $p->enabled)<span class="bdg">مُعطَّل</span>@endif
                @if ($p->required_capability)
                    <span class="bdg wn">يشترط: {{ $p->required_capability }}</span>
                @endif
                @if ($p->key === ($askProfile ?? ''))
                    <span class="bdg ok">غرضُ «اسأل Hub»</span>
                    {{-- **وما يشترطه المساعدُ يُقال هنا لا في وثيقة** (المرحلة ٥ · W6) --}}
                    <span class="bdg">يلزمه: {{ implode(' + ', $askNeeds ?? []) }}</span>
                @endif
            </h3>
            @if ($manage ?? true)
            <div class="pv-do">
                {{--
                    **اختيارُ غرضِ المساعدِ من هنا** — وهو القرارُ الذي كان
                    يحتاج تحريرَ ملفٍّ ودفعة. ولا يُعرَض الزرُّ لغرضٍ سلسلتُه
                    فارغةٌ أو معطَّل: ضبطُه يُطفئ المساعدَ فوراً، **والشاشةُ لا
                    تعرض زرّاً تعرف أنّه يكسر**.
                --}}
                @if ($p->key !== ($askProfile ?? '') && $p->enabled && $r['chain']->isNotEmpty())
                <form method="POST" action="{{ route('ai.profiles.ask', $p) }}">@csrf
                    <button class="btn sm">🤖 اجعله غرضَ «اسأل Hub»</button>
                </form>
                @endif
                <form method="POST" action="{{ route('ai.profiles.toggle', $p) }}">@csrf
                    <input type="hidden" name="enabled" value="{{ $p->enabled ? 0 : 1 }}">
                    <button class="btn sm">{{ $p->enabled ? '⏸ تعطيل' : '▶ تفعيل' }}</button>
                </form>
            </div>
            @endif
        </div>

        @if ($p->description)<div class="sub mut">{{ $p->description }}</div>@endif

        {{-- السلسلةُ مرتّبةً: ٠ أساسيّ ثمّ الاحتياطُ بالترتيب --}}
        @if ($r['links']->isEmpty())
            <div class="rt-none">
                <b>سلسلةٌ فارغة.</b>
                <div>أضِف نموذجاً أساسيّاً — <b>وطلبٌ بلا سلسلةٍ لا يُوجَّه إلى أحد</b>.</div>
            </div>
        @else
            <ol class="rt-chain"><li class="ask" aria-hidden="true">الطلب</li>
            @foreach ($r['links'] as $i => $link)
                @php($inChain = $r['chain']->contains(fn ($m) => (string) $m->id === (string) $link->model_id))
                <li class="{{ (int) $link->rank === 0 ? 'first' : '' }} {{ $inChain ? '' : 'out' }}">
                    <span class="bdg {{ (int) $link->rank === 0 ? 'ok' : '' }}">
                        {{ (int) $link->rank === 0 ? 'أساسيّ' : 'احتياطُ ' . (int) $link->rank }}
                    </span>
                    <b class="mono ltr">
                        {{ $link->model?->litellm_model_name ?? '— نموذجٌ محذوف —' }}
                        <span class="mut">{{ $link->model?->provider?->label }}</span>
                    </b>

                    @if (! $inChain)
                        <span class="bdg wn">خارجَ السلسلةِ الآن</span>
                    @endif
                    @if ($r['ceilings'][(string) $link->model_id] ?? null)
                        <span class="bdg">{{ \App\Support\Ai\Privacy\OutboundPolicy::said($r['ceilings'][(string) $link->model_id]) }}</span>
                    @endif

                    {{--
                        **الملاءمةُ للمساعدِ — بوّابةٌ سادسةٌ تُقال باسمِها.**

                        «مُلائم» قدراتٌ مُعلَنةٌ تكفي · «مُثبَتٌ عملاً» إعلانٌ
                        غائبٌ ودورةُ أداةٍ في دفترِنا تُثبِته · «غيرُ مُلائم»
                        ينقصه ما لا يُستغنى عنه — **والقدرةُ الناقصةُ تُسمّى**.
                    --}}
                    @php($f = ($r['fit'] ?? [])[(string) $link->model_id] ?? null)
                    @if ($f !== null)
                        <span class="bdg {{ $f['ok'] ? 'ok' : 'wn' }}"
                              title="{{ $f['why'] ?? 'قدراتُ هذا النموذجِ تكفي غرضَ المساعد' }}">
                            {{ ($fitTags ?? [])[$f['state']] ?? $f['state'] }}
                            @if ($f['missing'] !== [])
                                <span class="mono ltr">{{ implode('·', $f['missing']) }}</span>
                            @endif
                        </span>
                    @endif

                    @if (($manage ?? true) && $i > 0)
                        <form method="POST" action="{{ route('ai.profiles.reorder', $p) }}">@csrf
                            @foreach ($r['links'] as $j => $l)
                                @php($k = $j === $i ? $i - 1 : ($j === $i - 1 ? $i : $j))
                                <input type="hidden" name="order[{{ $k }}]" value="{{ $l->id }}">
                            @endforeach
                            <button class="btn sm" aria-label="قدِّمه في السلسلة" title="قدِّمه">▲</button>
                        </form>
                    @endif

                    @if ($manage ?? true)
                    <form method="POST" action="{{ route('ai.profiles.link.toggle', $link) }}">@csrf
                        <input type="hidden" name="enabled" value="{{ $link->enabled ? 0 : 1 }}">
                        <button class="btn sm">{{ $link->enabled ? '⏸ إيقاف' : '▶ تشغيل' }}</button>
                    </form>

                    <form method="POST" action="{{ route('ai.profiles.detach', $link) }}">
                        @csrf @method('DELETE')
                        <button class="btn sm danger">إخراج</button>
                    </form>
                    @endif
                </li>
            @endforeach
            </ol>
        @endif

        {{--
            **وسببُ عدمِ الملاءمةِ كاملاً تحت السلسلة** — فالوسمُ قصيرٌ والسببُ
            جملةٌ تُقرَأ، ولا يُترَك في `title` وحدَه لا يراه أحدٌ على هاتف.
        --}}
        @if (! $r['carries'])
            <div class="tk-note wn"><b>«اسأل Hub» متوقف على هذه السلسلة.</b> كل سؤال درجته «سري» على الأقل، ولا نموذج هنا يستقبلها.
                <a href="{{ route('ai.providers.index') }}">ارفع سقف مزوّد</a> أو ضُمّ نموذجاً يحملها.</div>
        @endif
        @php($unfit = array_filter($r['fit'] ?? [], fn ($x) => ! $x['ok']))
        @if ($unfit !== [])
            <div class="sub mut">
                <b>لا يُلائم «اسأل Hub»:</b>
                @foreach ($unfit as $why)
                    <div>· {{ $why['why'] }}</div>
                @endforeach
            </div>
        @endif

        {{-- **ولا حلقةَ تُخفى بلا سبب** --}}
        @if ($r['excluded'] !== [])
            <div class="sub mut">
                <b>خارجَ السلسلةِ الآن:</b>
                @foreach ($r['excluded'] as $x)
                    <div>· <span class="mono ltr">{{ $x['name'] }}</span> — {{ $x['why'] }}</div>
                @endforeach
            </div>
        @endif

        {{-- الضمُّ — ومعه سببُ من لا يصلح، فلا يُبحَث عن عطلٍ لا وجودَ له --}}
        @if (($manage ?? true) && $r['offer'] !== [])
            <form method="POST" action="{{ route('ai.profiles.attach', $p) }}"
                  class="ai-sift">@csrf
                <select class="inp" name="model_id" aria-label="نموذجٌ يُضمّ">
                    <option value="">— اختر نموذجاً —</option>
                    @foreach ($r['offer'] as $o)
                        <option value="{{ $o['model']->id }}" @disabled(! $o['ok'])>
                            {{ $o['model']->litellm_model_name }}@if (! $o['ok']) — {{ $o['why'] }}@endif
                        </option>
                    @endforeach
                </select>
                <button class="btn sm">➕ ضمٌّ إلى السلسلة</button>
            </form>
        @endif
    </section>
@endforeach

<details class="tk-more" open><summary>جدولُ القرارِ عند الإخفاق</summary>
    <p>يُقرَأ من سياسةِ Hub نفسِها، فما تراه هنا <b>هو</b> ما يُنفَّذ.</p>
    <div class="tblwrap"><table class="tbl"><thead><tr><th>الحالة</th><th>إعادة؟</th><th>احتياط؟</th><th>لماذا</th></tr></thead><tbody>
    @foreach ($table as $cause => $row)
        <tr><td><span class="mono ltr">{{ $cause }}</span></td>
            <td>{{ $row['retry'] > 0 ? $row['retry'] : 'لا' }}</td>
            <td>@if ($row['fallback'])<span class="bdg ok">{{ isset($row['conditional']) ? 'بشرط' : 'نعم' }}</span>@else لا @endif</td>
            <td>{{ $row['why'] }}</td></tr>
    @endforeach
    </tbody></table></div>
</details>

@endsection
