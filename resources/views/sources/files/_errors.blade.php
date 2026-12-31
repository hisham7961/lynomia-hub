{{-- كل ما رُدّ عند حقل، لا أوله وحده --}}
@foreach ((array) $of as $key)@foreach (\Illuminate\Support\Arr::flatten($errors->get($key)) as $said)<p class="ferr" role="alert">{{ $said }}</p>@endforeach @endforeach
