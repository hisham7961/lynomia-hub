<?php

namespace App\Support\Insights\Decisions;

use App\Models\ScoreWeight;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Insights\Strategy\ChanceScore;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\TwoPeople;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Scoring/ChangeOfWeights.php
 *
 * أوزانُ المعايير نسخٌ مرقّمة: يقترح شخصٌ بسببٍ ويعتمد آخر. والأوزانُ للمنشأة كلِّها،
 * فلا يقترحها ولا يعتمدها من عُزل على شركةٍ بعينها. ولكلِّ نموذجٍ نسخُه ومعاييرُه ووحدتُه (`MODELS`).
 */
final class Weights
{
    public const MODEL = 'decision.options';

    public const LEAST = '60';

    /** النماذجُ التي تُوزن: معاييرُها بأوّل أوزانها، وأسماؤها، والوحدةُ التي تُسأل عنها الصلاحية */
    public const MODELS = [self::MODEL => [Criteria::WEIGHTS, Criteria::LABELS, 'decisions'],
        ChanceScore::MODEL => [ChanceScore::WEIGHTS, ChanceScore::LABELS, 'ideas']];

    /** @return array{weights: array<string, string>, least: string, version: int} */
    public static function inForce(string $model = self::MODEL): array
    {
        $own = ScoreWeight::where('model', $model)->where('state', 'in_force')->orderByDesc('version')->first();

        return $own ? ['weights' => self::ordered($own->weights, $model), 'least' => (string) $own->least_coverage, 'version' => (int) $own->version]
            : ['weights' => self::MODELS[$model][0], 'least' => self::LEAST, 'version' => 1];
    }

    public static function waiting(string $model = self::MODEL): ?ScoreWeight
    {
        return ScoreWeight::where('model', $model)->where('state', 'proposed')->orderBy('created_at')->orderBy('id')->first();
    }

    public static function mayPropose($user, string $model = self::MODEL): bool
    {
        // الأوزانُ تسري على كلِّ الشركات، فلا يكفي لها تعديلٌ في شركةٍ بعينها
        return CompanyAuthority::byRole($user, self::MODELS[$model][2], 'e') && hub_company_ids($user) === null && ! hub_scoped($user);
    }

    /** من اقترح لا يعتمد، ولو كان المالك */
    public static function mayDecide($user, ScoreWeight $one): bool
    {
        return self::mayPropose($user, (string) $one->model) && hub_flag($user, 'approve') && (string) $one->proposed_by !== (string) $user->id;
    }

    /** أيعتمد هذا المستخدمُ ما ينتظر الآن؟ من لا يعتمد يُقال له ذلك قبل أن يُسأل عن هويّته */
    public static function mayDecideNow($user, string $model = self::MODEL): bool
    {
        return ($one = self::waiting($model)) !== null && self::mayDecide($user, $one) && self::whyNotApprove($user, $one) === null;
    }

    /** ما يمنع من يحسمها من **اعتمادها**: حسابُه وحسابُ من اقترحها لشخصٍ واحد، ولو كان المالك. وله أن يرفضها */
    public static function whyNotApprove(User $user, ScoreWeight $one): ?string
    {
        return ($k = TwoPeople::samePerson($user, [(string) $one->proposed_by])) === null ? null : ApprovalWords::of($k);
    }

    /** @param  array<string, mixed>  $given */
    public static function propose(User $user, array $given, string $why, string $model = self::MODEL): ScoreWeight
    {
        abort_unless(self::mayPropose($user, $model), 403, $model === self::MODEL ? 'تغيير الأوزان لمن يعدّل القرارات على المنشأة كلها' : 'تغيير الأوزان لمن يعدّل الأفكار على المنشأة كلها');
        $weights = [];
        foreach (self::MODELS[$model][1] as $key => $label) {
            $n = $given[$key] ?? null;
            if (! is_scalar($n) || ! preg_match('/^\d{1,3}(\.\d{1,2})?$/', (string) $n)) {
                throw ValidationException::withMessages(["weights.{$key}" => "اكتب وزن «{$label}» رقماً من 0 إلى 100."]);
            }
            $weights[$key] = (string) $n;
        }
        $sum = array_reduce($weights, fn (BigDecimal $s, $w) => $s->plus($w), BigDecimal::zero());
        if (! $sum->isEqualTo(100)) throw ValidationException::withMessages(['weights' => "مجموع الأوزان {$sum}، وينبغي أن يكون 100."]);

        return DB::transaction(function () use ($user, $weights, $why, $model) {
            ScoreWeight::where('model', $model)->lockForUpdate()->get(['id']);
            if (self::waiting($model)) throw ValidationException::withMessages(['weights' => 'هناك أوزان تنتظر الاعتماد. احسمها أولاً.']);
            $one = ScoreWeight::create(['model' => $model, 'weights' => $weights, 'least_coverage' => self::inForce($model)['least'],
                'why' => $why, 'proposed_by' => $user->id, 'base_version' => self::inForce($model)['version']]);
            hub_audit(DecisionCase::AUDIT_ACTION, self::MODELS[$model][2], null, 'اقتراح أوزان: ' . $why, ['after' => $weights]);

            return $one;
        });
    }

    public static function decide(User $user, string $id, bool $yes, string $model = self::MODEL): ScoreWeight
    {
        return DB::transaction(function () use ($user, $id, $yes, $model) {
            ScoreWeight::where('model', $model)->lockForUpdate()->get(['id']);
            $one = ScoreWeight::where('model', $model)->findOrFail($id);
            abort_unless($one->state === 'proposed', 422, 'حُسمت هذه الأوزان من قبل');
            abort_unless(self::mayDecide($user, $one), 403, 'يعتمد الأوزانَ شخصٌ غير الذي اقترحها');
            abort_if($yes && ($no = self::whyNotApprove($user, $one)) !== null, 403, (string) ($no ?? ''));
            $before = self::inForce($model);
            $one->update(['state' => $yes ? 'in_force' : 'refused', 'decided_by' => $user->id, 'decided_at' => now(),
                'version' => $yes ? $before['version'] + 1 : null]);
            hub_audit(DecisionCase::AUDIT_ACTION, self::MODELS[$model][2], null, ($yes ? 'اعتماد أوزان: ' : 'رفض أوزان: ') . $one->why,
                ['before' => $before['weights'], 'after' => $yes ? self::ordered($one->weights, $model) : $before['weights']]);

            return $one;
        });
    }

    /** بترتيب المعايير المعلن، فعمودُ JSON في MySQL لا يحفظه */
    public static function ordered(array $weights, string $model = self::MODEL): array
    {
        $keys = array_keys(self::MODELS[$model][0]);

        return array_map(fn ($k) => (string) ($weights[$k] ?? '0'), array_combine($keys, $keys));
    }
}
