@extends('layouts.app')
@section('title', 'تخصيص أودو — ' . $row->name)
@section('content')
<div class="hero">
    <div>
        <h2>🧩 تخصيص أودو — {{ $row->name }}</h2>
        <div class="sub">
            خادمُ المشروع، ثم قنواتُ بيعه الموصولةُ به — وأرقامُها تظهر في بطاقة المشروع
        </div>
    </div>
    <div class="spacer"></div>
    <a class="btn ghost sm" href="{{ route('m.show', ['projects', $row->id]) }}">↪ صفحة المشروع</a>
</div>

@if ($err)<div class="ferr" style="margin-bottom:10px">⚠️ {{ $err }}</div>@endif

<div class="tc-plug">
    {{-- ═ الخادم ═ --}}
    <section class="src {{ $cli->error() ? 't-bad' : 't-ok' }}">
        <h3>خادم أودو</h3>
        <b>{{ $cli->label() }}</b>
        @if ($cli->error())<span class="tc-lamp">{{ $cli->error() }}</span>@endif
        @if (hub_is_owner())
            <form method="POST" action="{{ route('odoo.project.conn', $row->id) }}" class="crow">
                @csrf
                <select class="inp" name="conn" aria-label="خادم أودو">
                    @foreach ($conns as $c)
                        <option value="{{ $c['id'] }}" @selected($cli->id() === $c['id'])>{{ $c['name'] }}{{ $c['ready'] ? '' : ' — ناقص البيانات' }}</option>
                    @endforeach
                </select>
                <button class="btn sm">تعيين</button>
            </form>
            <div class="sub" style="margin-top:6px">تغييرُ الخادم يغيّر كلَّ أرقام أودو في هذا المشروع — البطاقة والقنوات معاً.</div>
        @else
            <div class="sub" style="margin-top:6px">اختيارُ الخادم قرارُ مالك — تديرُ القنوات وحدها.</div>
        @endif
    </section>

    {{-- ═ القنوات الحالية ═ --}}
    <section class="ends" id="chans">
        <h3>قنوات البيع المعرّفة <small>{{ count($channels) }}</small></h3>
        @if (! $channels)
            <div class="sub">لا قنوات بعد — أضِف من الجدول أدناه: اختر المميِّز ثم اضغط «إضافة» بجانب فريقك أو دفترك.</div>
        @else
            <ul>
                @foreach ($channels as $c)
                    <li><i aria-hidden="true">{{ $c['icon'] ?? '🛒' }}</i><span><b>{{ $c['label'] }}</b>
                            <small>{{ ['team' => 'فريق بيع', 'journal' => 'دفتر', 'tag' => 'وسم', 'website' => 'موقع'][$c['mode']] ?? $c['mode'] }}
                                · {{ $c['ref_name'] ?: '#' . $c['ref_id'] }}</small></span>
                            <form method="POST" action="{{ route('odoo.project.channel.del', $row->id) }}" class="inline"
                                  data-confirm="حذف قناة «{{ $c['label'] }}»؟">
                                @csrf<input type="hidden" name="key" value="{{ $c['key'] }}">
                                <button class="btn ghost xs danger" aria-label="حذف" title="حذف">🗑</button>
                            </form>
                    </li>
                @endforeach
            </ul>
            <form method="POST" action="{{ route('odoo.project.refresh', $row->id) }}" style="margin-top:8px">@csrf
                <button class="btn ghost xs">🔄 تحديث الأرقام الآن</button></form>
        @endif
    </section>
</div>

{{-- ═ اكتشاف المميِّزات حيّاً من أودو ═ --}}
<section class="tc-plain">
    <h3>أضِف قناةً — ما الذي يفرّق قنواتك في أودو؟</h3>
    <div class="tc-rooms">
        @foreach (['team' => '👥 فرق البيع', 'journal' => '📒 الدفاتر', 'tag' => '🏷️ الوسوم', 'website' => '🌐 المواقع'] as $mk => $ml)
            <a href="{{ route('odoo.project', $row->id) }}?mode={{ $mk }}#add" @if ($mode === $mk) aria-current="true" @endif><b>{{ $ml }}</b></a>
        @endforeach
    </div>
    <div class="sub" id="add" style="margin-bottom:8px">
        @if ($mode === 'team')<b>فريق البيع</b> الأنسبُ حين لكل منصةٍ فريقُ مبيعاتٍ في أودو (وهو ما تفعله موصلات المنصات غالباً) — تُحصى <b>أوامر البيع المؤكدة</b>.
        @elseif ($mode === 'journal')<b>الدفتر</b> الأنسبُ حين لكل منصةٍ دفترُ فواتيرَ مستقل — تُحصى <b>فواتير العملاء المرحّلة</b> لا الأوامر.
        @elseif ($mode === 'tag')<b>الوسم</b> الأنسبُ حين تُوسم أوامرُ كل منصةٍ بوسمها — تُحصى <b>أوامر البيع المؤكدة</b>.
        @else<b>الموقع</b> الأنسبُ مع Odoo Websites: لكل متجرٍ موقعُه — تُحصى <b>أوامر البيع المؤكدة</b>.@endif
    </div>

    @if ($options)
        <ul class="tc-sock">
            @foreach ($options as $o)
                <li><div><b>{{ $o['name'] }}</b><small class="mono ltr">#{{ $o['id'] }}@if (! empty($o['code'])) · {{ $o['code'] }}@endif</small></div>
                    <form method="POST" action="{{ route('odoo.project.channel.add', $row->id) }}">
                        @csrf
                        <input type="hidden" name="mode" value="{{ $mode }}">
                        <input type="hidden" name="ref_id" value="{{ $o['id'] }}">
                        <input type="hidden" name="ref_name" value="{{ $o['name'] }}">
                        <input class="inp" name="label" list="chpresets" required maxlength="60" aria-label="اسم القناة عندك لـ{{ $o['name'] }}" placeholder="اسم القناة عندك" value="">
                        <input class="inp ic" name="icon" maxlength="8" aria-label="أيقونة القناة" placeholder="🛒">
                        <button class="btn p xs">إضافة</button>
                    </form></li>
            @endforeach
        </ul>
        <datalist id="chpresets">
            <option value="ترنديول"><option value="أمازون"><option value="نون"><option value="المتجر الإلكتروني">
        </datalist>
    @elseif (! $err)
        <div class="sub">لا نتائج لهذا المميِّز في خادمك — جرّب مميِّزاً آخر من الأزرار أعلاه.</div>
    @endif
</section>
@endsection
