{{-- المساعدُ التنفيذيّ — «مسودةٌ ثمّ تأكيد» (App\Support\Ai\Assist\DraftAssistant). لا يظهر ما لم يكن
     للمستخدم رايةُ المساعد والبوّابةُ جاهزة ونوعٌ يملك هدفَه؛ والنقرُ يعرض مسودةً ولا يكتب شيئاً. --}}
@php $assistKinds = \App\Support\Ai\Assist\DraftAssistant::kindsFor(auth()->user(), $aModule); @endphp
@if ($assistKinds)
    <section class="wq-box wq-draft" data-assist-card>
        <h4>المساعد <small>يقترح مسودةً ولا يحفظ شيئاً</small></h4>
        @foreach ($assistKinds as $k => $d)
            <form method="POST" action="{{ route('assist.draft') }}" class="inline">@csrf
                <input type="hidden" name="kind" value="{{ $k }}">
                <input type="hidden" name="module" value="{{ $aModule }}">
                <input type="hidden" name="id" value="{{ $aRecordId }}">
                @if (! empty($d['input']))
                    <label>{{ $d['input']['label'] }}
                        <textarea name="{{ $d['input']['name'] }}" rows="4" maxlength="{{ $d['input']['max'] }}" class="inp ltr mono"></textarea></label>
                @endif
                <button class="btn sm">{{ $d['label'] }}</button>
            </form>
        @endforeach
    </section>
@endif
