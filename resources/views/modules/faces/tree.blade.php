{{-- شجرة: الجذعُ نوعُ الحساب (أو الأبُ إن عُرف)، والغصنُ بطول رمزه --}}
@php $gs = []; foreach ($xs as $x) $gs[$x->text('grp') ?? $x->nil('grp', 'بلا تصنيف')][] = $x; $ids = []; foreach ($xs as $x) $ids[(string) $x->row->id] = $x; @endphp
<div class="fc-tree">
@foreach ($gs as $g => $list)
    <section class="{{ 'h-' . $list[0]->tone('grp') }}">
        <h3 class="tr-trunk"><b>{{ $g }}</b><span>{{ count($list) }}</span></h3>
        <div class="tr-limb">
        @foreach (collect($list)->sortBy(fn ($x) => (string) $x->raw('code', false), SORT_NATURAL) as $x)
            @php $c = (string) $x->text('code'); $dep = max(0, min(3, strlen(rtrim(preg_replace('/\D/', '', $c), '0')) - 1)); @endphp
            <article class="fx" style="--d:{{ $x->raw('up') ? 1 : $dep }}">
                @if ($c !== '')<bdi class="tr-code">{{ $c }}</bdi>@endif
                <h4><a hx-boost="false" href="{{ $x->url() }}">{{ $x->name() }}</a>@if ($x->text('up'))<small>تحت {{ $x->text('up') }}</small>@endif</h4>
                <p>{{ implode(' · ', array_filter([$x->text('sub'), $x->text('ref'), $x->text('who')])) }}</p>
                @include('modules.faces._status')@include('modules.faces._rest')@include('modules.faces._acts')
            </article>
        @endforeach
        </div>
    </section>
@endforeach
</div>
