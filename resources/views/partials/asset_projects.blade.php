{{-- ═══════════ مشاريعُ الأصل (Project 360 · §20/§23/§67) ═══════════
     تخصيصاتُ هذا الأصلِ للمشاريع (تشغيليّةٌ لا عهدة): نشطٌ + تاريخ + تخصيصٌ/إنهاء.
     داخليٌّ حصراً (العميلُ لا يبلغ تفصيلَ الأصل). لغةٌ صريحة: «مخصّص للمشروع» لا «عهدة». --}}
@php
    use App\Support\Assets\AssetProjectService;
    $apSvc = new AssetProjectService();
    $apU = auth()->user();
    // 16.3 — القارئُ المحصورُ بشركاتٍ يرى تخصيصاتِ مشاريعِ شركاتِه (أو العالميّةَ بلا شركة) فقط
    $apActive = $apSvc->activeForAsset((string) $row->id, 100, $apU);
    $apHistory = $apSvc->historyForAsset((string) $row->id, 100, $apU);
    $apCanAssign = ! hub_is_client($apU) && \App\Support\Access\CompanyAuthority::byRole($apU, 'assets', 'e') && hub_can($apU, 'projects', 'v')
        && (\App\Support\Platform\Modules\FieldMask::hidden('assets', 'status')   // محجوبةٌ لا تُقرأ من غياب الزرّ: الخادمُ يردّ عند الحفظ
            || ! in_array(\App\Support\Assets\Custody::canonicalStatus($row->status), AssetProjectService::INELIGIBLE_STATUSES, true));

    $apCandidates = [];
    if ($apCanAssign) {
        $apActiveIds = $apActive->pluck('project_id')->map('strval')->all();
        $apRows = hub_scope(\App\Models\Project::query(), 'projects')
            ->when($row->company_id !== null, fn ($q) => $q->where(fn ($w) =>
                $w->where('company_id', $row->company_id)->orWhereNull('company_id')))
            ->whereNotIn('id', $apActiveIds ?: ['-'])
            ->orderByDesc('updated_at')->limit(200)->get(['id', 'name', 'status', 'client_id', 'audience']);
        $apNoSt = \App\Support\Platform\Modules\FieldMask::hidden('projects', 'status'); $apNoCl = \App\Support\Platform\Modules\FieldMask::hidden('projects', 'clientId');
        foreach ($apRows as $pr) {
            $ext = ($pr->client_id !== null || $pr->audience === 'client');
            $apCandidates[(string) $pr->id] = ['name' => $pr->name,
                'sub' => $apNoCl ? '' : trim(($apNoSt ? '' : ($pr->status ?: '')) . ($ext ? ' · 👥 مشروع عميل' : ' · 🔒 داخليّ'))];
        }
    }
@endphp

<section class="wq-box"><h4>مشاريعُ الأصل <small>{{ $apActive->count() }} نشط، تخصيصٌ لا عهدة</small></h4>
    @if ($apActive->isNotEmpty())
    <ul class="wq-ppl">@foreach ($apActive as $ap)<li><a href="{{ route('m.show', ['projects', $ap->project_id]) }}">{{ \Illuminate\Support\Str::limit($ap->project?->name ?? $ap->project_id, 40) }}</a><small>{{ $ap->purpose ?: '—' }}، مُذ <bdi class="mono">{{ optional($ap->assigned_at)->format('Y-m-d') }}</bdi></small>
        @if ($apCanAssign)<div class="wq-fa"><form method="POST" action="{{ route('assetproject.end', $ap->id) }}" data-confirm="إنهاءُ تخصيصِ الأصلِ لهذا المشروع؟">@csrf<button>إنهاء</button></form></div>@endif</li>@endforeach</ul>
    @else<p class="wq-nil">هذا الأصلُ غيرُ مخصَّصٍ لأيِّ مشروع</p>@endif
    @if ($apCanAssign && count($apCandidates))
        <details class="wq-more"><summary>＋ تخصيصُ الأصلِ لمشروع</summary>
            <form method="POST" action="{{ route('assets.projects.assign', $row->id) }}">
                @csrf
                @include('partials.participant_picker', [
                    'candidates' => $apCandidates,
                    'field'      => 'projects[]',
                    'pickerId'   => 'asset-projects',
                    'label'      => 'اختر مشاريعَ لتخصيصِ الأصلِ لها',
                    'emptyHint'  => 'لا مشاريعَ متاحةً ضمنَ النطاق.',
                ])
                <label class="wq-why">الغرض (اختياريّ)
                <input class="inp" name="purpose" maxlength="120" placeholder="مثال: خادمُ مشروع · جهازُ اختبار"></label>
                <button class="btn p" type="submit">تخصيصُ الأصل</button>
            </form>
        </details>
    @endif
    {{-- تاريخُ التخصيص (§67) — عمليٌّ لا عهدة: مُذ ومتى وانتهى --}}
    @php $apEnded = $apHistory->filter(fn ($h) => $h->ended_at !== null); @endphp
    @if ($apEnded->isNotEmpty())
        <details class="wq-more"><summary>تاريخُ التخصيصات {{ $apEnded->count() }}</summary>
            <ol class="wq-way">@foreach ($apEnded as $h)<li><b>{{ \Illuminate\Support\Str::limit($h->project?->name ?? $h->project_id, 36) }}</b><small class="mono">{{ optional($h->assigned_at)->format('Y-m-d') }} – {{ optional($h->ended_at)->format('Y-m-d') }}</small></li>@endforeach</ol></details>
    @endif
</section>
