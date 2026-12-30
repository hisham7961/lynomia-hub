<?php

namespace App\Support\Insights\Strategy;

use App\Models\Decision;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/PlanReviewing.php
 *
 * المراجعةُ تحفظ سطورَ الخطة كما هي في يومها، ومعها لماذا تأخر ما تأخر. ولا تُعاد ولا تُعدَّل.
 * وقرارُها سجلٌّ في `decisions`، واحدٌ لكلِّ مراجعة.
 */
final class PlanReviewing
{
    /** ما يلزم أن يُقال عنه لماذا، ممّا يظهر لهذا القارئ @param list<array<string, mixed>> $seen @return array<string, string> المفتاحُ ⇒ الاسم */
    public static function asks(array $seen): array
    {
        return array_column(array_filter($seen, fn ($l) => in_array($l['state'], PlanStanding::LATE, true)), 'name', 'key');
    }

    /** @param  array<string, string>  $why  مفتاحُ السطر ⇒ لماذا تأخر */
    public static function take(User $u, Plan $p, array $why, ?string $note, ?string $nextOn): PlanReview
    {
        $company = (string) $p->company_id;
        abort_unless(PlanAccess::mayWrite($u, $company), 403, 'المراجعةُ لمن يعدّل الأهداف في هذه الشركة');

        return PlanDesk::locked($p, function (Plan $p) use ($u, $company, $why, $note, $nextOn) {
            $v = PlanDesk::inForce($p);
            if ($v === null || $p->state !== 'in_force') throw ValidationException::withMessages(['plan' => 'تُراجَع الخطةُ المعتمدة.']);
            if (PlanReview::query()->where('plan_id', $p->id)->whereDate('on_day', today()->toDateString())->exists()) throw ValidationException::withMessages(['plan' => 'رُوجعت الخطةُ اليوم. المراجعةُ التالية من الغد.']);

            $lines = PlanStanding::of($v);
            $lacks = array_filter(self::asks(PlanView::lines($u, $company, $lines)), fn ($_, $key) => blank($why[$key] ?? null), ARRAY_FILTER_USE_BOTH);
            if ($lacks) throw ValidationException::withMessages(array_map(fn ($name) => "اكتب لماذا تأخر «{$name}».", array_combine(array_map(fn ($k) => "why.{$k}", array_keys($lacks)), $lacks)));
            $lines = array_map(fn ($l) => $l + ['said' => filled($why[$l['key']] ?? null) ? trim((string) $why[$l['key']]) : null], $lines);

            $one = PlanReview::query()->create(['plan_id' => $p->id, 'version_id' => $v->id, 'on_day' => today()->toDateString(), 'lines' => $lines, 'note' => $note, 'next_on' => $nextOn, 'reviewed_by' => $u->id]);
            PlanDesk::log($p, 'مراجعة ' . today()->toDateString());
            DB::afterCommit(fn () => rescue(fn () => PlanWatch::check($p)));   // المراجعةُ سُجّلت، وعطلُ التنبيه لا يردّها

            return $one;
        });
    }

    public static function decide(User $u, Plan $p, string $reviewId, string $title, ?string $reason, ?string $exec, ?string $due): Decision
    {
        abort_unless(PlanAccess::mayRead($u, (string) $p->company_id) && hub_can($u, 'decisions', 'a') && ! hub_needs_approval($u, 'decisions', 'a'), 403, 'القرارُ لمن يضيف في سجل القرارات');

        return PlanDesk::locked($p, function (Plan $p) use ($u, $reviewId, $title, $reason, $exec, $due) {
            $r = PlanReview::query()->where('plan_id', $p->id)->whereKey($reviewId)->firstOrFail();
            if ($r->decision_id !== null) throw ValidationException::withMessages(['title' => 'لهذه المراجعة قرارٌ مسجّل.']);
            $d = Decision::create(['title' => $title, 'reason' => $reason, 'exec_id' => $exec, 'due' => $due, 'date' => today()->toDateString(), 'owner_id' => $u->id, 'company_id' => $p->company_id, 'status' => 'لم يبدأ']);
            $r->update(['decision_id' => $d->id]);
            PlanDesk::log($p, 'قرار من مراجعة ' . $r->on_day->toDateString());

            return $d;
        });
    }

    /** ما الذي تحرّك منذ المراجعة التي قبلها؟ @param list<array<string, mixed>> $now @param list<array<string, mixed>> $before @return array<string, array{from: ?int, to: ?int, was: ?string}> */
    public static function moved(array $now, array $before): array
    {
        $was = array_column($before, null, 'key');
        $out = [];
        foreach ($now as $l) {
            $b = $was[$l['key']] ?? null;
            if ($b === null || $l['state'] === 'withheld' || $b['state'] === 'withheld') continue;
            if ($l['pct'] !== $b['pct'] || $l['state'] !== $b['state']) $out[$l['key']] = ['from' => $b['pct'], 'to' => $l['pct'], 'was' => $b['state'] === $l['state'] ? null : PlanStanding::STATES[$b['state']]];
        }

        return $out;
    }
}
