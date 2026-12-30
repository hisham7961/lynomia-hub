@php $lv = $xs[0]->def['fields'] ? (collect($xs[0]->def['fields'])->firstWhere('key', 'level')['options'] ?? []) : []; @endphp
<div class="fc-ladder">
@foreach ($xs as $x)
    @php $has = array_search($x->text('lvl'), $lv, true); $req = array_search($x->text('req'), $lv, true); $dl = $x->days('to'); @endphp
    <article class="fx {{ $has !== false && $req !== false && $has < $req ? 'gap' : '' }}">
        <div class="ld-steps" role="img" aria-label="المستوى {{ $x->text('lvl') ?? $x->nil('lvl', 'غير محدد') }}، والمطلوب {{ $x->text('req') ?? $x->nil('req', 'غير محدد') }}">
            @foreach ($lv as $i => $l)<span class="{{ $has !== false && $i <= $has ? 'on' : ($req !== false && $i <= $req ? 'need' : '') }}" style="--i:{{ $i }}"><em>{{ $l }}</em></span>@endforeach
        </div>
        <h3><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a></h3>
        <p>{{ $x->text('who') ?? '—' }}@if ($x->text('kind')) · الفجوة: {{ $x->text('kind') }}@endif</p>
        <div class="dl-tags">@include('modules.faces._status')@if ($dl !== null)<span class="fx-due {{ $dl < 0 ? 'late' : ($dl < 60 ? 'soon' : '') }}">{{ $x->label('to') }} <b>{{ $x->left('to') }}</b></span>@endif</div>
        @include('modules.faces._rest')@include('modules.faces._acts')
    </article>
@endforeach
</div>
