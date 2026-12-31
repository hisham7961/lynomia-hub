{{-- نموذج المسار — يخدم الإنشاء والتعديل معاً.
     يتوقع: $def $module $users، و$flow اختيارياً (تعديل) وإلا فإنشاء. --}}
@php
    // سياق الإنشاء لا يمرّر $flow — تعريفه أولاً شرطٌ لأن الإغلاقات أدناه
    // تلتقطه بـ use، وPHP يرفع «متغير غير معرّف» عند تعريف الإغلاق نفسه
    $flow = $flow ?? null;
    $isEdit = (bool) $flow;
    // قيم العرض: المُدخل السابق عند خطأ التحقق، ثم قيم المسار عند التعديل، ثم الفراغ
    $v = function (string $key, $fallback = '') use ($isEdit, $flow) {
        return old($key, $isEdit ? ($flow->{$key} ?? $fallback) : $fallback);
    };
    // إجراءات المسار مفهرسة بنوعها — لتعبئة الصناديق
    $acts = [];
    if ($isEdit) foreach ((array) $flow->actions as $a) $acts[$a['type'] ?? ''] = $a;
    // خانةُ الموظف الرقمي لمن يُختار الآن، وما سواه يُعرض تحته كما هو
    unset($acts['digital']);
    if ($digitalSlot ?? null) $acts['digital'] = $digitalSlot;
    $on = fn (string $type, string $input) => old($input) !== null
        ? (bool) old($input)
        : isset($acts[$type]);
    $av = fn (string $type, string $key, string $input, $fallback = '') => old($input,
        $acts[$type][$key] ?? $fallback);
@endphp

<form method="POST" action="{{ $isEdit ? route('flows.update', $flow->id) : route('flows.store') }}">
    @csrf
    @if ($isEdit) @method('PUT') @endif
    <input type="hidden" name="m" value="{{ $module }}">
    <div class="fld tc-name"><label>اسم المسار <b class="req">*</b></label>
            <input class="inp" name="name" required maxlength="190" value="{{ $v('name') }}"
                   placeholder="مثال: تنبيه المالكين عند تذكرة عاجلة"></div>
    <ol class="tc-rail">
    <li class="h-petrol"><i aria-hidden="true">⚡</i><h4>عندما يحدث</h4><div class="fg">
        <div class="fld"><label>متى يعمل؟ <b class="req">*</b></label>
            @php $curEvent = $v('event', 'created'); @endphp
            <select class="inp" name="event">
                <option value="created" @selected($curEvent === 'created')>عند إنشاء سجل</option>
                <option value="updated" @selected($curEvent === 'updated')>عند تعديل سجل</option>
                <option value="status" @selected($curEvent === 'status')>عند تحول الحالة إلى…</option>
                <option value="alert" @selected($curEvent === 'alert')>عند تنبيه من قاعدة تقارن حقلاً في السجل</option>
                @php $sem = \App\Support\Platform\HubEvents::namesFor($def['key'] ?? ''); @endphp
                @if (count($sem))
                    {{-- أحداث الأعمال: تُغني عن مطابقة نص الحالة يدوياً --}}
                    <optgroup label="أحداث الأعمال">
                        @foreach ($sem as $ev => $lbl)
                            <option value="{{ $ev }}" @selected($curEvent === $ev)>{{ $lbl }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </select></div>
        <div class="fld"><label>الحالة الهدف <span class="sub">(لحدث تحول الحالة)</span></label>
            @php
                $stField = collect($def['fields'])->firstWhere('col', $def['status'] ?? '');
                $curStatus = $v('status_to');
            @endphp
            @if ($stField && ! empty($stField['options']))
                <select class="inp" name="status_to"><option value=""></option>
                    @foreach ($stField['options'] as $o)<option @selected($curStatus === $o)>{{ $o }}</option>@endforeach
                </select>
            @else
                <input class="inp" name="status_to" value="{{ $curStatus }}" placeholder="اكتب الحالة نصاً">
            @endif</div>
    </div>

    </li><li class="h-amber"><i aria-hidden="true">🔀</i><h4>بشرط <small>اختياري</small></h4>
    @php $curCondField = $v('cond_field'); $curCondOp = $v('cond_op', 'eq'); @endphp
    <div class="crow">
        <select class="inp" name="cond_field"><option value="">— بلا شرط —</option>
            @foreach ($def['fields'] as $f)@continue(in_array($f['type'], ['file', 'img', 'sec'], true))<option value="{{ $f['key'] }}" @selected($curCondField === $f['key'])>{{ $f['label'] }}</option>@endforeach
        </select>
        <select class="inp" name="cond_op" aria-label="مقارنة الشرط">
            <option value="eq" @selected($curCondOp === 'eq')>يساوي</option>
            <option value="has" @selected($curCondOp === 'has')>يحتوي</option>
            <option value="gt" @selected($curCondOp === 'gt')>أكبر من</option>
            <option value="lt" @selected($curCondOp === 'lt')>أصغر من</option>
        </select>
        <input class="inp" name="cond_value" value="{{ $v('cond_value') }}" placeholder="القيمة">
    </div>

    </li><li class="h-teal"><i aria-hidden="true">▶️</i><h4>افعل <small>فعّل ما تريد من الإجراءات</small></h4>
    <p class="tc-tpl">في النصوص: {{ '{' }}مفتاح_الحقل{{ '}' }} و{{ '{' }}_display{{ '}' }} و{{ '{' }}_module{{ '}' }} و{{ '{' }}_by{{ '}' }}</p>
    @error('actions')<div class="ferr" style="margin-bottom:8px">{{ $message }}</div>@enderror
    <div class="tc-acts">
        <div class="tc-act">
            <label class="chk"><input type="checkbox" name="a_notify" value="1" @checked($on('notify', 'a_notify'))> 🔔 إشعار داخلي</label>
            <div class="crow">
                @php $notifyTo = $av('notify', 'to', 'a_notify_to', 'owners'); @endphp
                <select class="inp" name="a_notify_to">
                    <option value="owners" @selected($notifyTo === 'owners')>للمالكين والمعتمدين</option>
                    @foreach ($users as $uid => $un)<option value="{{ $uid }}" @selected((string) $notifyTo === (string) $uid)>{{ $un }}</option>@endforeach
                </select>
                <input class="inp" name="a_notify_text" value="{{ $av('notify', 'text', 'a_notify_text') }}"
                       placeholder="النص — مثال: تذكرة عاجلة: {{ '{' }}_display{{ '}' }}">
            </div>
        </div>
        <div class="tc-act">
            <label class="chk"><input type="checkbox" name="a_tg" value="1" @checked($on('tg', 'a_tg'))> 📨 رسالة تلجرام (لقناة الشركة)</label>
            <input class="inp" name="a_tg_text" value="{{ $av('tg', 'text', 'a_tg_text') }}" placeholder="نص الرسالة بالقوالب">
        </div>
        <div class="tc-act">
            <label class="chk"><input type="checkbox" name="a_mail" value="1" @checked($on('mail', 'a_mail'))> ✉️ بريد إلكتروني</label>
            <div class="crow">
                <input class="inp ltr" type="email" name="a_mail_to" value="{{ $av('mail', 'to_email', 'a_mail_to') }}"
                       placeholder="to@example.com">
                <input class="inp" name="a_mail_text" value="{{ $av('mail', 'text', 'a_mail_text') }}" placeholder="نص الرسالة">
            </div>
        </div>
        <div class="tc-act">
            <label class="chk"><input type="checkbox" name="a_task" value="1" @checked($on('task', 'a_task'))> ✅ إنشاء مهمة (ترث مشروع السجل)</label>
            <div class="crow">
                <input class="inp" name="a_task_title" value="{{ $av('task', 'text', 'a_task_title') }}"
                       placeholder="عنوان المهمة — مثال: متابعة {{ '{' }}_display{{ '}' }}">
                @php $taskTo = $av('task', 'assignee', 'a_task_assignee'); @endphp
                <select class="inp" name="a_task_assignee"><option value="">بلا مسؤول</option>
                    @foreach ($users as $uid => $un)<option value="{{ $uid }}" @selected((string) $taskTo === (string) $uid)>{{ $un }}</option>@endforeach
                </select>
            </div>
        </div>
        {{-- خارج `tc-act`: ما فيه يُخفى ما لم يُختر، وهذا يُقرأ قبل أن يُختار حذفُه --}}
        @if ($digitalRest ?? [])
        <div>
            @foreach ($digitalRest as $x)
            <p><b>عمل محفوظ لموظف رقمي{{ $x['name'] === null ? '' : ' (' . $x['name'] . ')' }}:</b> {{ $x['text'] }}</p>
            @if ($x['why'] !== null)<p class="tk-hint">لا يعمل الآن: {{ $x['why'] }}.</p>@endif
            @endforeach
            <p class="tk-hint">يبقى في المسار كما هو ما لم تحذفه.</p>
            <label class="chk"><input type="checkbox" name="a_digital_drop" value="1" @checked(old('a_digital_drop'))> احذف هذا العمل المحفوظ من المسار</label>
        </div>
        @endif
        @if ($digital ?? [])
        <div class="tc-act">
            <input type="hidden" name="a_digital_shown" value="1">
            <label class="chk"><input type="checkbox" name="a_digital" value="1" @checked($on('digital', 'a_digital'))> 🤖 عمل لموظف رقمي (ما تشابه في دقائق عمل واحد)</label>
            <div class="crow">
                @php $digitalTo = $av('digital', 'deployment', 'a_digital_who'); @endphp
                <select class="inp" name="a_digital_who" aria-label="الموظف الرقمي"><option value="">اختر الموظف الرقمي</option>
                    @foreach ($digital as $id => $n)<option value="{{ $id }}" @selected($digitalTo === $id)>{{ $n }}</option>@endforeach
                </select>
                <input class="inp" name="a_digital_text" maxlength="290" value="{{ $av('digital', 'text', 'a_digital_text') }}" placeholder="المطلوب، بلا قوالب. مثال: ما الذي سينفد قريباً؟">
            </div>
            @error('a_digital_who')<div class="ferr">{{ $message }}</div>@enderror
        </div>
        @endif
        <div class="tc-act">
            <label class="chk"><input type="checkbox" name="a_set" value="1" @checked($on('set', 'a_set'))> ✏️ تعيين قيمة حقل في السجل نفسه</label>
            <div class="crow">
                @php $setField = $av('set', 'field', 'a_set_field'); @endphp
                <select class="inp" name="a_set_field">
                    @foreach ($def['fields'] as $f)@continue(in_array($f['type'], ['file', 'img', 'sec', 'ref'], true))<option value="{{ $f['key'] }}" @selected($setField === $f['key'])>{{ $f['label'] }}</option>@endforeach
                </select>
                <input class="inp" name="a_set_value" value="{{ $av('set', 'value', 'a_set_value') }}" placeholder="القيمة">
            </div>
        </div>
    </div>
    </li></ol>
    <div class="formfoot">
        <button class="btn p">{{ $isEdit ? '💾 حفظ التعديل' : '🪄 إنشاء المسار' }}</button>
        @if ($isEdit)
            <a class="btn ghost" href="{{ route('flows.index', ['m' => $module]) }}">إلغاء</a>
        @endif
    </div>
</form>
