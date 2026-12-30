{{-- السجلُّ الذي يُسأل عنه، و«لخّصه» قبل أوّلِ سؤال. $about من `AskSubject::card` --}}
<div class="aq-about">
    <p><small>{{ $about['label'] }}</small><a href="{{ route('m.show', [$about['module'], $about['id']]) }}">{{ $about['title'] }}</a></p>
    @if ($ready && ! $result && ! $thread)<button class="btn p" form="asksum" data-ask-submit>لخّص {{ $about['noun'] }}</button>@endif
</div>
