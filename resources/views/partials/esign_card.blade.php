{{-- عارضُ العقد: الورقةُ في الوسط (نصُّ طلب التوقيع أو ملفٌّ مرفق)، وبجانبها طريقُها: مراحلُ الموافقة ثم الإرسال فالفتح
     فالتوقيع، والموقّعون واحداً واحداً، وقرارُ المرحلة لمن يملكه. ما لا يملك القارئُ فتحَه لا يُعرض نصُّه. --}}
@php
    $sreqs = \App\Models\SignRequest::where('contract_id', $row->id)->orderByDesc('created_at')->get();
    // النصُّ لمن يفتح الوثيقةَ من بابها نفسِه: عزلُ مركز التوقيع
    $dvOpen = $sreqs->isEmpty() ? collect() : collect(app(\App\Http\Controllers\Web\EsignController::class)->filterVisible($sreqs))->pluck('id')->flip();
    $signersByReq = $sreqs->count()
        ? \App\Models\ContractSigner::whereIn('request_id', $sreqs->pluck('id'))->orderBy('order')->get()->groupBy('request_id')
        : collect();
    $dvSteps = $sreqs->count() && \Illuminate\Support\Facades\Schema::hasTable('contract_approval_steps')
        ? \App\Models\ContractApprovalStep::where('contract_id', $row->id)->orderBy('stage')->get() : collect();
    $dvNames = \App\Models\User::whereIn('id', $dvSteps->pluck('approver_id')->merge($dvSteps->pluck('decided_by'))->filter()->unique())->pluck('name', 'id');
    $dvFiles = \App\Support\Documents\DocumentPolicy::filterListable(auth()->user(), $attachments ?? collect())
        ->filter(fn ($a) => $a->mime === 'application/pdf' || str_starts_with((string) $a->mime, 'image/') && $a->mime !== 'image/svg+xml')->take(6)->values();
    // يُفتح على ما ينتظر أحداً، ثم على الأحدث
    $dvFirst = $sreqs->first(fn ($q) => str_starts_with((string) $q->status, 'بانتظار') && ! $q->cancelled_at) ?? $sreqs->first();
    $dvKey = $dvFirst ? 's' . $dvFirst->id : ($dvFiles->count() ? 'f' . $dvFiles[0]->id : null);
    $dvTone = fn ($s) => $s === 'وُقّع' || $s === 'موافق' ? 'ok' : (in_array($s, ['رُفض', 'ملغى', 'ملغي', 'مرفوض'], true) ? 'bad' : 'wn');
@endphp
<section class="wq-view" aria-labelledby="wq-view-h">
    <header class="wq-h"><h3 id="wq-view-h">التوقيع الإلكتروني ومراحله</h3>
        @if (hub_can(auth()->user(), 'contracts', 'a'))<a class="btn p sm" href="{{ route('esign.index', ['contract' => $row->id]) }}">＋ طلب توقيع</a>@endif
    </header>
    @if ($sreqs->count() + $dvFiles->count() > 1)
        <div class="wq-docs" role="tablist" aria-label="وثائق العقد" data-wq-tabs>
            @foreach ($sreqs as $q)<button type="button" role="tab" id="wqt-s{{ $q->id }}" aria-controls="wqd-s{{ $q->id }}" aria-selected="{{ $dvKey === 's' . $q->id ? 'true' : 'false' }}"><i class="{{ $dvTone($q->status) }}" aria-hidden="true"></i><span>{{ \Illuminate\Support\Str::limit($q->title, 28) }}<small>{{ $q->status }}</small></span></button>@endforeach
            @foreach ($dvFiles as $a)<button type="button" role="tab" id="wqt-f{{ $a->id }}" aria-controls="wqd-f{{ $a->id }}" aria-selected="{{ $dvKey === 'f' . $a->id ? 'true' : 'false' }}"><i aria-hidden="true"></i><span>{{ \Illuminate\Support\Str::limit($a->original_name, 28) }}<small>ملفٌّ مرفق</small></span></button>@endforeach
        </div>
    @endif

    @foreach ($sreqs as $q)
        @php
            $signers = $signersByReq[$q->id] ?? collect(); $dead = $q->cancelled_at || in_array($q->status, ['رُفض', 'ملغى', 'ملغي'], true);
            $way = [['أُنشئ', true, $q->created_at?->format('Y-m-d')]];
            foreach ($dvSteps->where('request_id', $q->id) as $st) {
                $way[] = ['مرحلة ' . $st->stage . ': ' . ($st->label ?: $st->kind), (bool) $st->decided_at,
                    $st->decided_at ? $st->status . '، ' . ($dvNames[$st->decided_by] ?? '') . ' ' . $st->decided_at->format('Y-m-d H:i') : 'بانتظار ' . ($dvNames[$st->approver_id] ?? 'الموافِق'),
                    $st->status === 'مرفوض', $st->note, $st];
            }
            $way[] = ['أُرسل', (bool) $q->sent_at || in_array($q->status, ['بانتظار التوقيع', 'وُقّع'], true), $q->sent_at?->format('Y-m-d H:i')];
            $way[] = ['فُتح', (bool) $q->opened_at, $q->opened_at ? $q->opened_at->format('Y-m-d H:i') . '، ' . $q->opens . ' مرة' : null];
            $way[] = [$dead ? ($q->status === 'رُفض' ? 'رُفض' : 'أُلغي') : 'وُقّع', $q->status === 'وُقّع' || $dead, $q->signed_at?->format('Y-m-d H:i') ?? $q->declined_reason, $dead];
            $nowAt = collect($way)->search(fn ($w) => ! $w[1]);
        @endphp
        <div class="wq-desk" id="wqd-s{{ $q->id }}" role="tabpanel" aria-labelledby="{{ $sreqs->count() + $dvFiles->count() > 1 ? 'wqt-s' . $q->id : 'wq-view-h' }}" @if ($dvKey !== 's' . $q->id) hidden @endif>
            <article class="wq-sheet" @if (isset($dvOpen[$q->id])) tabindex="0" @endif aria-label="{{ $q->title }}">
                <header><b>{{ $q->title }}</b><span class="mono ltr">{{ $q->verify_code }}</span></header>
                @if (isset($dvOpen[$q->id]))<div class="wq-body">{{ $q->body }}</div>
                @else<div class="wq-shut">نصُّ هذه الوثيقة ليس ضمن ما تراه.</div>@endif
                @if ($q->status === 'وُقّع')<span class="apstamp ok">موقّع</span>@endif
            </article>
            <div class="wq-side">
                <ol class="wq-way">
                    @foreach ($way as $i => $w)
                        <li class="{{ $w[1] ? (($w[3] ?? false) ? 'bad' : 'done') : ($i === $nowAt && ! $dead ? 'now' : '') }}"><b>{{ $w[0] }}</b>@if ($w[2] ?? null)<small>{{ $w[2] }}</small>@endif
                            @if ($w[4] ?? null)<small>«{{ $w[4] }}»</small>@endif
                            @if (($w[5] ?? null) && ! $w[1] && $q->status === 'بانتظار الموافقة' && $i === $nowAt && \App\Support\Documents\ContractApprovals::canDecide(auth()->user(), $w[5]))
                                <form method="POST" action="{{ route('esign.approve', $q->id) }}" class="wq-judge">@csrf
                                    <input class="inp" name="note" maxlength="400" aria-label="ملاحظة أو سبب الرفض" placeholder="ملاحظة / سبب الرفض">
                                    <button class="btn p sm">اعتماد</button>
                                    <button class="btn dn sm" formaction="{{ route('esign.reject', $q->id) }}">رفض</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ol>
                <h4>الأطراف والتواقيع</h4>
                <ul class="wq-sign">
                    @forelse ($signers as $s)
                        <li class="{{ $dvTone($s->status ?: 'بانتظار') }}"><i aria-hidden="true">{{ $s->status === 'وُقّع' ? '✓' : mb_substr($s->name ?: '؟', 0, 1) }}</i><span><b>{{ $s->name ?: '—' }}</b><small>{{ $s->order }}. {{ $s->role }}، {{ $s->status ?: 'بانتظار' }}@if ($s->signed_at) <bdi class="mono">{{ $s->signed_at->format('Y-m-d H:i') }}</bdi>@endif</small></span></li>
                    @empty
                        <li class="{{ $dvTone($q->status) }}"><i aria-hidden="true">{{ $q->signer_name ? mb_substr($q->signer_name, 0, 1) : '؟' }}</i><span><b>{{ $q->signer_name ?: 'موقّع واحد' }}</b><small>{{ $q->signer_name ? $q->status : 'يفتح الرابطَ بكلمة سر' }}</small></span></li>
                    @endforelse
                </ul>
                <div class="wq-do"><a class="btn sm" href="{{ route('esign.doc', $q->id) }}">الوثيقة كاملة</a>@if ($q->status === 'وُقّع')<a class="btn ghost sm" href="{{ route('esign.cert', $q->id) }}">الشهادة</a>@endif</div>
                @if ($q->status === 'وُقّع' && ! empty($q->verify_code))
                    @php $qr = \App\Support\Documents\Qr::svg(route('sign.verify') . '?code=' . $q->verify_code, 84); @endphp
                    <div class="wq-qr">@if ($qr)<span>{!! $qr !!}</span>@endif<p>رمز التحقق <b class="mono ltr">{{ $q->verify_code }}</b><br><a href="{{ route('sign.verify') }}">صفحة التحقّق</a></p></div>
                @endif
            </div>
        </div>
    @endforeach
    @foreach ($dvFiles as $a)
        <div class="wq-desk" id="wqd-f{{ $a->id }}" role="tabpanel" aria-labelledby="{{ $sreqs->count() + $dvFiles->count() > 1 ? 'wqt-f' . $a->id : 'wq-view-h' }}" @if ($dvKey !== 'f' . $a->id) hidden @endif>
            @if ($a->mime === 'application/pdf')<iframe class="wq-frame" src="{{ route('att.view', $a->id) }}" title="{{ $a->original_name }}" loading="lazy"></iframe>
            @else<img class="wq-frame img" src="{{ route('att.view', $a->id) }}" alt="{{ $a->original_name }}" loading="lazy">@endif
            <div class="wq-side"><b class="wq-fn">{{ $a->original_name }}</b><small>{{ hub_bytes($a->size) }}، {{ optional($a->created_at)->format('Y-m-d') }}</small>
                <div class="wq-do"><a class="btn sm" href="{{ route('att.view', $a->id) }}" target="_blank" rel="noopener">افتح في تبويب</a><a class="btn ghost sm" href="{{ route('att.dl', $a->id) }}">تنزيل</a></div></div>
        </div>
    @endforeach
    @if (! $dvKey)
        <div class="wq-desk"><div class="wq-sheet blank"><span></span><span></span><span></span><p>لا وثيقةَ على هذا العقد بعد.<br>أرفق ملفَّه من المرفقات، أو اطلب توقيعه فتظهر ورقتُه ومراحلُها هنا.</p></div><div class="wq-side"><h4>الأطراف والتواقيع</h4><small>لا موقّعين بعد</small></div></div>
    @endif
</section>
@once<script @cspNonce defer src="{{ asset('js/pages-papers.js') }}?v={{ config('hub.version') }}"></script>@endonce
