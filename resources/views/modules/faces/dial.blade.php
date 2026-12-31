@use('App\Support\Platform\Modules\FieldMask')
{{-- الأقراص: القوسُ ما تحقّق، والشرطةُ أين كان ينبغي أن نكون اليوم من المدة --}}
<div class="fc-dial">
@foreach ($xs as $x)
    @php
        $pct = $x->num('pct'); $mid = null; $say = null; $baNote = ''; $ba = null; $el = $x->elapsed();
        if ($module === 'budgets' && $x->row->basis) { $say = 'موازنةُ مؤشّر، تُقرأ من «إلى أين نتجه»'; }
        elseif ($module === 'budgets' && $x->num('amt') !== null) {
            $ba = hub_budget_actual($x->row); $say = 'صُرف من ' . $x->money() . ' ' . $x->cur();
            // المصروفُ من مستندات المالية: من حُجب عنه مبلغُها يرى المخصَّصَ وحدَه
            if (FieldMask::hidden('fin', ['total', 'currency'])) { $ba = null; $say = 'المخصص ' . $x->money() . ' ' . $x->cur() . '، والمصروف ' . FieldMask::TEXT; }
            else { $pct = $ba['pct']; $mid = number_format($ba['spent']); $baNote = \App\Support\Finance\BudgetActual::note($ba); }
        }
        elseif (($goal = $x->num('goal')) !== null) { $c = (float) $x->num('cur'); $b = (float) $x->num('base'); $pct = $goal == $b ? null : round(($c - $b) / ($goal - $b) * 100); $mid = $x->text('cur'); $say = 'من ' . $x->text('goal') . ' ' . $x->text('unit'); }
        elseif ($pct !== null) { $mid = round($pct) . '٪'; $say = $el !== null ? 'مضى من المدة ' . $el . '٪' : ''; }
        elseif ($x->text('cur') !== null) { $mid = $x->text('cur'); $say = $x->label('cur') . '، ' . ($x->blind('goal') ? 'والهدف ' . FieldMask::TEXT : 'بلا هدفٍ مسجَّل'); }
        $say ??= $x->blind('amt') ? 'المبلغ ' . FieldMask::TEXT : $x->nil('pct', $x->nil('cur', 'لا قياس بعد'));
        $w = $pct === null ? 0 : max(0, min(100, $pct));
        $over = $module === 'budgets' && $pct !== null && $pct >= 100;
        $slow = $module !== 'budgets' && $pct !== null && $el !== null && $pct + 10 < $el;
    @endphp
    <article class="fx {{ 'h-' . ($over ? 'coral' : ($slow || ($ba['other'] ?? []) ? 'amber' : ($module === 'budgets' ? 'azure' : 'violet'))) }}">
        <a class="dl-arc" hx-boost="false" href="{{ $x->url() }}" aria-label="{{ $x->name() }}: {{ $pct === null ? $say : round($pct) . '٪' }}">
            <svg viewBox="0 0 120 74" aria-hidden="true"><path class="t" pathLength="100" d="M12 66a48 48 0 0 1 96 0"/><path class="v" pathLength="100" d="M12 66a48 48 0 0 1 96 0" stroke-dasharray="{{ $w }} 100"/>
            @if ($el !== null)<g transform="rotate({{ round($el * 1.8 - 90, 1) }} 60 66)"><path class="n" d="M60 9v18"/></g>@endif</svg>
            <b>{{ $mid ?? '—' }}</b>
        </a>
        <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
        <p>{{ $say }}@if ($slow)<b class="dl-slow">أبطأ من الوقت</b>@elseif ($over)<b class="dl-slow">تجاوزت المخصص</b>@endif</p>
        @if ($baNote !== '')<p>{{ $baNote }}</p>@endif
        <div class="dl-tags">@if ($x->text('kind'))<span>{{ $x->text('kind') }}</span>@endif @if ($x->text('sub'))<span>{{ $x->text('sub') }}</span>@endif @if ($x->text('who'))<span>{{ $x->text('who') }}</span>@endif @include('modules.faces._status')</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
