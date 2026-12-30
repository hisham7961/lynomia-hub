@extends('layouts.app')
@section('title', 'المحفوظات')
@section('content')

<div class="tk-top"><h2>المحفوظات</h2><p>{{ count($rows) ? count($rows) . ' عنصراً، تُفتح بصلاحيتك لحظتها' : 'رسائلُ تعود إليها لاحقاً' }}</p></div>

@if (empty($rows))
    @include('partials.empty', ['icon' => '🔖', 'text' => 'لا محفوظات بعد — احفظ رسالةً من قناةٍ أو محادثةٍ لتعود إليها هنا.'])
@else
    <div class="sv-wall">
    @foreach ($rows as $row)
        <article class="{{ $row['available'] ? '' : 'gone' }}">
            <p>{{ $row['available'] ? $row['title'] : '🔒 لم تعد متاحةً لك — أُزيلت أو زالت صلاحيتُك عليها' }}</p>
            @if ($row['note'])<small class="sv-note">📝 {{ $row['note'] }}</small>@endif
            <footer>
                <span class="cv-ava {{ 'h-' . \App\Support\Platform\Modules\Face::hue($row['author'] ?? null) }}"><span>{{ mb_substr($row['author'] ?? '؟', 0, 1) }}</span></span>
                <span class="cv-who"><b>{{ $row['author'] ?? 'غير معروف' }}</b><small>{{ $row['type'] === 'dm' ? 'رسالة مباشرة' : 'قناة' }}، {{ optional($row['when'])->diffForHumans() }}</small></span>
            </footer>
            <div class="sv-do">
                @if ($row['available'] && $row['link'])<a class="btn p sm" href="{{ $row['link'] }}">فتحُ الرسالة ↩</a>@endif
                <form method="POST" action="{{ route('saved.destroy', $row['saved']->id) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn ghost sm" type="submit" title="إزالة من المحفوظات">إزالة</button>
                </form>
            </div>
        </article>
    @endforeach
    </div>
@endif

@endsection
