{{-- صنفُ منافس: سعرُه الآن، وما يقابله عندنا، وتاريخُه، وما يُفعل به. يتوقع $r و$post و$company و$mayWrite و$mayPrice و$mayTask و$linking (الصنفُ الذي يُربط الآن) و$options --}}
@php
    use App\Support\Insights\Strategy\Market\RivalBook;
    $mine = old('item') === $r['id']; $now = $r['price']; $b = $r['beside'];
    $was = fn (string $do) => fn (string $f, $d = null) => $mine && old('do') === $do ? old($f) : $d;
    $open = fn (string $do) => $mine && old('do') === $do;
@endphp
<section class="sl-why" id="i-{{ $r['id'] }}"><header><h3>{{ $r['name'] }}</h3><b>@if ($now)<bdi>{{ RivalBook::money($now['money']) }}</bdi> {{ $r['period_label'] }}@else{{ $r['hidden'] ? 'السعر محجوب' : 'بلا سعر' }}@endif</b></header>
    <p class="sub">{{ ($of = implode('، ', array_filter([$r['size'], $r['country'], $r['state'] === 'gone' ? 'لم يعد معروضاً منذ ' . $r['state_on'] : null]))) === '' ? '' : $of . '.' }}@if ($now) {{ $now['kind_label'] }}، رآه {{ $now['by'] }} في <bdi>{{ $now['seen_on'] }}</bdi>، <a href="{{ $now['url'] }}" rel="noopener noreferrer nofollow" target="_blank">الرابط</a>.@endif
        @if ($r['moved']) كان <bdi>{{ RivalBook::money($r['moved']['was']) }}</bdi> في <bdi>{{ $r['moved']['was_on'] }}</bdi>.@endif @if ($now && $now['not_now']) <b>{{ $now['not_now'] }}.</b>@endif</p>
    @if ($r['ours'])<dl class="sl-counts"><div><dt>عندنا @if (isset($r['ours']['link']))<a href="{{ $r['ours']['link'] }}">{{ $r['ours']['name'] }}</a><small>ربطه {{ $r['ours']['by'] ?? 'حسابٌ حُذف' }} في <bdi>{{ $r['ours']['on'] }}</bdi>{{ $r['ours']['note'] ? '. ' . $r['ours']['note'] : '' }}</small>@endif</dt><dd>@if ($r['ours']['price'] ?? null)<bdi>{{ RivalBook::money($r['ours']['price']) }}</bdi>@endif</dd></div>
        <div><dt>الفرق<small>@foreach ($b['ok'] ? $b['notes'] : $b['why'] as $w){{ $w }}. @endforeach</small></dt><dd>{{ $b['ok'] ? RivalBook::say((string) $b['percent']) : 'لا يُقارن' }}</dd></div></dl>
    @elseif ($r['state'] === 'shown')<p class="wq-nil">لم يُربط بما نبيعه، فلا يدخل المقارنة.</p>@endif

    @include('market._ahead')

    @if (count($r['history']) > 1 || ($r['history'] && $mayPrice))<details class="sl-table"><summary>تاريخ أسعاره ({{ count($r['history']) }})</summary><ul class="wq-acted">@foreach ($r['history'] as $h)
        <li><span>@if ($h['withdrawn'] !== null)<s><bdi>{{ RivalBook::money($h['money']) }}</bdi></s> سُحب: {{ $h['withdrawn'] }}@else<bdi>{{ RivalBook::money($h['money']) }}</bdi>، {{ $h['kind_label'] }}@endif @if ($h['note'])<small>{{ $h['note'] }}</small>@endif</span>
            <small><bdi>{{ $h['seen_on'] }}</bdi>، {{ $h['by'] }}، <a href="{{ $h['url'] }}" rel="noopener noreferrer nofollow" target="_blank">الرابط</a></small>
            @if ($mayPrice && $h['withdrawn'] === null)<details class="wq-more"><summary>كُتب خطأً</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="withdraw"><input type="hidden" name="item" value="{{ $r['id'] }}"><input type="hidden" name="price" value="{{ $h['id'] }}">
                <label>ما الخطأ فيه؟<input class="inp" name="why" maxlength="300" required></label><button class="btn">اسحب السعر</button></form></details>@endif</li>@endforeach</ul></details>@endif

    @if ($mayWrite)<div class="wq-do">
        @if ($mayPrice)<details class="wq-more" @if ($open('price')) open @endif><summary>سجّل سعراً</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="price"><input type="hidden" name="item" value="{{ $r['id'] }}">
            @include('market._price_fields', ['was' => $was('price'), 'need' => true, 'url' => $now['url'] ?? $r['url']])@include('market._more_fields', ['was' => $was('price'), 'i' => null, 'box' => 'wq-invite', 'parts' => ['price']])<button class="btn p">احفظ السعر</button></form></details>@endif
        @if ($linking !== $r['id'])<a class="btn ghost wq-more" href="{{ route('market.rival', ['id' => $r['rival_id'], 'company' => $company, 'link' => $r['id']]) }}#i-{{ $r['id'] }}">{{ $r['ours'] ? 'غيّر الربط' : 'اربطه بما نبيعه' }}</a>
        @else<details class="wq-more" open><summary>{{ $r['ours'] ? 'غيّر الربط' : 'اربطه بما نبيعه' }}</summary>
            @if ($options)<form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="link"><input type="hidden" name="item" value="{{ $r['id'] }}"><input type="hidden" name="seen" value="{{ $r['print'] }}">@php $l = $was('link'); @endphp
                <label>أيُّ صنفٍ لنا يقابله؟<select class="inp" name="ours" required><option value="">اختر</option>@foreach ($options as $k => $n)<option value="{{ $k }}" @selected($l('ours', $r['ours']['key'] ?? '') === $k)>{{ $n }}</option>@endforeach</select></label>
                <label>كميتنا<input class="inp mono" name="our_qty" inputmode="decimal" value="{{ $l('our_qty', $r['ours']['our_qty'] ?? '') }}" placeholder="50"></label>
                <label>كميتهم<input class="inp mono" name="their_qty" inputmode="decimal" value="{{ $l('their_qty', $r['ours']['their_qty'] ?? '') }}" placeholder="100"></label>
                <label>الوحدة<input class="inp" name="unit" maxlength="30" value="{{ $l('unit', $r['ours']['unit'] ?? '') }}" placeholder="مل"></label>
                <label class="wide">لماذا هما متقابلان؟<input class="inp" name="link_note" maxlength="300" value="{{ $l('link_note', $r['ours']['note'] ?? '') }}"></label>
                <p class="wq-nil wide">اترك الكميتين فارغتين إن كانت العبوتان متساويتين.</p><button class="btn p">احفظ الربط</button></form>
            @else<p class="wq-nil">لا خدمةَ ولا منتجَ لهذه الشركة يظهر لحسابك.</p>@endif
            @if ($r['ours'])<form method="POST" action="{{ $post }}" class="wq-do">@csrf<input type="hidden" name="do" value="unlink"><input type="hidden" name="item" value="{{ $r['id'] }}"><button class="btn ghost sm">فكّ الربط</button></form>@endif</details>@endif
        <details class="wq-more" @if ($open('edit')) open @endif><summary>عدّل الصنف</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="edit"><input type="hidden" name="item" value="{{ $r['id'] }}">
            @include('market._item_fields', ['i' => $r, 'was' => $was('edit')])@include('market._more_fields', ['was' => $was('edit'), 'i' => $r, 'box' => 'wq-invite', 'parts' => ['item']])<button class="btn p">احفظ الصنف</button></form>
            <div class="wq-do">@foreach ($r['state'] === 'shown' ? ['gone' => 'لم يعد معروضاً عندهم', 'dropped' => 'أوقف متابعته'] : ['shown' => 'عاد معروضاً', 'dropped' => 'أوقف متابعته'] as $k => $n)<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="state"><input type="hidden" name="item" value="{{ $r['id'] }}"><input type="hidden" name="state" value="{{ $k }}"><button class="btn ghost sm" @if ($k === 'dropped') data-confirm="إيقاف متابعة «{{ $r['name'] }}»؟ يختفي من هنا ويبقى تاريخُه محفوظاً." @endif>{{ $n }}</button></form>@endforeach</div></details>
        @if ($now || $r['url'])<a class="btn ghost wq-more" href="{{ route('market.pages', ['company' => $company, 'url' => $now['url'] ?? $r['url'], 'name' => 'سعر ' . $r['name'], 'rival' => $r['rival_id']]) }}#add">راقب صفحتَه</a>@endif
        @if ($mayTask && ($now['not_now'] ?? null))<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="task"><input type="hidden" name="item" value="{{ $r['id'] }}"><button class="btn wq-more">افتح مهمة</button></form>@endif
    </div>@endif
</section>
