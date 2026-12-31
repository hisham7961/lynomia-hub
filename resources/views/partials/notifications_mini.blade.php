@if ($items->isEmpty())
    <div class="palitem sub" style="justify-content:center;padding:16px">لا تنبيهات بعد 🎉</div>
@else
    @php $once = \App\Support\Collaboration\NotificationLink::together($items); @endphp
    @foreach ($items as $n)
        {{-- عبر notifications.go: فتحُ الإشعار يُقرّئه فتصدق الشارة بلا «تحديد الكل» --}}
        @php $url = ($n->module && $n->record_id && hub_mod($n->module)) ? route('notifications.go', $n->id) : null; @endphp
        {{-- بلا وجهة = ليس رابطاً (كما في مركز الإشعارات) — لا `javascript:void` تحجبه السياسةُ الصارمة --}}
        <{{ $url ? 'a' : 'div' }} class="palitem" @if($url) href="{{ hub_safe_url($url) }}" @endif style="{{ $n->read ? 'opacity:.62' : '' }}">
            @unless ($n->read)<span style="width:7px;height:7px;border-radius:50%;background:var(--p);flex-shrink:0"></span>@endunless
            <span style="flex:1;font-size:12.5px;line-height:1.5">{{ hub_notification_text(auth()->user(), $n, $once) }}<span class="sub" style="display:block;font-size:10.5px">{{ $n->created_at?->diffForHumans() }}</span></span>
        </{{ $url ? 'a' : 'div' }}>
    @endforeach
    <button class="palitem sub" type="button" style="width:100%;border:0;background:none;cursor:pointer;border-top:1px dashed var(--ln);justify-content:center"
            {{-- **الرمزُ في الترويسة** (v2.338): الزرُّ خارج أيّ نموذج (يُحقن في
                 `#bellbox` وهو div عارٍ)، وhtmx لا يجمع `_token` إلا من نموذجٍ
                 حاوٍ — فكلُّ ضغطةٍ كانت تُردّ ٤١٩ قبل بلوغ المتحكّم، ويعرض
                 app.js «تعذّر تحميل المحتوى» فيبدو عطلَ شبكة. والـ٤١٩ مستثناةٌ
                 من مركز الأخطاء فلا أثرَ لها هناك أيضاً: عطلٌ صامتٌ تامّ. --}}
            hx-headers='{"X-CSRF-TOKEN": "{{ csrf_token() }}"}'
            hx-post="{{ route('notifications.readall') }}" hx-target="#bellbox" hx-swap="innerHTML">✓ تحديد الكل كمقروء</button>
@endif
<a class="palitem sub" href="{{ route('notifications.index') }}" style="justify-content:center;border-top:1px solid var(--ln)">مركز الإشعارات ←</a>
<span id="bellbadge" hx-swap-oob="true">@php $nc = \App\Models\HubNotification::where('user_id', auth()->id())->where('read', false)->count(); @endphp@if($nc)<span class="nbdg">{{ $nc }}</span>@endif</span>
