{{-- مشروعُ المبادرة: يُربط، أو يُطلب فيعتمده آخر. يتوقع $l و$p و$projects و$linkable و$mayWrite و$budgets --}}
@php $at = $projects[$l['key']] ?? null; $post = route('strategy.act', $p->id); $on = $p->state === 'in_force'; @endphp
@php $linked = $at !== null && $at['state'] === 'linked'; $undo = $linked && $mayWrite && $p->state !== 'ended' && $l['record_id'] !== null; @endphp
@if (! $linked || $undo || isset($budgets[$l['key']]))
<div class="wq-do">
    @isset($budgets[$l['key']])<small>الميزانية المقترحة <bdi>{{ $budgets[$l['key']] }}</bdi></small>@endisset
    @if ($at !== null && $at['state'] === 'asked')
        <small>طُلب مشروعٌ لها، وينتظر الاعتماد.</small>
        @if ($at['may'])@if ($at['no'])<small>{{ $at['no'] }}</small>@else<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="project_yes"><input type="hidden" name="key" value="{{ $l['key'] }}"><button class="btn p sm" data-confirm="إنشاء مشروعٍ لهذه المبادرة؟">أنشئ المشروع</button></form>@endif
            <details class="wq-more"><summary>ارفضه</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="project_no"><input type="hidden" name="key" value="{{ $l['key'] }}"><label>لماذا؟<input class="inp" name="note" maxlength="1000" required></label><button class="btn">ارفض المشروع</button></form></details>@endif
    @elseif ($mayWrite && $p->state !== 'ended' && ! $linked)
        @if ($at !== null)<small>{{ ['refused' => 'رُفض مشروعُها: ' . $at['note'], 'unlinked' => 'فُكّ ربطُها بمشروعها: ' . $at['note']][$at['state']] ?? 'حُذف مشروعُها.' }}</small>@endif
        @if ($linkable)<details class="wq-more"><summary>اربطها بمشروع قائم</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="link"><input type="hidden" name="key" value="{{ $l['key'] }}">
            <label>المشروع<select class="inp" name="project_id" required><option value="">اختر</option>@foreach ($linkable as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></label><button class="btn p">اربط المشروع</button></form></details>@endif
        @if ($on && ($at === null || in_array($at['state'], ['refused', 'unlinked'], true)))<form method="POST" action="{{ $post }}">@csrf<input type="hidden" name="do" value="ask"><input type="hidden" name="key" value="{{ $l['key'] }}"><button class="btn sm">اطلب مشروعاً جديداً</button></form>@endif
    @endif
    @if ($undo)<details class="wq-more"><summary>ليس مشروعَها؟</summary><form method="POST" action="{{ $post }}" class="wq-invite">@csrf<input type="hidden" name="do" value="unlink"><input type="hidden" name="key" value="{{ $l['key'] }}"><label>لماذا نفكّ الربط؟<input class="inp" name="note" maxlength="1000" required></label><button class="btn">فُكّ الربط</button></form></details>@endif
</div>
@endif
