{{-- «استخرج من المحضر» — يتوقع $row (الاجتماع). أسطر القرارات والملاحظات بمربعات اختيار --}}
@php
    $mnDec = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $row->decs)), fn ($s) => $s !== ''));
    $mnNotes = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $row->notes)), fn ($s) => $s !== ''));
    $mnCanD = hub_can(auth()->user(), 'decisions', 'a');
    $mnCanT = hub_can(auth()->user(), 'tasks', 'a');
    $mnBorn = \App\Models\Decision::whereNull('deleted_at')->where('meeting_id', $row->id)->count();
@endphp
@if (($mnDec || $mnNotes) && hub_can(auth()->user(), 'meetings', 'e') && ($mnCanD || $mnCanT))
    <section class="pe-minutes">
        <h3 class="cardtitle">📋 استخرج من المحضر
            @if ($mnBorn)<span class="bdg ok">{{ $mnBorn }} قرار مُستخرج</span>@endif
        </h3>
        <p class="sub">أشّر على ما يستحق متابعةً، فيصير سجلاً مربوطاً بهذا الاجتماع.</p>
        <form method="POST" action="{{ route('meetings.extract', $row->id) }}">
            @csrf
            <div class="cols">
            @if ($mnDec && $mnCanD)
                <div>
                    <h4>⚖️ من «القرارات»</h4>
                    @foreach ($mnDec as $line)
                        <label class="chk">
                            <input type="checkbox" name="decisions[]" value="{{ $line }}"> {{ $line }}
                        </label>
                    @endforeach
                </div>
            @endif
            @if ($mnNotes && $mnCanT)
                <div>
                    <h4>✅ من «الملاحظات» كمهام</h4>
                    @foreach ($mnNotes as $line)
                        <label class="chk">
                            <input type="checkbox" name="tasks[]" value="{{ $line }}"> {{ $line }}
                        </label>
                    @endforeach
                </div>
            @endif
            </div>
            <button class="btn">📋 أنشئ المحدد</button>
        </form>
    </section>
@endif
@include('ai.workforce._voices', ['module' => 'meetings'])
