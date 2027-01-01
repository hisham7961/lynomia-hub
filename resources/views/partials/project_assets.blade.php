@use('App\Support\Platform\Modules\FieldMask')
{{-- ═══════════ أصولُ المشروع (Project 360 · §19/§22/§23/§63/§67) ═══════════
     الأصولُ **المخصَّصةُ** للمشروع (تخصيصٌ تشغيليّ لا عهدة): نشطٌ + تاريخ + تخصيصٌ/إنهاء.
     داخليٌّ حصراً (يُدرَج داخل @unless($isCli)) — لا يرى العميلُ أصولاً ولا عدَّها (§12/§70).
     لغةٌ صريحة: «مخصّص للمشروع» لا «عهدة»/«حائز» (§23). --}}
@php
    use App\Support\Assets\AssetProjectService;
    $paSvc = new AssetProjectService();
    $paU = auth()->user();
    // 16.3 — القارئُ المحصورُ بشركاتٍ يرى تخصيصاتِ أصولِ شركاتِه (أو العالميّةَ بلا شركة) فقط
    $paActive = $paSvc->activeForProject((string) $row->id, 200, $paU);
    $paCanAssign = ! hub_is_client($paU) && \App\Support\Access\CompanyAuthority::byRole($paU, 'assets', 'e') && hub_can($paU, 'projects', 'v');
    $paCo = ($full ?? $row)->company_id;   // حدُّ الاختيار لا يُطبَع: فيبقى ولو حُجبت شركةُ المشروع
    $paNo = fn (string $k) => FieldMask::hidden('assets', $k);
    FieldMask::rows('assets', $paActive->pluck('asset')->filter());

    // مرشّحو التخصيص — أصولٌ ضمنَ النطاق، بشركةٍ متوافقة، غيرُ مخصَّصةٍ نشطاً لهذا المشروع،
    // وليست في حالةٍ نهائيّة. استعلامٌ واحدٌ محدود (§43 — لا N+1).
    $paCandidates = [];
    if ($paCanAssign) {
        $paAssignedIds = $paActive->pluck('asset_id')->map('strval')->all();
        $paRows = hub_scope(\App\Models\Asset::query(), 'assets')
            ->when($paCo !== null, fn ($q) => $q->where(fn ($w) =>
                $w->where('company_id', $paCo)->orWhereNull('company_id')))
            ->whereNotIn('id', $paAssignedIds ?: ['-'])
            ->whereNotIn('status', AssetProjectService::INELIGIBLE_STATUSES)
            ->orderBy('name')->limit(200)->get(['id', 'name', 'code', 'type', 'status', 'holder_id']);
        FieldMask::rows('assets', $paRows);
        $paHolderNames = $paRows->pluck('holder_id')->filter()->unique()->isNotEmpty()
            ? hub_ref_labels('users', $paRows->pluck('holder_id')->filter()->unique()->values()->all()) : [];
        foreach ($paRows as $pc) {
            $sub = trim(($pc->code ? $pc->code . ' · ' : '') . ($pc->type ?: '')
                . ($pc->holder_id && isset($paHolderNames[$pc->holder_id]) ? ' · بيد ' . $paHolderNames[$pc->holder_id] : ''));
            $paCandidates[(string) $pc->id] = ['name' => FieldMask::title('assets', $pc) ?: $pc->code, 'sub' => $sub];
        }
    }
@endphp

<section class="wq-box"><h4>أصولُ المشروع <small>{{ $paActive->count() }} مخصّص، تخصيصٌ تشغيليّ لا عهدة</small></h4>
    @if ($paActive->isNotEmpty())
    <ul class="wq-tagw">@foreach ($paActive as $pa)<li><a class="wq-tagb" href="{{ route('m.show', ['assets', $pa->asset_id]) }}"><bdi class="mono">{{ $paNo('code') ? 'الكود محجوب' : $pa->asset?->code }}</bdi><b>{{ \Illuminate\Support\Str::limit($pa->asset ? FieldMask::title('assets', $pa->asset) : $pa->asset_id, 40) }}</b></a>
        <p>{{ $paNo('type') ? 'النوع محجوب' : ($pa->asset?->type ?: '—') }}، {{ $paNo('status') ? 'الحالة محجوبة' : ($pa->asset?->status ?: '—') }}@if ($pa->purpose)، {{ $pa->purpose }}@endif، مُذ <bdi class="mono">{{ optional($pa->assigned_at)->format('Y-m-d') }}</bdi></p>
        @if ($paCanAssign)<div class="wq-fa"><form method="POST" action="{{ route('assetproject.end', $pa->id) }}" data-confirm="إنهاءُ تخصيصِ هذا الأصلِ للمشروع؟ (لا يمسّ العهدةَ ولا المحطّة)">@csrf<button>إنهاء</button></form></div>@endif</li>@endforeach</ul>
    @else<p class="wq-nil">لا توجد أصولٌ مخصّصةٌ لهذا المشروع</p>@endif
    @if ($paCanAssign)
        <details class="wq-more"><summary>＋ تخصيصُ أصلٍ للمشروع</summary>
            <form method="POST" action="{{ route('projects.assets.assign', $row->id) }}">
                @csrf
                @include('partials.participant_picker', [
                    'candidates' => $paCandidates,
                    'field'      => 'assets[]',
                    'pickerId'   => 'proj-assets',
                    'label'      => 'اختر أصولاً لتخصيصها (تشغيليّاً — لا عهدة)',
                    'emptyHint'  => 'لا أصولَ متاحةً للتخصيصِ ضمنَ نطاقِ المشروع.',
                ])
                <label class="wq-why">الغرض (اختياريّ)
                <input class="inp" name="purpose" maxlength="120" placeholder="مثال: خادمُ مشروع · جهازُ اختبار · وحدةُ عرض"></label>
                <button class="btn p" type="submit">تخصيصُ الأصول</button>
            </form>
        </details>
    @endif
</section>
