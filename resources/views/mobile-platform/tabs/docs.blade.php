{{-- الوثائق (§43/§88): فهرسٌ حيٌّ لوثائقِ الجاهزية والمركز + مراجعُ حيّة، وعارضٌ آمنٌ
     لوثيقةٍ مُختارة (النصُّ يُطمَس بـBlade — لا حقنَ HTML، ولا اجتيازَ مسار). --}}
@php
    $base = fn (array $q = []) => route('mobileplatform.index', array_merge(['tab' => 'docs'], $q));
@endphp

@if ($docContent !== null)
    {{-- ═════ عارضُ وثيقةٍ آمن (نصٌّ خامٌّ مطموس) ═════ --}}
    <div class="toolbar"><a class="btn ghost xs" href="{{ $base() }}">→ عودة للفهرس</a></div>
    <article class="tc-sheet">
        <h3 class="mono ltr">{{ $docName }}</h3>
        <pre>{{ $docContent }}</pre>
    </article>
@elseif ($docSet !== '' && $docName !== '')
    <div class="toolbar"><a class="btn ghost xs" href="{{ $base() }}">→ عودة للفهرس</a></div>
    @include('partials.empty', ['text' => 'لا وثيقةَ بهذا الاسم (أو خارج القائمة المسموحة)', 'icon' => '📄'])
@else
    {{-- ═════ الفهرس ═════ --}}
    @foreach ([['readiness', 'وثائقُ جاهزيّة الجوال', 'docs/mobile-readiness', 'h-violet'], ['center', 'وثائقُ مركز منصّة الجوال', 'docs/mobile-platform-center', 'h-teal']] as [$set, $sl, $sp, $sh])
        <section class="tc-plain">
            <h3>{{ $sl }} <small>{{ count($docs[$set]) }} وثيقة في <span class="mono ltr">{{ $sp }}</span></small></h3>
            <ul class="tc-spines {{ $sh }}">
                @forelse ($docs[$set] as $d)
                    <li><a href="{{ $base(['doc_set' => $set, 'doc' => $d['name']]) }}"><b>{{ $d['title'] }}</b><small class="mono ltr">{{ $d['path'] }}</small></a></li>
                @empty
                    <li class="nil">لا وثائق</li>
                @endforelse
            </ul>
        </section>
    @endforeach

    <section class="tc-plain">
        <h3>مراجعُ حيّة <small>مولَّدةٌ لحظتَها لا محفوظة</small></h3>
        <dl class="tc-srcs">
            <div><dt>مواصفةُ OpenAPI (الجوال)</dt><dd><a href="{{ $docs['live']['openapi'] }}" target="_blank" rel="noopener">فتح ↗</a></dd></div>
            <div><dt>Apple App Site Association</dt><dd><a href="{{ $docs['live']['aasa'] }}" target="_blank" rel="noopener">فتح ↗</a></dd></div>
            <div><dt>Android assetlinks.json</dt><dd><a href="{{ $docs['live']['assetlinks'] }}" target="_blank" rel="noopener">فتح ↗</a></dd></div>
            <div><dt>مُستكشِفُ المسارات وسجلُّ القدرات</dt><dd><a href="{{ route('mobileplatform.index', ['tab' => 'api']) }}">تبويب الـAPI ←</a></dd></div>
        </dl>
        <p class="sub">الوثائقُ تُعرَض نصّاً خاماً (لا حقنَ HTML)؛ مصدرُها في المستودع تحت <span class="mono">docs/</span>.</p>
    </section>
@endif
