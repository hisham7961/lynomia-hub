<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Models\User;
use App\Support\Fabric\CanonicalJson;
use App\Support\Fabric\Identity\DecisionRefused;
use App\Support\Fabric\Identity\Hands;
use App\Support\Fabric\Identity\Turn;
use App\Support\Fabric\Intake\Tables;
use Illuminate\Support\Facades\DB;

/**
 * **قبولُ فرقٍ قرارُ شخصٍ مسجَّل**: بسببه، وعلى ما قرأه. لا يصحّح شيئاً: الطرفان يبقيان كما قالهما مصدراهما، والحالةُ تُغلق
 * ما بقيت المبالغُ كما قُبلت. ويُرجَع عنه بقرارٍ مثله.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/ByHand.php (`accept`). والفرقُ: لا موافقةَ ثانٍ، فمن يحتاج
 * موافقةَ غيره في المالية لا يقرّر هنا أصلاً.
 */
final class ByHand
{
    public const AUDIT = [ReconciliationCase::ACCEPTED => 'قبول فرق بين المصادر', ReconciliationCase::REOPENED => 'إعادة فتح فرق بين المصادر'];

    public function __construct(private readonly Tables $tables) {}

    /** بصمةُ كلِّ ما عُرض من الحالة: من قرأ غيرَها لا يقرّر عليها */
    public static function seen(ReconciliationCase $case): string
    {
        return substr(CanonicalJson::digest([$case->id, $case->lock_version, $case->state, $case->mark, $case->counted, $case->parts, $case->evidence, substr((string) $case->on_day, 0, 10), $case->due_on === null ? null : substr($case->due_on, 0, 10)]), 0, 32);
    }

    public function accept(User $by, string $company, int $id, string $why, string $seen): ReconciliationCase
    {
        return $this->decide($by, $company, $id, $why, $seen, ReconciliationCase::ACCEPTED);
    }

    public function reopen(User $by, string $company, int $id, string $why, string $seen): ReconciliationCase
    {
        return $this->decide($by, $company, $id, $why, $seen, ReconciliationCase::REOPENED);
    }

    private function decide(User $by, string $company, int $id, string $why, string $seen, string $goes): ReconciliationCase
    {
        $why = mb_substr(trim($why), 0, 500);
        $kind = ReconciliationCase::query()->where('company_id', $company)->whereKey($id)->value('kind');
        if ($kind === null || ! in_array($kind, CaseDesk::kinds($by, $company), true)) throw new DecisionRefused('is_unknown', 404);
        if (! CaseDesk::mayDecide($by, $company)) throw new DecisionRefused('may_not_decide', 403);
        if ($why === '') throw new DecisionRefused('without_a_reason');

        return Turn::take($this->tables, $company, Cases::turn((string) $kind), static function () use ($by, $company, $id, $why, $seen, $goes): ReconciliationCase {
            $case = ReconciliationCase::query()->where('company_id', $company)->whereKey($id)->tap(static fn ($q) => $q->lockForUpdate())->firstOrFail();
            $isAccepting = $goes === ReconciliationCase::ACCEPTED;
            if ($isAccepting && ! in_array($case->state, ReconciliationCase::LIVE, true)) throw new DecisionRefused('closed_already', 409);
            if (! $isAccepting && $case->state !== ReconciliationCase::ACCEPTED) throw new DecisionRefused('not_accepted', 409);
            if (! hash_equals(self::seen($case), $seen)) throw new DecisionRefused('changed_meanwhile', 409);
            $now = Hands::moment();
            DB::table('reconciliation_cases')->where('company_id', $company)->where('id', $id)->update(['state' => $goes, 'lock_version' => $case->lock_version + 1, 'moved_at' => $now,
                'closed_at' => $isAccepting ? $now : null, 'accepted_by' => $isAccepting ? (string) $by->id : null, 'why' => $isAccepting ? $why : null]);
            DB::table('reconciliation_steps')->insert(['company_id' => $company, 'reconciliation_case_id' => $id, 'what' => $goes, 'state' => $goes, 'reason' => $case->reason, 'expected' => $case->expected, 'observed' => $case->observed,
                'made_by' => (string) $by->id, 'why' => $why, 'made_at' => $now]);
            hub_audit(self::AUDIT[$goes], 'companies', $company, ReconciliationCase::KINDS[$case->kind] ?? null, ['after' => ['case' => $id, 'kind' => $case->kind, 'difference' => $case->difference, 'currency' => $case->currency, 'why' => $why]]);

            return ReconciliationCase::query()->where('company_id', $company)->whereKey($id)->firstOrFail();
        });
    }
}
