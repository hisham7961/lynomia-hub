{{-- شهادة إتمام التوقيع (v2.122) — من سجل الأدلة append-only بسلسلة تجزئته الجارية.
     تُعرض داخلياً (esign.cert) وللموقّع عبر رابطه المفتوح (sign.cert، $client) --}}
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>شهادة إتمام — {{ $req->title }}</title>
@include('partials.standalone_head')
<style>@media print{:root,html[data-theme="dark"]{--tx:#111;--cd:#fff;--bg:#fff;--ln:#ccc;color-scheme:light}.noprint{display:none!important}body{background:#fff!important;color:#111!important}.card{box-shadow:none!important;border:0!important}}</style>
</head>
<body class="pagedoc">
<div class="wq-a4">
    <div class="noprint wq-tools">
        @unless ($client ?? false)<a class="btn ghost sm" href="{{ route('esign.index') }}">→ رجوع</a>@endunless
        <button class="btn sm" data-print>طباعة / حفظ PDF</button>
    </div>
    <article class="wq-sheet a4">
        <header><div><small>شهادة إتمام التوقيع الإلكتروني</small><h1>{{ $req->title }}</h1>
                <p>رمز التحقق <b class="mono ltr">{{ $req->verify_code }}</b>
                    @if ($req->contract_id && ($c = \App\Models\Contract::find($req->contract_id)))، العقد <b class="mono ltr">{{ $c->doc_no }}</b>@endif</p></div>
            @if ($qr)<div><span class="wq-qrb">{!! $qr !!}</span><small>امسح للتحقق</small></div>@endif</header>

        <table class="mini">
            <tr><td>اكتمل التوقيع في</td><td class="mono">{{ $req->signed_at?->format('Y-m-d H:i:s') }}</td></tr>
            <tr><td>نمط التوقيع</td><td>{{ $req->mode ?: 'مفرد' }} — {{ $signers->where('role', 'موقّع')->count() }} موقّع</td></tr>
            <tr><td>بصمة الوثيقة SHA-256</td><td class="mono ltr" data-hash>{{ $req->doc_hash }}</td></tr>
            <tr><td>رأس سلسلة الأدلة المجمّد</td><td class="mono ltr" data-hash>{{ $req->evidence_hash ?: $head }}</td></tr>
            {{-- **الحكمُ لا الرقمُ وحدَه**: طباعةُ المُجمَّد كانت تحجب المحسوب،
                 فعبثٌ بحدثٍ ماضٍ يبقى غيرَ مرئيّ على الوثيقة التي تدّعي إثباته --}}
            @if ($verdict['checked'] ?? false)
                <tr><td>فحصُ السلسلة</td><td>
                    @if ($verdict['ok'])
                        <b class="ok">✅ السلسلة سليمة</b> — أُعيد حسابُها الآن فطابقت الرأسَ المجمّد
                        @if ($verdict['legacy'] ?? false)<span class="sub"> (بترتيبِ الأحداث المعتمد وقتَ التجميد)</span>@endif
                    @else
                        <b class="late">⛔ السلسلة مكسورة</b> — إعادةُ الحساب لا تطابق الرأسَ المجمّد:
                        عُدِّل أو حُذف حدثٌ في سجل الأدلة بعد الاكتمال
                        <div class="mono ltr" data-hash>المحسوب الآن: {{ $verdict['head'] }}</div>
                    @endif
                </td></tr>
            @endif
        </table>

        <h3>الأطراف</h3>
        <div class="tblwrap"><table class="tbl">
            <thead><tr><th>الاسم</th><th>الدور</th><th>الحالة</th><th>وقّع في</th><th>IP</th></tr></thead>
            <tbody>
            @foreach ($signers as $s)
                <tr>
                    {{-- الأثرُ الحسّاس (هوية/IP) للمالك داخلياً فقط — نسخةُ العميل
                         تحمل الاسمَ والوقت لا آثارَ غيره، بنفس سياسة doc.blade.php (v2.323) --}}
                    <td><b>{{ $s->name }}</b>@if ($s->id_no && ! ($client ?? false))<div class="sub mono ltr" data-hash>{{ $s->id_no }}</div>@endif</td>
                    <td>{{ $s->role }}</td>
                    <td><span class="bdg {{ $s->status === 'وُقّع' ? 'ok' : ($s->status === 'رُفض' ? 'bad' : 'wn') }}">{{ $s->status }}</span></td>
                    <td class="mono sub">{{ $s->signed_at?->format('Y-m-d H:i:s') ?: '—' }}</td>
                    <td class="mono ltr sub">{{ ($client ?? false) ? '—' : ($s->ip ?: '—') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>

        <h3>سجل الأدلة الكامل</h3>
        <ol class="wq-chain">
            @foreach ($chain as $row)
                <li><b>{{ \App\Support\Documents\Evidence::label($row['e']->event) }}</b><time class="mono">{{ $row['e']->created_at }}</time>@unless ($client ?? false)<span class="mono ltr" title="IP">{{ $row['e']->ip ?: '—' }}</span>@endunless<code class="ltr" title="حلقة السلسلة">{{ substr($row['hash'], 0, 16) }}…</code></li>
            @endforeach
        </ol>

        <div class="wq-nil">
            كل حلقةٍ تُجزّأ فوق سابقتها وفوق بصمة الوثيقة (SHA-256) — أي عبثٍ بحدثٍ ماضٍ يكسر كل ما بعده.
            رأس السلسلة أعلاه جُمّد لحظة اكتمال التوقيع؛ الأحداث اللاحقة (كالتنزيلات) تمدّ السلسلة ولا تمسّ ما جُمّد.
            <br>للتحقق من أصالة الوثيقة: <span class="mono ltr">{{ route('sign.verify') }}</span> — الرمز <b class="mono ltr">{{ $req->verify_code }}</b>
        </div>
    </article>
</div>
</body>
</html>
