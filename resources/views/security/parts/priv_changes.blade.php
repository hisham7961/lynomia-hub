{{-- (WP-4.3) صلاحياتٌ تغيّرت مؤخّراً — قيودُ التدقيق على roles/users في ٣٠ يوماً.
     يتوقع: $rows (مُرقَّماً من صفوف audits)، $emailMode. النصوصُ لغير المالك تمرّ
     بالطمس (critic #9) — فقيدُ تدقيقٍ قد يحمل بريداً أو عنواناً في اسمه. --}}
<ol class="se-log">
    @forelse ($rows as $pc)
        @php $pcMask = fn ($s) => $emailMode === '' ? (string) $s : \App\Support\Security\SecurityFindings::maskPII((string) $s); @endphp
        <li><time>{{ \Illuminate\Support\Carbon::parse($pc->created_at)->diffForHumans() }}</time>
            <span><b>{{ $pcMask($pc->action) }}</b> {{ $pcMask($pc->name) ?: '—' }}</span>
            <span>{{ $pc->module === 'roles' ? 'الأدوار' : 'المستخدمون' }}</span><span>{{ $pcMask($pc->actor) ?: 'النظام' }}</span></li>
    @empty
        <li class="se-calm">لا تغييرَ على الأدوار أو المستخدمين في آخر ٣٠ يوماً</li>
    @endforelse
</ol>
