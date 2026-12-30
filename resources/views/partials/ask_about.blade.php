{{-- «اسأل عن هذا السجل»: يفتح صفحةَ السؤال عنه ولا يسأل، فلا كلفةَ لفتحها. ولا يظهر لمن لا يستطيع السؤال. $module · $id --}}
@if ($askAbout = \App\Support\Ai\Ask\AskSubject::offered(auth()->user(), $module, (string) $id))
    <a class="btn ghost sm" href="{{ route('ask.index', ['module' => $module, 'id' => $id]) }}" data-ask-about>✨ اسأل عن {{ $askAbout->noun() }}</a>
@endif
