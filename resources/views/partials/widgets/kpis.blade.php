{{-- ودجة: مؤشرات KPI المخصصة. $data = مخرجات hub_kpis() --}}
@if (! empty($data))
    @php $canEdit = hub_monitor(); $kNum = fn ($k, $v) => \App\Support\Insights\KpiCentre::figure($v, (bool) $k['money'], $k['unit']); @endphp
    <div class="cards">
        @foreach ($data as $k)
            {{-- من يملك الباني يصل من البطاقة إلى تعديلها مباشرةً، وغيره لا يُرسَل إلى ٤٠٣ --}}
            <{{ $canEdit ? 'a' : 'div' }} class="stat"
                @if ($canEdit) href="{{ route('kpis.index') }}?edit={{ $k['id'] }}#kpiform" @endif
                title="مؤشر مخصص — {{ $k['explain'] ?? 'من باني KPI' }}{{ $canEdit ? ' — اضغط للتعديل' : '' }}">
                <span class="ico">📈</span>
                <b class="{{ $k['tone'] === 'bad' ? 'txt-bad' : '' }}">
                    {{ $k['value'] === null ? '—' : $kNum($k, $k['value']) }}{{ $k['unit'] ? ' ' . $k['unit'] : '' }}
                </b>
                <span>{{ $k['name'] }}@if ($k['target'] !== null && $k['tone']) · <span class="bdg {{ $k['tone'] }}" style="font-size:9px">هدف {{ $kNum($k, $k['target']) }}</span>@endif @if ($k['why'] !== null)<small>{{ $k['why'] }}</small>@endif</span>
            </{{ $canEdit ? 'a' : 'div' }}>
        @endforeach
    </div>
@endif
