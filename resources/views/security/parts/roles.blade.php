<section class="se-sec">
    <header><h3>الأدوار ومن يحملها</h3><a class="btn ghost sm" href="{{ route('roles.index') }}">إدارة الأدوار ←</a></header>
    <ol class="se-mini">
        @foreach ($roles as $r)
            <li><b>{{ $r->name }}</b>@if ($r->is_owner) <em>مالك — صلاحية مطلقة</em>@endif
                <span>{{ $r->users }} مستخدم · {{ $r->is_owner ? 'كل الوحدات' : $r->mods . ' وحدة' }}{{ $r->scope === 'proj' ? ' · محدود بمشاريعه' : '' }}{{ count($r->flags) ? ' · أعلام: ' . implode('، ', $r->flags) : '' }}</span></li>
        @endforeach
    </ol>
</section>
