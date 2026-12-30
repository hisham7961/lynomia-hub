{{-- من يقول السببَ نفسَه غيرَ من تصدّر: السببُ سطرٌ واحد، ولا يضيع من قاله --}}
@if ($also)
<details class="also"><summary>يقوله أيضاً {{ \App\Support\Platform\Counted::of(count($also), 'source') }}</summary>
    <ul>@foreach ($also as $a)<li><a href="{{ $a['url'] }}">{{ $a['title'] }}</a><small>{{ $a['why'] }}</small></li>@endforeach</ul>
</details>
@endif
