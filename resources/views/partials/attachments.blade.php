{{-- المرفقات الشاملة — يتوقع: $aModule $aRecordId $attachments $aUsers (id=>name) --}}
@php
    // **رؤيةُ الوثيقة تتبع القاعدة**: الوثيقةُ الممنوعةُ صراحةً عن المستخدمِ لا تُعرَض
    // أصلاً — لا اسمَ، ولا مصغّرة، ولا عدّ. (المالكُ يتجاوز، فيرى الكلَّ.) تحميلٌ دفعيٌّ
    // للقواعدِ ثمّ ترشيح (لا N+1). فلا «رؤيةٌ غير مُفسَّرة» في القائمة نفسِها.
    $attachments = \App\Support\Documents\DocumentPolicy::filterListable(auth()->user(), $attachments);

    // التحكّمُ بوصولِ الوثيقةِ على مستوى المورد (Permissions 360 · وثائق · المستوى 5/6):
    // للمالكِ أو محرِّرِ الوحدة. تُحمَّل القواعدُ والأدوارُ دفعةً واحدةً (لا N+1).
    $aCanAcl = hub_is_owner() || hub_can(auth()->user(), $aModule, 'e');
    $aAcl = ($aCanAcl && \Illuminate\Support\Facades\Schema::hasTable('document_access_rules'))
        ? \Illuminate\Support\Facades\DB::table('document_access_rules')
            ->where('resource_type', 'attachment')
            ->whereIn('resource_id', $attachments->pluck('id'))
            ->get()->groupBy('resource_id')
        : collect();
    $aRoles = $aCanAcl ? \App\Models\Role::where('is_owner', false)->orderBy('name')->get(['id', 'name']) : collect();
    // الأشخاصُ الداخليّون (لا عملاء) — لسماحِ/منعِ أفرادٍ بأعيانهم
    $aPeople = $aCanAcl ? \App\Models\User::where('status', 'نشط')
        ->where(fn ($q) => $q->whereNull('account_type')->orWhere('account_type', '!=', 'client'))
        ->orderBy('name')->limit(500)->get(['id', 'name']) : collect();
    // خرائطُ الأسماءِ لعرضِ القواعدِ بالاسمِ لا بالمعرِّف
    $aRoleNames = $aRoles->pluck('name', 'id');
    $aPeopleNames = $aPeople->pluck('name', 'id');
    $aScan = \App\Support\Security\Scanning\FileScans::on();
    // السريةُ المهنية: لحامل إذنها وحدَه، وما ليس له لم يصل إلى هنا أصلاً
    $aPriv = \App\Support\Documents\Privilege::panel(auth()->user(), $aModule, (string) $aRecordId, $attachments);
    $aHeld = $attachments->filter(fn ($a) => \App\Support\Documents\DocumentPolicy::privileged($a))->pluck('id')->flip();
    $aLeave = $attachments->count() - $aHeld->count();
@endphp
<section class="wq-att" id="attachments">
    <header class="wq-h"><h3>المرفقات <small>{{ $attachments->count() }}</small></h3>
        {{-- حزمةٌ واحدةٌ بدل اثنتي عشرة ضغطة — بالأسماء الأصلية كما رُفعت --}}
        @if ($aLeave > 1 && class_exists(\ZipArchive::class))
            <a class="btn ghost xs" href="{{ route('att.zip', [$aModule, $aRecordId]) }}" title="تنزيل مرفقات هذا السجل في ملف مضغوط{{ $aHeld->count() ? '، بلا السريّ منها مهنياً' : '' }}">{{ $aHeld->count() ? 'تحميل غير السريّ (ZIP)' : 'تحميل الكل (ZIP)' }}</a>
        @endif
    </header>

    @if ($attachments->count())<ul class="wq-files">@endif
    @forelse ($attachments as $a)
        @php
            $isImg = in_array($a->mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/avif'], true);
            $isPdf = $a->mime === 'application/pdf';
            $aNote = $a->note ?: $a->field; $aGone = $a->expires_at && $a->expires_at->isPast();
            $aBad = $a->av_status === 'infected';   // لا يُفتح ولا يُنزَّل، ويبقى حذفُه
            $aUnseen = $aScan && in_array($a->av_status, ['pending', 'error'], true) ? '، لم يُفحص' : '';
        @endphp
        <li id="att-{{ $a->id }}">
            {{-- الصورُ تُرى قبل أي ضغطة، وغيرُها ورقةٌ باسم صيغتها --}}
            @if ($aBad)<span class="wq-th"><b>محجوب</b></span>
            @elseif ($isImg)<a class="wq-th" href="{{ route('att.view', $a->id) }}" target="_blank" rel="noopener" title="فتح المعاينة في تبويب"><img src="{{ route('att.view', $a->id) }}" alt="{{ $a->original_name }}" loading="lazy"></a>
            @elseif ($isPdf)<a class="wq-th pdf" href="{{ route('att.view', $a->id) }}" target="_blank" rel="noopener" title="فتح المعاينة في تبويب"><b>PDF</b></a>
            @else<span class="wq-th"><b class="ltr">{{ \Illuminate\Support\Str::limit(strtoupper(pathinfo((string) $a->original_name, PATHINFO_EXTENSION)) ?: 'ملف', 5, '') }}</b></span>@endif
            <div class="wq-fi">
                @if ($aBad)<b>{{ \Illuminate\Support\Str::limit($a->original_name, 60) }}</b><p><span class="late">وجد فيه فحص الملفات برنامجاً خبيثاً، فلا يُفتح.</span></p>
                @else<a href="{{ route('att.dl', $a->id) }}" title="تنزيل بصيغته الأصلية"><b>{{ \Illuminate\Support\Str::limit($a->original_name, 60) }}</b></a>@endif
                @if ($aHeld->has($a->id))<p><span class="bdg wn">سرية مهنية</span></p>@endif
                @if ($a->kind)<p>{{ hub_doc_label($aModule, $a->kind) }}@if (hub_doc_sensitive($aModule, $a->kind)) <em title="بياناتٌ شخصيّة أو ماليّة — يُنصَح بضبطِ وصولٍ صريح">حسّاس</em>@endif</p>@endif
                <p>{{ hub_bytes($a->size) }}، {{ $aUsers[$a->uploaded_by] ?? '—' }}، <bdi>{{ optional($a->created_at)->format('Y-m-d H:i') }}</bdi>@if ($a->downloads)، نُزّل {{ $a->downloads }}@endif{{ $aUnseen }}</p>
                @if ($a->doc_no || $a->expires_at)<p>@if ($a->doc_no)رقم {{ $a->doc_no }} @endif @if ($a->expires_at)<span class="{{ $aGone ? 'late' : '' }}">ينتهي {{ $a->expires_at->toDateString() }}</span>@endif</p>@endif
                @if ($aNote)<p>«{{ \Illuminate\Support\Str::limit($aNote, 60) }}»</p>@endif
                <div class="wq-fa">@unless ($aBad)<a href="{{ route('att.dl', $a->id) }}">تحميل</a>@endunless
                @if ($a->uploaded_by === auth()->id() || hub_is_owner() || hub_can(auth()->user(), $aModule, 'e'))
                    <form method="POST" action="{{ route('att.destroy', $a->id) }}" data-confirm="حذف المرفق «{{ \Illuminate\Support\Str::limit($a->original_name, 40) }}»؟">
                        @csrf @method('DELETE')<button aria-label="حذف المرفق {{ $a->original_name }}">حذف</button>
                    </form>
                @endif
                </div>
            {{-- التحكّمُ بالوصول (المستوى 5/6): سماحٌ/منعٌ لهذه الوثيقةِ بعينها لدورٍ — للمالك/المحرِّر --}}
            @if ($aCanAcl)
                @php $aRows = $aAcl[$a->id] ?? collect(); @endphp
                <details class="wq-acl">
                    <summary>الوصول @if ($aRows->count()) <span class="bdg wn">{{ $aRows->count() }} قاعدة</span>@endif</summary>
                    <div>
                        @foreach ($aRows as $ar)
                            @php $arName = $ar->principal_type === 'role'
                                ? ($aRoleNames[$ar->principal_id] ?? 'دورٌ محذوف')
                                : ($aPeopleNames[$ar->principal_id] ?? 'مستخدمٌ محذوف'); @endphp
                            <div class="wq-rule">
                                <span class="bdg {{ $ar->effect === 'deny' ? 'bad' : 'ok' }}">{{ $ar->effect === 'deny' ? 'منع' : 'سماح' }}</span>
                                <span>{{ $ar->principal_type === 'role' ? 'دور' : 'شخص' }}: <b>{{ $arName }}</b></span>
                                <form method="POST" action="{{ route('att.access.clear', [$a->id, $ar->id]) }}" class="inline">
                                    @csrf @method('DELETE')
                                    <button class="btn ghost xs" aria-label="إزالة قاعدة الوصول">إزالة</button>
                                </form>
                            </div>
                        @endforeach
                        {{-- ضبطةٌ واحدة: عدّةُ أدوارٍ و/أو عدّةُ أشخاص (اختر عدّةً بـCtrl/⌘ أو السحب) --}}
                        <form method="POST" action="{{ route('att.access', $a->id) }}">
                            @csrf
                            <div>
                                <label class="sub" for="acl-roles-{{ $a->id }}">الأدوار</label>
                                <select class="inp" id="acl-roles-{{ $a->id }}" name="roles[]" multiple size="4">
                                    @foreach ($aRoles as $role)<option value="{{ $role->id }}">{{ $role->name }}</option>@endforeach
                                </select>
                            </div>
                            <div>
                                <label class="sub" for="acl-users-{{ $a->id }}">الأشخاص</label>
                                <select class="inp" id="acl-users-{{ $a->id }}" name="users[]" multiple size="4">
                                    @foreach ($aPeople as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
                                </select>
                            </div>
                            <div>
                                <label class="sub" for="acl-effect-{{ $a->id }}">القرار</label>
                                <select class="inp" id="acl-effect-{{ $a->id }}" name="effect">
                                    @unless ($aHeld->has($a->id))<option value="allow">سماح</option>@endunless
                                    <option value="deny">منع</option>
                                </select>
                            </div>
                            <button class="btn ghost sm" type="submit">حفظ للمحدَّدين</button>
                        </form>
                        <div class="sub">اختر أكثر من دورٍ أو شخصٍ معاً (Ctrl/⌘ أو السحب) ثمّ «حفظ للمحدَّدين».</div>
                    </div>
                </details>
            @endif
            @if ($aPriv['mark'] || $aHeld->has($a->id))
                <details class="wq-acl" @if (old('paper') === (string) $a->id) open @endif><summary>السرية المهنية</summary><div>
                    @if ($aHeld->has($a->id) && ! $a->privileged_at)<p class="wq-nil">سريتُها من الوثيقة التي هي ملفُّها، فتُرفع عنها.</p>
                    @else @include('law._privilege', ['paper' => $a, 'of' => 'attachment', 'p' => $aPriv])@endif</div></details>
            @endif
            </div>
            {{-- المعاينةُ داخل الصفحة نفسها بلا منبثقات --}}
            @if ($isImg || $isPdf)
                <details class="wq-peek"><summary>معاينة كاملة داخل الصفحة</summary>
                    @if ($isImg)<img src="{{ route('att.view', $a->id) }}" alt="{{ $a->original_name }}" loading="lazy">
                    @else<iframe src="{{ route('att.view', $a->id) }}" title="{{ $a->original_name }}" loading="lazy"></iframe>@endif
                </details>
            @endif
        </li>
    @empty
        <p class="wq-nil">لا مرفقات بعد. العقدُ والإيصالُ والتصميمُ مكانُها هنا.</p>
    @endforelse
    @if ($attachments->count())</ul>@endif

    <form method="POST" action="{{ route('att.store') }}" enctype="multipart/form-data" class="wq-drop">
        @csrf
        <input type="hidden" name="module" value="{{ $aModule }}">
        <input type="hidden" name="record_id" value="{{ $aRecordId }}">
        {{-- **رفعٌ متعدد**: لقطاتُ المتجر تُرفع ثمانياً وعشراً — فلا تُكرَّر دورةُ الرفع لكل صورة --}}
        <label for="att-file">أضف ملفاتٍ <small>حتى {{ \App\Http\Controllers\Web\AttachmentController::BATCH_MAX }} معاً</small></label>
        <input class="inp" id="att-file" type="file" name="files[]" multiple required>
        @php $aSpec = hub_doc_spec($aModule); @endphp
        @if ($aSpec)
            <label class="vh" for="att-kind">نوع الوثيقة</label>
            <select class="inp" id="att-kind" name="kind">
                <option value="">— نوع الوثيقة (اختياري) —</option>
                @foreach ($aSpec as $d)
                    <option value="{{ $d['key'] }}" @selected(request()->query('kind') === $d['key'])>{{ $d['label'] }}</option>
                @endforeach
            </select>
        @endif
        <details><summary>{{ $aSpec ? 'رقمها وانتهاؤها وملاحظة' : 'ملاحظة' }}</summary>
            @if ($aSpec)
                <label for="att-docno">رقم الوثيقة</label>
                <input class="inp" id="att-docno" type="text" name="doc_no" maxlength="80">
                <label for="att-exp">تاريخ الانتهاء</label>
                <input class="inp" id="att-exp" type="date" name="expires_at" title="يدخل رادار «ينتهي قريباً»">
            @endif
            <label for="att-note">ملاحظة</label>
            <input class="inp" id="att-note" type="text" name="note" maxlength="300">
        </details>
        <button class="btn p sm" type="submit">إرفاق</button>
    </form>
    @php $upCap = hub_upload_cap(); @endphp
    <p class="wq-nil">
        الحدّ الأقصى للملف: <b>{{ hub_bytes($upCap['appKb'] * 1024) }}</b>
        @if ($upCap['byPhp'])
            {{-- الملفُّ الكبير لا يُرسَل دفعةً واحدة بل قطعاً تمرّ من سقف الخادم،
                 فالسقفُ المعلن هو حدُّ النظام لا حدُّ الطلب الواحد --}}
            — الأكبر من {{ hub_bytes($upCap['chunkAt'] * 1024) }} يُرفع
            <b>مقطَّعاً تلقائياً</b> ليتجاوز سقفَ الخادم ({{ hub_bytes($upCap['phpKb'] * 1024) }})
        @endif
        . يظهر عدّادُ التقدّم أثناء الرفع.
    </p>
    @error('kind')<div class="err">{{ $message }}</div>@enderror
    @error('file')<div class="err">{{ $message }}</div>@enderror
    @error('files')<div class="err">{{ $message }}</div>@enderror
    {{-- خطأُ ملفٍ بعينه في الدفعة يُسمّى: «الملف الثالث أكبر من الحد» لا رسالةٌ عامة --}}
    @foreach ($errors->get('files.*') as $fkey => $fmsgs)
        @foreach ($fmsgs as $fmsg)<div class="err">{{ $fmsg }}</div>@endforeach
    @endforeach
</section>
