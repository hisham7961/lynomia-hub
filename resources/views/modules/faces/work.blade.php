{{-- العملُ بموعده لا بترتيب إدخاله: متأخرٌ، ثم اليوم، ثم الأسبوع، ثم ما بعده --}}
@php
    $bands = ['late' => ['متأخرة', 'تجاوزت موعدها'], 'today' => ['اليوم', 'تُسلَّم اليوم'], 'week' => ['هذا الأسبوع', 'خلال سبعة أيام'], 'later' => ['لاحقاً', 'بعد أسبوع'], 'none' => ['بلا موعد', 'حدِّد لها موعداً'], 'done' => ['أُنجزت', 'أو أُلغيت']];
    // والموعدُ المحجوبُ ليس غائباً: لا يُقال «حدِّد لها موعداً» لمن لا يراه
    if ($xs[0]->blind('to')) $bands['none'] = ['مفتوحة', 'موعدها ' . $xs[0]->nil('to', '')];
    $by = [];
    foreach ($xs as $x) { $dl = $x->days('to'); $fin = in_array(hub_tone((string) $x->status()), ['ok', 'bad'], true) || str_contains((string) $x->status(), 'منشور');
        $by[$fin ? 'done' : ($dl === null ? 'none' : ($dl < 0 ? 'late' : ($dl === 0 ? 'today' : ($dl <= 7 ? 'week' : 'later'))))][] = $x; }
@endphp
<div class="fc-work">
@foreach ($bands as $k => [$t, $s])
    @continue(empty($by[$k]))
    <section class="{{ 'wk-' . $k }}">
        <header><b>{{ count($by[$k]) }}</b><h3>{{ $t }}<small>{{ $s }}</small></h3></header>
        <div>
        @foreach ($by[$k] as $x)
            @php $pc = $x->num('pct'); $pri = $x->text('pri'); @endphp
            <article class="fx {{ 'h-' . $x->hue() }}">
                <span class="wk-ring" style="--p:{{ $pc === null ? 0 : min(100, $pc) }}" role="img" aria-label="الإنجاز {{ $pc === null ? $x->nil('pct', 'غير مسجَّل') : round($pc) . '٪' }}"><b>{{ $pc === null ? '—' : round($pc) }}</b></span>
                <h4><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h4>
                <p>@if ($x->text('ref'))<span>{{ $x->text('ref') }}</span>@endif @if ($x->text('who'))<span class="wk-who"><i aria-hidden="true">{{ $x->initials($x->text('who')) }}</i>{{ $x->text('who') }}</span>@elseif ($x->digital())<span class="wk-who"><i aria-hidden="true">🤖</i>{{ $x->digital() }}، موظف رقمي</span>@endif</p>
                <footer>@include('modules.faces._status')@if ($pri)<span class="wk-pri {{ in_array($pri, ['عاجلة', 'عالية', 'عاجل']) ? 'hot' : '' }}">{{ $pri }}</span>@endif @if ($x->text('kind'))<span class="wk-pri">{{ $x->text('kind') }}</span>@endif
                    @if ($x->text('to'))<time title="{{ $x->text('to') }}">{{ $x->left('to') }}</time>@endif</footer>
                @include('modules.faces._rest')@include('modules.faces._acts')
            </article>
        @endforeach
        </div>
    </section>
@endforeach
</div>
