{{-- أدواتُ الصفّ في كل شكل: التحديدُ والفتحُ والتعديلُ والحذف بالحرّاس نفسها التي في الجدول --}}
@unless ($bare ?? false)
@php $aR = $x->row; $aMay = $mayOn ?? \App\Support\Access\CompanyAuthority::among($module, [$aR]); $shut = \App\Support\Platform\Modules\RecordDesk::settled($module, $aR); @endphp
<div class="fx-acts">
    @if ($canBulk)<label class="bsel"><input type="checkbox" class="brow" value="{{ $aR->id }}" aria-label="تحديد {{ $x->name() }}"></label>@endif
    @if ($trash)
        <form method="POST" action="{{ route('m.restore', [$module, $aR->id]) }}" class="inline" hx-boost="false">@csrf<button class="lx-ib" type="submit" title="استعادة" aria-label="استعادة السجل">↩</button></form>
    @else
        @if (! $shut && $aMay('e', $aR))<a class="lx-ib" hx-boost="false" href="{{ route('m.edit', [$module, $aR->id]) }}" title="تعديل" aria-label="تعديل السجل">✎</a>@endif
        @if (! $shut && $aMay('d', $aR))<form method="POST" action="{{ route('m.destroy', [$module, $aR->id]) }}" class="inline" hx-boost="false" data-confirm="نقل السجل إلى السلة؟">@csrf @method('DELETE')<button class="lx-ib dn" type="submit" title="حذف" aria-label="حذف السجل">🗑</button></form>@endif
    @endif
</div>
@endunless
