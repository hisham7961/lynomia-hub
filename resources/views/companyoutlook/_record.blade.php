{{-- في سجلّ الميزانية: موازنةُ المؤشّر تُقرأ من شاشتها، ولا تُقاس بمستندات Hub --}}
<div class="card"><h3>موازنةُ مؤشّر: {{ \App\Support\Metrics\Planning\Basis::label((string) $b->basis) }}</h3>
    <p class="sub">مبلغُها مجموعُ نسختها المعتمدة، والفعليُّ من أرقام أودو المستوردة لا من مستندات Hub. و«تنبيه عند %» لا يُقرأ هنا: موازنةُ المصروف وحدَها لها تنبيه، حين يُتوقع تجاوزُها. وإغلاقُها لا يُسكته: يقول التنبيهُ إنها أُغلقت ومن أغلقها.</p>
    @if (\App\Support\Insights\Planning\Outlook::opens(auth()->user(), $b))
    <a class="btn" href="{{ route('companyoutlook.budget', ['company' => $b->company_id, 'basis' => $b->basis, 'year' => $b->date_from->format('Y-m')]) }}">افتح الموازنة ونسخها</a>
    @else<p class="sub">شاشتُها غيرُ متاحةٍ لحسابك، أو أُوقفت لهذه الشركة.</p>@endif
</div>
