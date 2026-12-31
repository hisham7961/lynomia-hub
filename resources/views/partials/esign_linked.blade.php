{{-- تواقيع مرتبطة بهذه الجهة (عميل/موظف/شركة…) — تظهر على صفحة الكيان نفسه --}}
@php
    $lreqs = \App\Models\SignRequest::where('link_module', $module)->where('link_id', $row->id)
        ->orderByDesc('created_at')->get();
@endphp
@if ($lreqs->isNotEmpty() || hub_can(auth()->user(), 'contracts', 'a'))
<section class="wq-box"><header class="wq-h"><h4>التواقيع المرتبطة</h4>@if (hub_can(auth()->user(), 'contracts', 'a'))<a class="btn ghost xs" href="{{ route('esign.index', ['link' => $module . ':' . $row->id, 'title' => hub_mod($module)['label'] . ' — ' . \App\Support\Platform\Modules\FieldMask::title($module, $row)]) }}">＋ طلب توقيع</a>@endif</header>
    <ul class="wq-sign">@forelse ($lreqs as $q)<li class="{{ $q->status === 'وُقّع' ? 'ok' : ($q->status === 'رُفض' ? 'bad' : '') }}"><i aria-hidden="true">{{ $q->status === 'وُقّع' ? '✓' : ($q->status === 'رُفض' ? '✕' : '') }}</i><div><b><a href="{{ route('esign.doc', $q->id) }}">{{ $q->title }}</a></b><small>{{ $q->status }}@if ($q->signed_at)، {{ $q->signer_name }} <bdi class="mono">{{ $q->signed_at->format('m-d H:i') }}</bdi>@endif</small></div></li>
        @empty<li class="z">لا تواقيع مرتبطة بعد</li>@endforelse</ul></section>
@endif
