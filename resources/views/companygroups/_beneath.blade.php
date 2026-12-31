{{-- ما بُنيت عليه القوائم: ما بين الشركات، والقيودُ بأدلّتها، والأسعار. $c $names $owners $papers $lines --}}
@php use App\Support\Group\{Entries, Setups, Statement}; $left = collect($c['matches'])->reject(fn ($m) => \Brick\Math\BigDecimal::of($m['left'])->isZero()); @endphp
<h3 class="lw-h">ما بين الشركات</h3>
@if ($c['matches'])<div class="tblwrap sl-docs"><table class="tbl cg-t"><thead><tr><th scope="col">بين</th><th scope="col">في دفتر الأولى</th><th scope="col">في دفتر الثانية</th><th scope="col">استُبعد</th><th scope="col">لم يتطابق</th></tr></thead><tbody>
    @foreach ($c['matches'] as $m)<tr><th scope="row">{{ $names[$m['a']] }} ← {{ $names[$m['b']] }}<small class="sub cb-l">{{ $m['what'] === 'owed' ? 'رصيدٌ لها عند الأخرى' : 'إيرادٌ منها' }}</small></th>@foreach (['a_amount', 'b_amount', 'agreed'] as $k)<td><bdi dir="ltr">{{ Statement::money(ltrim($m[$k], '-')) }}</bdi></td>@endforeach<td>@if (\Brick\Math\BigDecimal::of($m['left'])->isZero())—@else<b><bdi dir="ltr">{{ Statement::money(ltrim($m['left'], '-')) }}</bdi></b>@endif</td></tr>@endforeach</tbody></table></div>
@if ($left->isNotEmpty())<p class="sl-note">ما لم يتطابق باقٍ في المجموع ولم يُستبعد.</p>@endif
@else<p class="wq-nil">لا تعاملَ بينها في دفاترها.</p>@endif
@if ($c['quiet'])<p class="sub">لم تُعرف جهةُ اتصالٍ لشركةٍ في دفتر أخرى: {{ collect($c['quiet'])->map(fn ($q) => $names[$q[1]] . ' في دفتر ' . $names[$q[0]])->implode('، ') }}. فإن كان بينهما تعاملٌ فهو في القوائم كأنه مع غريب.</p>@endif

@if ($owners && $c['entries'])<h3 class="lw-h">قيودُ المجموعة</h3>@foreach ($c['entries'] as $e)@include('companygroups._entry', ['e' => $e, 'title' => $papers[$e['document']] ?? null, 'labels' => $lines])@endforeach @endif

<h3 class="lw-h">الشركاتُ والأسعار</h3>
<div class="tblwrap sl-docs"><table class="tbl cg-t"><thead><tr><th scope="col">الشركة</th><th scope="col">دفاترُها</th><th scope="col">سعرُ آخر يوم</th><th scope="col">سعرُ الدخل</th><th scope="col">سعرُ حقوق الملكيّة</th>@if ($owners)<th scope="col">نصيبُ الأمّ</th>@endif</tr></thead><tbody>
    @foreach ($c['members'] as $m)<tr><th scope="row">{{ $names[$m['company']] }}</th><td>{{ $m['currency'] ?? '—' }}<small class="sub cb-l">{{ $m['closed'] ? 'مقفلةٌ حتى ' . $m['closed'] : 'لم تُقفل' }}</small></td>@foreach (['closing', 'flow', 'equity'] as $k)<td><bdi dir="ltr">{{ $m['rates'] === null ? '—' : ($m['currency'] === $c['currency'] ? '' : $m['rates'][$k]) }}</bdi></td>@endforeach @if ($owners)<td>@if ($m['percent'] === null)<span class="bdg wn">غير معروف</span>@else<bdi dir="ltr">{{ $m['percent'] }}%</bdi>@endif</td>@endif</tr>@endforeach</tbody></table></div>
<p class="sub">الأسعارُ المسجَّلة. الإيراداتُ والمصروفات: {{ Setups::FLOW[$c['setup']['flow_rate']] }}. وحقوقُ الملكيّة: {{ Setups::EQUITY[$c['setup']['equity_rate']] }}. {{ $c['setup']['basis'] }}</p>
