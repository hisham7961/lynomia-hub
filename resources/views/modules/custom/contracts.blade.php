@use('App\Support\Platform\Modules\FieldMask')
{{-- مساحة عمل العقد (CLM م7) — التزاماتُه خطَّ مواعيد، وماليتُه، وعائلتُه من ملاحقَ وتجديدات.
     (الأطرافُ والموافقاتُ في عارض العقد `partials.esign_card`.) يتوقع $row (العقد) و$module --}}
@php
    $u = auth()->user();
    $wsSee = fn (string $m, string $k, $v) => FieldMask::text($m, $k, $v);
    $wsNoDue = FieldMask::hidden('obligations', 'due');
    $wsObs = \Illuminate\Support\Facades\Schema::hasTable('contract_obligations') && ! FieldMask::hidden('obligations', 'contractId')
        ? FieldMask::rows('obligations', hub_scope(\App\Models\ContractObligation::query(), 'obligations')->where('contract_id', $row->id)
            ->when(! $wsNoDue, fn ($q) => $q->orderBy('due'))->orderBy('created_at')->orderBy('id')->limit(50)->get())
        : collect();
    $wsChain = FieldMask::rows('contracts', \App\Models\Contract::where('parent_id', $row->id)->orderByDesc('created_at')->orderBy('id')->limit(20)->get());
    $wsParent = $row->parent_id ? FieldMask::rows('contracts', \App\Models\Contract::withTrashed()->find($row->parent_id)) : null;
    // تبويب المالية خلف صلاحية fin.v ونطاق المستخدم — رؤية العقد لا تمنح رؤية أرقامه المالية
    // والجمعُ هنا بمشروعِ العقد أو شركته: ما حُجب منهما في العقد أو في المستند لا يُسرَد به
    $wsBlind = (! $row->project_id && ! $row->company_id && ($full->project_id || $full->company_id))
        || FieldMask::hidden('fin', $row->project_id ? 'projectId' : 'companyId');
    $wsFin = (hub_can($u, 'fin', 'v') && ! $wsBlind && ($row->project_id || $row->company_id))
        ? FieldMask::rows('fin', hub_scope(\Illuminate\Support\Facades\DB::table('fin_documents')->whereNull('deleted_at'), 'fin')
            ->when($row->project_id,
                fn ($q) => $q->where('project_id', $row->project_id),
                fn ($q) => $q->where('company_id', $row->company_id))
            ->when(! FieldMask::hidden('fin', 'date'), fn ($q) => $q->orderByDesc('date'))->orderByDesc('created_at')->orderBy('id')->limit(10)->get())
        : collect();
    $wsUsers = \App\Models\User::whereIn('id', $wsObs->pluck('owner_id')->filter()->unique())->pluck('name', 'id');
    $cwNext = \App\Support\Insights\NextAction::for('contracts', $row);
@endphp
<section class="wq-ws" id="cworkspace" aria-label="مساحة عمل العقد">
    <header class="wq-h"><h3>مساحة عمل العقد</h3></header>
    @if (! empty($cwNext))
        <div class="wq-next"><p>الخطوة التالية: {{ $cwNext[0]['why'] }}</p><div>
            @foreach ($cwNext as $step)<a class="btn {{ $step['primary'] ? 'p' : 'ghost' }} sm" href="{{ $step['url'] }}" title="{{ $step['why'] }}">{{ $step['label'] }}</a>@endforeach
        </div></div>
    @endif

    {{-- العائلة: الأصلُ فوق، وهذا العقد، وما تفرّع عنه --}}
    <div class="wq-box"><h4>سلسلة العقد @if ($row->kind)<small>{{ $row->kind }}</small>@endif</h4>
        <ol class="wq-kin">
            @if ($wsParent)<li class="up"><a href="{{ route('m.show', ['contracts', $wsParent->id]) }}"><small>الأصل</small><b>{{ \Illuminate\Support\Str::limit($wsParent->title ?? $wsParent->doc_no, 50) }}</b><span class="mono ltr">{{ $wsParent->doc_no }}</span></a>@if ($wsParent->status)<span class="bdg {{ hub_tone($wsParent->status) }}">{{ $wsParent->status }}</span>@endif</li>@endif
            <li class="me"><span><small>هذا العقد</small><b>{{ \Illuminate\Support\Str::limit($row->title ?? $row->doc_no, 50) }}</b></span></li>
            @foreach ($wsChain as $ch)<li><a href="{{ route('m.show', ['contracts', $ch->id]) }}"><small>{{ $ch->kind ?: 'فرع' }}</small><b>{{ \Illuminate\Support\Str::limit($ch->title ?? $ch->doc_no, 50) }}</b><span class="mono ltr">{{ $ch->doc_no }}</span></a>@if ($ch->status)<span class="bdg {{ hub_tone($ch->status) }}">{{ $ch->status }}</span>@endif</li>@endforeach
        </ol>
        @if (! $wsParent && $wsChain->isEmpty())<p class="wq-nil">لا ملاحق ولا تجديدات لهذا العقد.</p>@endif
        @if (hub_can($u, 'contracts', 'a') && ! $row->trashed())
            <div class="wq-do">
                <form method="POST" action="{{ route('contract.amend', $row->id) }}">@csrf<button class="btn ghost sm">＋ ملحق تعديل</button></form>
                {{-- التجديدُ يكتب «قيد التجديد» على الأصل، فحارسُه صلاحيةُ التعديل (v2.322) — والزرُّ مثلُه --}}
                @if (hub_can($u, 'contracts', 'e'))<form method="POST" action="{{ route('contract.renew', $row->id) }}">@csrf<button class="btn ghost sm">بدء التجديد</button></form>@endif
            </div>
        @endif
    </div>

    <div class="wq-box"><h4>الالتزامات <small>{{ $wsObs->count() }}</small></h4>
        @if ($wsObs->isNotEmpty())
            <ol class="wq-due">
                @foreach ($wsObs as $o)
                    @php $dd = $o->due ? (int) now()->startOfDay()->diffInDays($o->due, false) : null; $dn = $o->status === 'مكتمل'; @endphp
                    <li class="{{ $dn ? 'done' : ($dd !== null && $dd < 0 ? 'late' : ($dd !== null && $dd <= 30 ? 'soon' : '')) }}">
                        <time>@if ($o->due)<b>{{ $o->due->format('m-d') }}</b><small>{{ $o->due->format('Y') }}</small>@else<b>—</b><small>{{ $wsNoDue ? 'الموعد ' . FieldMask::TEXT : 'بلا موعد' }}</small>@endif</time>
                        <span><a href="{{ route('m.show', ['obligations', $o->id]) }}">{{ $o->title }}</a><small>{{ $wsSee('obligations', 'status', $o->status ?: 'بلا حالة') }}@if ($wsUsers[$o->owner_id] ?? null)، {{ $wsUsers[$o->owner_id] }}@endif @if (! $dn && $dd !== null)، {{ $dd < 0 ? 'متأخرٌ ' . abs($dd) . ' يوماً' : ($dd === 0 ? 'اليوم' : 'بعد ' . $dd . ' يوماً') }}@endif</small></span>
                        @if (FieldMask::hidden('obligations', ['amount', 'currency']))<em>المبلغ {{ FieldMask::TEXT }}</em>@elseif ($o->amount)<em class="mono">{{ number_format($o->amount, 2) }} {{ $o->currency ?: '' }}</em>@endif
                    </li>
                @endforeach
            </ol>
        @else<p class="wq-nil">{{ FieldMask::hidden('obligations', 'contractId') ? 'التزامات العقد: ربطُها به ' . FieldMask::TEXT . '.' : 'لا التزامات متتبعة لهذا العقد.' }}</p>@endif
        @if (hub_can($u, 'obligations', 'a'))<div class="wq-do"><a class="btn ghost sm" href="{{ route('m.create', ['obligations', 'contractId' => $row->id]) }}">＋ التزام جديد</a></div>@endif
    </div>

    @if (hub_can($u, 'fin', 'v'))
        <div class="wq-box"><h4>المالية @unless ($wsBlind)<small>مستندات {{ $row->project_id ? 'مشروع' : 'شركة' }} هذا العقد</small>@endunless</h4>
            @if ($wsFin->isNotEmpty())
                <ul class="wq-slips">@foreach ($wsFin as $f)<li><a href="{{ route('m.show', ['fin', $f->id]) }}"><small>{{ $wsSee('fin', 'kind', $f->kind) }} <bdi class="mono">{{ $f->doc_no }}</bdi></small><b>@if (FieldMask::hidden('fin', ['total', 'currency'])){{ FieldMask::TEXT }}@else{{ number_format((float) $f->total, 2) }} <small>{{ $f->currency }}</small>@endif</b><small>{{ $wsSee('fin', 'state', $f->state) }}، {{ $wsSee('fin', 'date', $f->date) }}</small></a></li>@endforeach</ul>
            @elseif ($wsBlind)<p class="wq-nil">مستندات هذا العقد: ربطُها بمشروعه وشركته {{ FieldMask::TEXT }}.</p>
            @else<p class="wq-nil">لا مستندات مالية على {{ $row->project_id ? 'مشروع' : ($row->company_id ? 'شركة' : 'نطاق') }} هذا العقد — لا توجد بيانات مقارنة.</p>@endif
        </div>
    @endif
</section>
@include('compliance._contract')
@include('terms._contract')
@include('law.advisers._on', ['a' => $row->trashed() ? null : \App\Support\Law\Advisers\AdviserPage::on(auth()->user(), 'contracts', (string) $row->id)])
