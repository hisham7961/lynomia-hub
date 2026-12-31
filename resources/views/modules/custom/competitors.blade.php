{{-- من سجل المنافس إلى أصنافه وأسعارها بأيامها، في كلِّ شركةٍ يتابعه فيها القارئ. يتوقع $row --}}
@php $followed = \App\Support\Insights\Strategy\Market\RivalBook::followed(auth()->user(), (string) $row->id); @endphp
@if ($followed)<section class="sl-src"><h3>أصنافُه وأسعارُها</h3><ul class="wq-acted">@foreach ($followed as $id => $c)<li><span><a href="{{ route('market.rival', ['id' => $row->id, 'company' => $id]) }}">{{ $c['name'] }}</a></span><small>{{ $c['items'] ? \App\Support\Platform\Counted::of($c['items'], 'item') : 'لا صنفَ مسجلاً بعد' }}</small></li>@endforeach</ul></section>@endif
