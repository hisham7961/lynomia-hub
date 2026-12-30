@use('App\Support\Platform\Modules\FieldMask')
{{-- محتوى ٣٦٠° مشترك بين «بوابتي» والملف الشامل — يتوقع: $emp $self $tasks $openTasks $leaves $attend $attMonth $log $assets $mustRead $may --}}
{{-- $may: كل قسمٍ خلف وحدته — الشاشة مقاسةٌ بصلاحية HR ولا تفتح بها وحداتٍ أخرى --}}
@php
    $days = fn ($d) => $d ? (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse(substr((string) $d, 0, 10))->startOfDay(), false) : null;
    $iq = $emp ? $days($emp->iqama_exp) : null;
    $pp = $emp ? $days($emp->pass_exp) : null;
    // قفل الحقل يسري على بطاقات البوابة كما على m.show (السطر 90): حقلٌ محجوبٌ
    // ('hide') على دور المُشاهِد لا يظهر هنا — لا لموظفٍ آخر ولا في «بوابتي».
    $fm = fn ($k) => hub_field_mode(auth()->user(), 'hr', $k) !== 'hide';
    // (WP-F.4) وضعُ التبويبات في الملفّ الشامل: العهدةُ لها تبويبُها المستقلّ فلا
    // تُكرَّر هنا. «بوابتي» غيرُ مبوَّبةٍ فتبقى العهدةُ ضمنَها كما كانت.
    $hr360 = $hr360 ?? false;
    // قيمةٌ محجوبةٌ في سطرٍ من قسم: تُقال، لا يُكتب موضعَها «بلا موعد» ولا شرطة
    $or = fn (string $m, $keys, $shown, string $what) => $no($m, $keys) ? $what . ' محجوب' : $shown;
@endphp

@if ($emp)
<div class="cards">
    @if ($fm('leaveBal'))<div class="stat"><span class="ico">🏖️</span><b>{{ $emp->leave_bal ?? '—' }}</b><span>رصيد الإجازات (يوم)</span></div>@endif
    @if ($may['tasks'])<div class="stat"><span class="ico">✅</span><b>{{ $hid['tasks'] ? 'محجوب' : number_format($openTasks) }}</b><span>مهام مفتوحة</span></div>@endif
    @if ($may['attend'])<div class="stat"><span class="ico">🕒</span><b>{{ $hid['attend'] ? 'محجوب' : $attMonth['days'] . ' يوم' . ($attMonth['hours'] === null ? '' : ' / ' . number_format($attMonth['hours'], 1) . ' س') }}</b><span>حضور هذا الشهر</span></div>@endif
    @if ($iq !== null && $fm('iqamaExp'))
        <div class="stat"><span class="ico">🪪</span><b class="{{ $iq < 30 ? 'txt-bad' : '' }}">{{ $iq < 0 ? 'منتهية!' : $iq . ' يوم' }}</b><span>انتهاء الإقامة</span></div>
    @endif
    @if ($pp !== null && $fm('passExp'))
        <div class="stat"><span class="ico">🛂</span><b class="{{ $pp < 90 ? 'txt-bad' : '' }}">{{ $pp < 0 ? 'منتهٍ!' : $pp . ' يوم' }}</b><span>انتهاء الجواز</span></div>
    @endif
    {{-- الراتب: حقلٌ يحرسه field-mode — يراه المالكُ ومن لم يُحجب عنه في «بوابتي»
         وفي الملفّ الشامل معاً (لا حجبٌ شاملٌ يزوّر العزل: الحجبُ صلاحيةٌ لا حذف). --}}
    @if ($emp->salary && $fm('salary'))
        <div class="stat"><span class="ico">💵</span><b>{{ number_format((float) $emp->salary, 0) }}</b><span>الراتب الأساسي</span></div>
    @endif
</div>
@endif

{{-- ما ينتظر التصرف — للملف الشامل وحده: «بوابتي» لها صندوقها الموحّد أعلاه --}}
@php $waitHid = ['approvals' => 'الموافقات', 'tickets' => 'التذاكر', 'meetings' => 'الاجتماعات', 'decisions' => 'القرارات'];
    $waitHid = $self ? [] : array_filter($waitHid, fn ($l, $m) => $hid[$m] && hub_can(auth()->user(), $m, 'v'), ARRAY_FILTER_USE_BOTH); @endphp
@if ($waitHid)<p class="sub">📥 ما ينتظر تصرفه محجوب عن دورك في: {{ implode('، ', $waitHid) }}.</p>@endif
@if (! $self && ($approvals->count() || $decisions->count() || $tickets->count() || $meetings->count()))
<h3 style="margin:14px 0 10px">📥 ينتظر تصرفه</h3>
<div class="kids">
    @if ($approvals->count())
    <div class="card kid">
        <h3>🔏 موافقات معلقة <span class="bdg wn">{{ $approvals->count() }}</span></h3>
        <table class="mini">
            @foreach ($approvals as $a)
                <tr>
                    <td>@if (hub_can(auth()->user(), 'approvals', 'v'))<a href="{{ route('m.show', ['approvals', $a->id]) }}">{{ \Illuminate\Support\Str::limit($or('approvals', 'title', $a->title, 'العنوان'), 32) }}</a>@else {{ \Illuminate\Support\Str::limit($or('approvals', 'title', $a->title, 'العنوان'), 32) }} @endif
                        <div class="sub">{{ $a->type }}{{ $no('approvals', 'amount') ? ' · المبلغ محجوب' : ($a->amount ? ' · ' . number_format((float) $a->amount, 0) . ' ' . $a->currency : '') }}{{ $a->due ? ' · قبل ' . substr($a->due, 0, 10) : '' }}</div></td>
                    <td class="acts">@if ($a->status)<span class="bdg {{ hub_tone($a->status) }}">{{ $a->status }}</span>@endif</td>
                </tr>
            @endforeach
        </table>
    </div>
    @endif

    @if ($tickets->count())
    <div class="card kid">
        <h3>🎫 تذاكر مفتوحة <span class="bdg wn">{{ $tickets->count() }}</span></h3>
        <table class="mini">
            @foreach ($tickets as $t)
                <tr>
                    <td>@if (hub_can(auth()->user(), 'tickets', 'v'))<a href="{{ route('m.show', ['tickets', $t->id]) }}">{{ \Illuminate\Support\Str::limit($or('tickets', 'subject', $t->subject, 'الموضوع'), 32) }}</a>@else {{ \Illuminate\Support\Str::limit($or('tickets', 'subject', $t->subject, 'الموضوع'), 32) }} @endif
                        <div class="sub">{{ $t->customer }}{{ $t->priority ? ' · ' . $t->priority : '' }}</div></td>
                    <td class="acts">@if ($t->status)<span class="bdg {{ hub_tone($t->status) }}">{{ $t->status }}</span>@endif</td>
                </tr>
            @endforeach
        </table>
    </div>
    @endif

    @if ($meetings->count())
    <div class="card kid">
        <h3>📅 اجتماعات قادمة</h3>
        <table class="mini">
            @foreach ($meetings as $mt)
                <tr>
                    <td>@if (hub_can(auth()->user(), 'meetings', 'v'))<a href="{{ route('m.show', ['meetings', $mt->id]) }}">{{ \Illuminate\Support\Str::limit($or('meetings', 'title', $mt->title, 'العنوان'), 32) }}</a>@else {{ \Illuminate\Support\Str::limit($or('meetings', 'title', $mt->title, 'العنوان'), 32) }} @endif
                        <div class="sub">{{ \Illuminate\Support\Carbon::parse($mt->dt)->translatedFormat('l j F · H:i') }}</div></td>
                    <td class="acts">@if ($mt->link)<a class="btn ghost xs" href="{{ hub_safe_url($mt->link) }}" target="_blank" rel="noopener">انضم</a>@endif</td>
                </tr>
            @endforeach
        </table>
    </div>
    @endif

    @if ($decisions->count())
    <div class="card kid">
        <h3>🧭 قرارات أنفّذها <span class="bdg wn">{{ $decisions->count() }}</span></h3>
        <table class="mini">
            @foreach ($decisions as $d)
                <tr>
                    <td>@if (hub_can(auth()->user(), 'decisions', 'v'))<a href="{{ route('m.show', ['decisions', $d->id]) }}">{{ \Illuminate\Support\Str::limit($or('decisions', 'title', $d->title, 'العنوان'), 32) }}</a>@else {{ \Illuminate\Support\Str::limit($or('decisions', 'title', $d->title, 'العنوان'), 32) }} @endif
                        @if ($d->due)<div class="sub">قبل {{ substr($d->due, 0, 10) }}</div>@endif</td>
                    <td class="acts"><span class="bdg {{ hub_tone($d->status) }}">{{ $d->status }}</span></td>
                </tr>
            @endforeach
        </table>
    </div>
    @endif
</div>
@endif

<h3 style="margin:14px 0 10px">🗂️ {{ $self ? 'ملفي وعملي' : 'ملفه وعمله' }}</h3>
<div class="kids">
    {{-- مهام صاحب البوابة تأتيه مرتّبةً في الصندوق الموحّد — فلا تُكرَّر هنا --}}
    @unless ($self)
    <div class="card kid">
        <h3>✅ مهامه المفتوحة
            @if (hub_can(auth()->user(), 'tasks', 'v'))<a class="btn ghost xs msauto" href="{{ route('m.index', 'tasks') }}">الكل ←</a>@endif
        </h3>
        <table class="mini">
            @if ($hid['tasks'])<tr><td class="sub">{{ FieldMask::TEXT }}</td></tr>@else
            @forelse ($tasks as $t)
                <tr>
                    <td>
                        @if (hub_can(auth()->user(), 'tasks', 'v'))<a href="{{ route('m.show', ['tasks', $t->id]) }}">{{ \Illuminate\Support\Str::limit($or('tasks', 'title', $t->title, 'العنوان'), 34) }}</a>
                        @else {{ \Illuminate\Support\Str::limit($or('tasks', 'title', $t->title, 'العنوان'), 34) }} @endif
                        <div class="sub">{{ $or('tasks', 'due', $t->due ? 'الاستحقاق: ' . substr($t->due, 0, 10) : 'بلا موعد', 'الموعد') }}{{ $t->priority ? ' · ' . $t->priority : '' }}</div>
                    </td>
                    <td class="acts">
                        @if ($t->status)<span class="bdg {{ hub_tone($t->status) }}">{{ $t->status }}</span>@endif
                        @if ($t->progress !== null)<div class="sub" style="text-align:center">{{ (int) $t->progress }}٪</div>@endif
                    </td>
                </tr>
            @empty
                <tr><td class="sub" style="padding:14px;text-align:center">لا مهام مفتوحة 🎉</td></tr>
            @endforelse
            @endif
        </table>
    </div>
    @endunless

    @if ($emp && $may['leaves'])
    <div class="card kid">
        <h3>🏖️ الإجازات والطلبات
            @if ($self && hub_can(auth()->user(), 'leaves', 'a'))
                <a class="btn ghost xs" style="float:left"
                   href="{{ route('m.create', ['leaves', 'empId' => $emp->id]) }}">＋ طلب إجازة</a>
            @endif
        </h3>
        <table class="mini">
            @if ($hid['leaves'])<tr><td class="sub">{{ FieldMask::TEXT }}</td></tr>@else
            @forelse ($leaves as $l)
                <tr>
                    <td>{{ $or('leaves', 'type', $l->type, 'النوع') }}<div class="sub">{{ $or('leaves', ['from', 'to'], substr((string) $l->date_from, 0, 10) . ' ← ' . substr((string) $l->date_to, 0, 10), 'التاريخ') }}{{ $no('leaves', 'days') || $no('leaves', ['from', 'to']) ? '' : ' (' . $l->days . ' يوم)' }}</div></td>
                    <td class="acts">@if ($no('leaves', 'status'))<span class="sub">الحالة محجوبة</span>@else<span class="bdg {{ hub_tone($l->status) }}">{{ $l->status }}</span>@endif</td>
                </tr>
            @empty
                <tr><td class="sub" style="padding:14px;text-align:center">لا طلبات بعد</td></tr>
            @endforelse
            @endif
        </table>
    </div>

    @endif

    @if ($emp && $may['attend'])
    <div class="card kid">
        <h3>🕒 آخر الحضور</h3>
        <table class="mini">
            @if ($hid['attend'])<tr><td class="sub">{{ FieldMask::TEXT }}</td></tr>@else
            @forelse ($attend as $a)
                <tr>
                    <td>{{ substr($a->date, 0, 10) }}<div class="sub">{{ $or('attend', 'in', $a->time_in ?? '—', 'الحضور') }} ← {{ $or('attend', 'out', $a->time_out ?? '—', 'الانصراف') }}</div></td>
                    <td class="acts">{{ $a->hours !== null ? number_format((float) $a->hours, 1) . ' س' : '' }}
                        @if ($a->status)<span class="bdg {{ hub_tone($a->status) }}">{{ $a->status }}</span>@endif</td>
                </tr>
            @empty
                <tr><td class="sub" style="padding:14px;text-align:center">لا تسجيلات حضور</td></tr>
            @endforelse
            @endif
        </table>
    </div>

    @endif

    @if ($emp && $may['hrlog'])
    <div class="card kid">
        <h3>📋 السجل الوظيفي <span class="sub">(تدريب · شهادات · ملاحظات)</span></h3>
        <table class="mini">
            @if ($hid['hrlog'])<tr><td class="sub">{{ FieldMask::TEXT }}</td></tr>@else
            @forelse ($log as $r)
                <tr>
                    <td>{{ \Illuminate\Support\Str::limit($or('hrlog', 'title', $r->title, 'العنوان'), 32) }}<div class="sub">{{ $r->kind }}{{ $r->date ? ' · ' . substr($r->date, 0, 10) : '' }}{{ $r->expiry ? ' · ينتهي ' . substr($r->expiry, 0, 10) : '' }}</div></td>
                    <td class="acts">@if ($r->status)<span class="bdg {{ hub_tone($r->status) }}">{{ $r->status }}</span>@endif</td>
                </tr>
            @empty
                <tr><td class="sub" style="padding:14px;text-align:center">السجل فارغ</td></tr>
            @endforelse
            @endif
        </table>
    </div>
    @endif

    {{-- عهدتي تُعرض لصاحبها دائماً (خدمةٌ ذاتيّة — الجولة 1 · F1)، ولغيره خلف صلاحيّة الأصول --}}
    @if (! $hr360 && ($may['assets'] || ($self ?? false)))
    <div class="card kid">
        <h3>💻 العهدة والأجهزة
            @if ($self ?? false)<a class="btn ghost xs msauto" href="{{ route('portal.custody') }}">عهدتي بالتفصيل ←</a>@endif
        </h3>
        <table class="mini">
            @forelse ($assets as $a)
                <tr>
                    <td>{{ $a->name }}<div class="sub">{{ $a->type }}{{ $a->tag ? ' · ' . $a->tag : '' }}</div></td>
                    <td class="acts">@if ($a->status)<span class="bdg {{ hub_tone($a->status) }}">{{ $a->status }}</span>@endif</td>
                </tr>
            @empty
                <tr><td class="sub" style="padding:14px;text-align:center">لا عهدة مسجلة</td></tr>
            @endforelse
        </table>
    </div>

    @endif

    @if ($self && $may['kb'] && $mustRead->count())
    <div class="card kid">
        <h3>📕 سياسات يجب قراءتها</h3>
        <table class="mini">
            @foreach ($mustRead as $k)
                <tr><td>
                    @if (hub_can(auth()->user(), 'kb', 'v'))<a href="{{ route('m.show', ['kb', $k->id]) }}">{{ $k->title }}</a>@else {{ $k->title }} @endif
                    @if ($k->cat)<div class="sub">{{ $k->cat }}</div>@endif
                </td></tr>
            @endforeach
        </table>
    </div>
    @endif
</div>
