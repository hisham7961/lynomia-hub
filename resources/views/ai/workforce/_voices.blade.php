{{-- أقوالُ الموظفين الرقميين في قرارٍ أو لاجتماع، وسؤالُهم. المتغيّرات: $module و$row --}}
@php $vo = \App\Support\Ai\Workforce\Voices::page(auth()->user(), $module, $row); $isMeet = $module === 'meetings'; @endphp
@if ($vo && ($vo['voices'] || $vo['who'] || $vo['why']))
<section class="ai-form" id="voices" aria-labelledby="vo-h"><h3 id="vo-h">{{ $isMeet ? 'أوراق الموظفين الرقميين للاجتماع' : 'آراء الموظفين الرقميين' }}</h3>
    <p class="tk-hint">{{ $isMeet ? 'ما يقترحونه لا يصير قراراً حتى يقرّه إنسان.' : 'آراء استشارية لا تغيّر القرار ولا خياراته. وكل قول بلا دليل موسوم.' }}</p>
    @foreach ($vo['voices'] as $v)
        @if ($v['question'])<p class="tk-hint">السؤال: {{ $v['question'] }}</p>@endif
        @if ($v['changed'])<p class="wf-warn">⚠️ سُحب دليل بُني عليه هذا الرأي بعد كتابته.</p>@endif
        @include('ai.workforce._run', ['r' => $v['run']])
        @if ($v['lines'])<ul class="wf-lines" aria-label="ما اقترحه">@foreach ($v['lines'] as $l)<li><span>{{ $l['text'] }} @if ($l['bare'])<mark>بلا مصدر</mark>@endif</span>
            @if ($l['adopted'])<span class="bdg ok">أُقرّ</span>@else<form method="POST" action="{{ route('ai.workforce.voices.adopt', $v['id']) }}">@csrf<input type="hidden" name="key" value="{{ $l['key'] }}"><button class="btn ghost sm" data-confirm="إقرار هذا قراراً باسمك؟">أقرّه قراراً</button></form>@endif</li>@endforeach</ul>@endif
        @if ($v['long'])<p class="tk-hint">في الورقة {{ \App\Support\Platform\Counted::of($v['long'], 'line') }} أطول من أن تُقرّ من هنا. اكتبها قراراً بنفسك.</p>@endif
    @endforeach
    @if ($vo['who'])
    <details class="wf-do" @if (old('employees')) open @endif><summary class="btn ghost">{{ $isMeet ? 'اطلب ورقة للاجتماع' : 'اسأل عن رأيهم' }}</summary>
        <form method="POST" action="{{ route('ai.workforce.voices.ask', [$module, $row->id]) }}">@csrf
            <fieldset class="wf-pick"><legend>من تسأل؟ (حتى {{ \App\Support\Ai\Workforce\Voices::MOST }})</legend>@foreach ($vo['who'] as $id => $n)<label class="chk"><input type="checkbox" name="employees[]" value="{{ $id }}" @checked(in_array($id, (array) old('employees'), true))> {{ $n }}</label>@endforeach</fieldset>
            <label>سؤال محدد (اختياري)<textarea class="inp" name="question" rows="2" maxlength="1000">{{ old('question') }}</textarea></label>
            @if ($vo['projects'])<label>تُكتب مهامهم في مشروع<select class="inp" name="project" @required($vo['needs_project'])><option value="">{{ $vo['needs_project'] ? 'اختر' : 'بلا مشروع' }}</option>@foreach ($vo['projects'] as $id => $n)<option value="{{ $id }}" @selected(old('project') === (string) $id)>{{ $n }}</option>@endforeach</select></label>@endif
            <label>سقف كلفة الجلسة كلها بالدولار<input class="inp ltr" name="cap" inputmode="decimal" required maxlength="20" value="{{ old('cap') }}"><small>يُقسم عليهم بالتساوي</small></label>
            <button class="btn p">{{ $isMeet ? 'اطلبها' : 'اسألهم' }}</button></form></details>
    @elseif ($vo['why'])<p class="tk-hint">{{ $vo['why'] }}</p>@endif
</section>
@endif
