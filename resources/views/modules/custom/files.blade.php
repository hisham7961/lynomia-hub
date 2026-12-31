{{-- السريةُ المهنية على الوثيقة: لحامل إذنها وحدَه --}}
@php $priv = $row->trashed() ? null : \App\Support\Documents\Privilege::panel(auth()->user(), 'files', (string) $row->id, [$row]); @endphp
@if ($priv && ($row->privileged_at || $priv['mark']))
<section class="{{ $row->privileged_at ? 'sl-next' : 'sl-why' }}" id="privilege" aria-labelledby="pv-h">
    <h3 id="pv-h">{{ $row->privileged_at ? 'هذه الوثيقةُ سريةٌ مهنياً' : 'السرية المهنية' }}</h3>
    @if ($row->privileged_at || old('paper') === (string) $row->id)@include('law._privilege', ['paper' => $row, 'of' => 'document', 'p' => $priv])
    @else<details class="wq-more"><summary>هذه الوثيقةُ مشورةُ محامٍ</summary>@include('law._privilege', ['paper' => $row, 'of' => 'document', 'p' => $priv])</details>@endif
</section>
@endif
