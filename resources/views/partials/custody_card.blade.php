@use('App\Support\Platform\Modules\FieldMask')
{{-- بطاقةُ العهدة — تتوقع $row (الأصل). هويّةٌ وحيازةٌ ومواصفاتٌ وتصاريح.
     كانت صفحةُ الأصل جدولَ حقولٍ كبقيّة الوحدات: تقول ما سُجّل ولا تُدير عهدة.
     هنا ما تحتاجه العهدةُ فعلاً في مكانٍ واحد: كودُها المطبوع، ومَن يحملها،
     ومواصفاتُها الداخلية، وتصاريحُ خروجها، وسجلُّ من حملها قبل. --}}
@php
    $cuCan   = hub_can(auth()->user(), 'assets', 'e');
    $cuHid   = fn (string $k) => FieldMask::hidden('assets', $k);
    $cuCat   = \App\Support\Assets\Custody::cat($row->type);
    $cuSpecT = \App\Support\Assets\Custody::specTemplate($row->type);
    $cuSpecs = (array) ($row->specs ?? []);
    $cuHist  = \App\Support\Assets\Custody::history($row->id, 12);
    $cuHolder = $row->holder_id ? (hub_ref_labels('users', [$row->holder_id])[$row->holder_id] ?? 'حسابٌ محذوف') : null;
    $cuOpen  = collect($cuHist)->where('status', 'ساري')->values();
    $cuQr    = \App\Support\Documents\Qr::svg(route('m.show', ['assets', $row->id]), 96);
    $cuToday = now()->toDateString();
@endphp

@php
    $cuStatus  = (string) ($row->status ?? '');
    $cuCanon   = \App\Support\Assets\Custody::canonicalStatus($cuStatus);
    // الحالاتُ المشروعةُ بعد الحالة الحالية فقط — لا قائمةٌ كاملةٌ تُغري بقفزةٍ ممنوعة
    $cuTargets = $cuCanon === null
        ? \App\Support\Assets\Custody::ENTRY_STATES
        : (\App\Support\Assets\Custody::TRANSITIONS[$cuCanon] ?? []);
    $cuStation = $row->station_id ? (hub_ref_labels('stations', [$row->station_id])[$row->station_id] ?? '—') : null;
@endphp

{{-- بطاقةٌ معلّقة: رمزُها وكودُها ومَن يحملها — الشيءُ نفسُه لا جدولٌ عنه --}}
<section class="wq-held {{ $cuHolder ? 'on' : '' }}">
    <div class="wq-qrb">{!! $cuQr ?: '' !!}</div>
    <div class="wq-heldb"><small>كود العهدة</small><b class="mono">{{ FieldMask::text('assets', 'code', $row->code ?: '—') }}</b>
        <p>{{ $cuHid('type') ? 'الصنف ' . FieldMask::TEXT : '' }}@unless ($cuHid('type'))<a href="{{ route('custody.category', $cuCat['code']) }}">{{ $cuCat['name'] }} <bdi class="mono">{{ $cuCat['code'] }}</bdi></a>@endunless{{ $row->serial ? '، ' : '' }}@if ($row->serial)<bdi class="mono">S/N {{ \Illuminate\Support\Str::limit($row->serial, 24) }}</bdi>@endif @if ($row->loc)، {{ \Illuminate\Support\Str::limit($row->loc, 30) }}@endif</p></div>
    <div class="wq-by"><small>الحيازة</small><strong>{{ $cuHid('holderId') ? 'الحائز ' . FieldMask::TEXT : ($cuHolder ? 'بيد ' . $cuHolder : 'في المخزن — بلا حائز') }}</strong><p>{{ $cuHid('status') ? 'الحالة ' . FieldMask::TEXT : ($cuStatus ?: 'غير مصنّف') }}@if ($cuStation)، {{ \Illuminate\Support\Str::limit($cuStation, 40) }}@endif</p></div>
    <div class="wq-fa">@unless ($cuHid('code'))<a href="{{ route('custody.label', $row->id) }}" target="_blank" rel="noopener">ملصق ٤٠×٣٠ مم</a>@endunless<a href="{{ route('custody.spec', $row->id) }}" target="_blank" rel="noopener">بطاقة A5</a><a href="{{ route('custody.catalog') }}">الكتالوج</a></div>
</section>

@if ($cuCan)
<section class="wq-acts" aria-label="حركة العهدة">
    <details name="cu-act" @if (! $cuHolder) open @endif><summary>تسليمُ العهدة لمستخدم</summary>
            <form method="POST" action="{{ route('custody.handover', $row->id) }}">
                @csrf
                <div class="fg">
                    <div class="fld">
                        <label for="cu-user">المستلم</label>
                        <select class="inp" id="cu-user" name="userId" required>
                            <option value=""></option>
                            @foreach (hub_ref_options('users', $row->holder_id) as $uid => $uname)
                                <option value="{{ $uid }}" @selected((string) $row->holder_id === (string) $uid)>{{ $uname }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="fld">
                        <label for="cu-at">تاريخ التسليم</label>
                        <input class="inp" id="cu-at" type="date" name="at" value="{{ $cuToday }}" required>
                    </div>
                    <div class="fld">
                        {{-- سياقُ التسليم: لأي مشروعٍ أُعطيت — يبقى في السجل بعد
                             انتقال الموظف، فيُعرف أن اللابتوب كان لعُهدة مشروع كذا --}}
                        <label for="cu-proj">لمشروع (اختياري)</label>
                        <select class="inp" id="cu-proj" name="projectId">
                            <option value=""></option>
                            @foreach (hub_ref_options_scoped('projects') as $cupid => $cupname)
                                <option value="{{ $cupid }}">{{ $cupname }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="fld fw">
                        <label for="cu-note">ملاحظة (اختياري)</label>
                        <input class="inp" id="cu-note" name="note" maxlength="500" placeholder="مثال: مع الشاحن والحقيبة">
                    </div>
                </div>
                <button class="btn p sm">تسجيل التسليم</button>
            </form>
        <p class="wq-nil">يُسجَّل في سجل الحيازة ويُشعَر المستلم، والإثباتُ الموقّع من بطاقة «استلام العهدة» بعد التسليم.</p></details>
    @if ($row->holder_id)
    <details name="cu-act"><summary>استردادُ العهدة للمخزن</summary>
                <form method="POST" action="{{ route('custody.recover', $row->id) }}"
                      data-confirm="استرداد العهدة من {{ $cuHolder }}؟ تعود «متاحة» بلا حائز.">
                    @csrf
                    <div class="fg">
                        <div class="fld">
                            <label for="cu-rat">تاريخ الاسترداد</label>
                            <input class="inp" id="cu-rat" type="date" name="at" value="{{ $cuToday }}" required>
                        </div>
                        <div class="fld">
                            <label for="cu-rnote">ملاحظة (اختياري)</label>
                            <input class="inp" id="cu-rnote" name="note" maxlength="500" placeholder="مثال: أُعيدت بحالة سليمة">
                        </div>
                    </div>
                    <button class="btn sm">تسجيل الاسترداد</button>
                </form></details>
    @endif
    {{-- الحالة والمقعد: قيمتان مقفلتان تُكتبان عبر Custody وحدَها (الطور F · WP-F.2 · C11) --}}
    <details name="cu-act"><summary>تغيير الحالة</summary>
            <form method="POST" action="{{ route('custody.status', $row->id) }}">
                @csrf
                @if ($cuHid('status'))
                    <div class="wq-nil">الحالة {{ FieldMask::TEXT }}، فلا تُغيَّر من هنا.</div>
                @elseif (! count($cuTargets))
                    <div class="wq-nil">حالةٌ نهائيّة «{{ $cuStatus }}» — لا انتقالَ بعدها.</div>
                @else
                    <div class="fg">
                        <div class="fld">
                            <label for="cu-status">الحالة الجديدة</label>
                            <select class="inp" id="cu-status" name="status" required>
                                <option value=""></option>
                                @foreach ($cuTargets as $st)
                                    <option value="{{ $st }}">{{ $st }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="fld">
                            <label for="cu-sat">التاريخ</label>
                            <input class="inp" id="cu-sat" type="date" name="at" value="{{ $cuToday }}" required>
                        </div>
                        <div class="fld fw">
                            <label for="cu-snote">ملاحظة (اختياري)</label>
                            <input class="inp" id="cu-snote" name="note" maxlength="500">
                        </div>
                    </div>
                    <button class="btn p sm">تحديث الحالة</button>
                @endif
            </form></details>
    @unless ($cuHid('stationId'))
    <details name="cu-act"><summary>المقعد (المحطة)</summary>
            <form method="POST" action="{{ route('custody.station', $row->id) }}">
                @csrf
                <div class="fg">
                    <div class="fld">
                        <label for="cu-station">المحطة</label>
                        <select class="inp" id="cu-station" name="station_id">
                            <option value="">— بلا محطة (إخلاء) —</option>
                            @foreach (hub_ref_options_scoped('stations') as $sid => $sname)
                                <option value="{{ $sid }}" @selected((string) $row->station_id === (string) $sid)>{{ $sname }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="fld">
                        <label for="cu-stat">التاريخ</label>
                        <input class="inp" id="cu-stat" type="date" name="at" value="{{ $cuToday }}" required>
                    </div>
                    <div class="fld fw">
                        <label for="cu-stnote">ملاحظة (اختياري)</label>
                        <input class="inp" id="cu-stnote" name="note" maxlength="500">
                    </div>
                </div>
                <button class="btn sm">تحديث المقعد</button>
            </form></details>
    @endunless
</section>
@else
<p class="wq-nil">تسجيلُ الحركة وتغييرُ الحالة والمقعد يتطلّب صلاحية تعديل الأصول.</p>
@endif

{{-- ── تصاريح النقل والخروج: أوراقُ عبورٍ عند البوّابة ── --}}
<section class="wq-box wq-pmt"><h4>تصاريح النقل والخروج @if ($cuOpen->count())<small>{{ $cuOpen->count() }} سارٍ</small>@endif</h4>
    @if ($cuOpen->count())
    <ul class="wq-tix">@foreach ($cuOpen as $op)
        <li class="{{ $op['late'] ? 'late' : '' }}"><div class="wq-stub"><b>{{ $op['action'] }}</b><a class="mono" href="{{ route('custody.permit.doc', [$row->id, $op['id']]) }}">{{ $op['permit'] }}</a></div>
            <div><strong>{{ $op['to'] ?: ($op['who'] ?? '—') }}</strong><small>@if ($op['due'])العودة <bdi class="mono">{{ $op['due'] }}</bdi>{{ $op['late'] ? '، متأخرة' : '' }}@else بلا موعد عودة @endif</small>
            <div class="wq-fa"><a href="{{ route('custody.permit.doc', [$row->id, $op['id']]) }}" target="_blank" rel="noopener">الورقة</a>
                @if ($cuCan)
                    <form method="POST" action="{{ route('custody.permit.return', [$row->id, $op['id']]) }}">@csrf<input type="hidden" name="at" value="{{ $cuToday }}"><button class="go">سجّل العودة</button></form>
                    <form method="POST" action="{{ route('custody.permit.cancel', [$row->id, $op['id']]) }}" data-confirm="إلغاء التصريح {{ $op['permit'] }}؟ يبقى في السجل أثراً.">@csrf<button>إلغاء</button></form>
                @endif</div></div></li>
    @endforeach</ul>
    @else<p class="wq-nil">لا تصريحَ ساريَ الآن.</p>@endif
    @if ($cuCan)
        <details class="wq-more"><summary>＋ إصدار تصريح</summary>
        <form method="POST" action="{{ route('custody.permit', $row->id) }}">
            @csrf
            <div class="fg">
                <div class="fld">
                    <label for="pm-kind">نوع التصريح</label>
                    <select class="inp" id="pm-kind" name="kind" required>
                        @foreach (\App\Support\Assets\Custody::PERMITS as $k)
                            <option value="{{ $k }}">{{ $k }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="fld">
                    <label for="pm-at">تاريخ الحركة</label>
                    <input class="inp" id="pm-at" type="date" name="at" value="{{ $cuToday }}" required>
                </div>
                <div class="fld">
                    <label for="pm-due">العودة المتوقّعة <span class="sub">(للخروج المؤقت)</span></label>
                    <input class="inp" id="pm-due" type="date" name="due">
                </div>
                <div class="fld">
                    <label for="pm-user">المنقول إليه <span class="sub">(للنقل)</span></label>
                    <select class="inp" id="pm-user" name="userId">
                        <option value=""></option>
                        @foreach (hub_ref_options('users') as $uid => $uname)
                            <option value="{{ $uid }}">{{ $uname }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="fld">
                    <label for="pm-to">الجهة / الموقع</label>
                    <input class="inp" id="pm-to" name="to" maxlength="300" placeholder="مثال: ورشة الصيانة — شركة الأفق">
                </div>
                <div class="fld fw">
                    <label for="pm-note">السبب</label>
                    <input class="inp" id="pm-note" name="note" maxlength="500" placeholder="مثال: إصلاح لوحة المفاتيح تحت الضمان">
                </div>
            </div>
            <button class="btn p sm">إصدار التصريح</button>
        </form>
        <dl class="wq-facts">@foreach (\App\Support\Assets\Custody::PERMIT_HINTS as $k => $why)<div><dt>{{ $k }}</dt><dd>{{ $why }}</dd></div>@endforeach</dl></details>
    @else<p class="wq-nil">إصدارُ التصاريح يتطلّب صلاحية تعديل الأصول.</p>@endif
</section>

<section class="wq-box"><h4>المواصفات الداخلية @unless ($cuHid('type'))<small>قالبُ صنف «{{ $cuCat['name'] }}»، تُطبَع في بطاقة A5</small>@endunless</h4>
    @if ($cuHid('type'))<p class="wq-nil">الصنف {{ FieldMask::TEXT }}، ومعه قالبُ مواصفاته.</p>
    @elseif (! count($cuSpecT))<p class="wq-nil">لا قالبَ مواصفاتٍ لهذا الصنف بعد.</p>
    @elseif ($cuCan)
        <form method="POST" action="{{ route('custody.specs', $row->id) }}">
            @csrf
            <div class="fg">
                @foreach ($cuSpecT as $sf)
                    <div class="fld">
                        <label for="sp-{{ $sf['key'] }}">{{ $sf['label'] }}</label>
                        <input class="inp" id="sp-{{ $sf['key'] }}" name="specs[{{ $sf['key'] }}]"
                               maxlength="200" value="{{ $cuSpecs[$sf['key']] ?? '' }}"
                               @if (! empty($sf['ltr'])) dir="ltr" @endif>
                    </div>
                @endforeach
            </div>
            <button class="btn p sm">حفظ المواصفات</button>
        </form>
    @else
        <dl class="wq-facts">@forelse (\App\Support\Assets\Custody::specRows($row) as $sr)<div><dt>{{ $sr['label'] }}</dt><dd @if ($sr['ltr']) dir="ltr" @endif>{{ $sr['val'] }}</dd></div>@empty<div><dt>لم تُسجَّل مواصفاتٌ بعد.</dt><dd>—</dd></div>@endforelse</dl>
    @endif
</section>

@if (count($cuHist))
<section class="wq-box"><h4>سجل الحيازة <small>من حملها ومتى</small></h4>
    <ol class="wq-way">@foreach ($cuHist as $h)
        <li class="{{ $h['late'] ? 'bad' : (in_array($h['action'], ['استرداد', 'خروج نهائي'], true) ? '' : 'done') }}"><b>{{ $h['action'] }}، {{ $h['who'] }}@if ($h['to']) إلى {{ $h['to'] }}@endif</b>
            <small><bdi class="mono">{{ $h['at'] }}</bdi>، سجّلها {{ $h['by'] }}@if ($h['permit'])، <a class="mono" href="{{ route('custody.permit.doc', [$row->id, $h['id']]) }}">{{ $h['permit'] }}</a>@if ($h['status'] && $h['status'] !== 'ساري') {{ $h['status'] }}@endif @endif</small>
            @if ($h['note'] ?? '')<small>{{ \Illuminate\Support\Str::limit($h['note'], 60) }}</small>@endif</li>
    @endforeach</ol></section>
@endif
