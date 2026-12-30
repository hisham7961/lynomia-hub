@if ($x->status())<span class="fx-st {{ 'h-' . $x->hue() }}"><i aria-hidden="true"></i>{{ $x->status() }}</span>@endif
@if ($r = $ruled[$x->row->id] ?? null)<span class="bdg {{ $r['tone'] }}" title="{{ $r['why'] }}">{{ $r['label'] }}</span>@endif
@if ($module === 'fin' && ($od = \App\Models\FinDocument::overdueDays($x->row)) !== null)<span class="bdg bad" title="تجاوز تاريخ الاستحقاق ولم يُسدَّد">⏰ متأخرة فعلاً ({{ $od }} يوماً)</span>@endif
