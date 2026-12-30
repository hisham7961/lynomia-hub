{{-- (WP-4.5) مفاتيحُ API تذاكرَ — يتوقع: $rows (مُرقَّماً ومُصنَّفاً بحقلَي status/full).
     **لا قيمةَ رمزٍ ولا بصمتَه هنا أبداً** — المتحكّمُ لا يقرأ token_hash أصلاً.
     الحالةُ من التصنيف الواحد ApiTokens::STATUSES، والأفعالُ إبطالٌ فقط (ق٧). --}}
@include('security.parts.sortbar', ['cols' => ['name' => 'المفتاح', 'created' => 'سُكّ', 'expires' => 'ينتهي', 'used' => 'آخر استعمال'], 'default' => 'created'])
<ul class="se-tix">
    @forelse ($rows as $tok)
        @php [$tokLabel, $tokTone] = \App\Support\Security\ApiTokens::STATUSES[$tok->status] ?? [$tok->status, 'g']; @endphp
        <li class="{{ $tokTone }} {{ $tok->revoked_at ? 'off' : '' }}">
            <header><b>{{ $tok->name }}</b><span class="bdg {{ $tokTone }}">{{ $tokLabel }}</span></header>
            <p>لـ{{ $tok->uname ?? 'مستخدم محذوف' }}@if ($tok->privileged)، <b title="صاحبُه مالكٌ أو حاملُ رايةٍ خطرة">مميَّز</b>@endif،
                @if ($tok->owner2fa)<span title="صاحبُه فعّل المصادقة الثنائية">ثنائيّتُه مفعّلة</span>@else<b title="يتوقّف لو أُشترطت الثنائيّة على مفاتيح API">بلا ثنائيّة</b>@endif</p>
            <p class="se-scp">@if ($tok->full)<b title="null أو * = كلُّ صلاحيات صاحبه">كامل الصلاحيات</b>@else<bdi class="mono ltr">{{ \Illuminate\Support\Str::limit($tok->scopes, 60) }}</bdi>@endif
                @if ($tok->allowed_ips)<span title="محصورٌ بعناوين شبكةٍ محددة">، مقيَّد العناوين</span>@endif</p>
            <dl><div><dt>سُكّ</dt><dd title="{{ $tok->created_at }}">{{ \Illuminate\Support\Carbon::parse($tok->created_at)->diffForHumans() }}</dd></div>
                <div><dt>آخر استعمال</dt><dd>{{ $tok->last_used_at ? \Illuminate\Support\Carbon::parse($tok->last_used_at)->diffForHumans() : 'لم يُستعمل قط' }}@if ($tok->last_ip)<bdi class="mono ltr">{{ $tok->last_ip }}</bdi>@endif</dd></div>
                <div><dt>{{ $tok->revoked_at ? 'أُبطل' : 'ينتهي' }}</dt><dd>{{ $tok->revoked_at ? \Illuminate\Support\Carbon::parse($tok->revoked_at)->diffForHumans() : ($tok->expires_at ? \Illuminate\Support\Carbon::parse($tok->expires_at)->diffForHumans() : 'لا ينتهي') }}</dd></div></dl>
            @unless ($tok->revoked_at)
                <form method="POST" action="{{ route('security.token.revoke', $tok->id) }}"
                      data-confirm="إبطال «{{ $tok->name }}»؟ يُرفض فوراً على سطح API ولا رجعة — صاحبُه يسكّ بديلاً من ملفه.">
                    @csrf<button class="btn ghost xs dn">أبطِل</button>
                </form>
            @endunless
        </li>
    @empty
        <li class="se-none">@include('partials.empty', ['text' => 'لا مفاتيح API بعد — تُسكّ من الملف الشخصي لكل مستخدم'])</li>
    @endforelse
</ul>
