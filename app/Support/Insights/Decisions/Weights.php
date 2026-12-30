<?php

namespace App\Support\Insights\Decisions;

use App\Models\ScoreWeight;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Scoring/ChangeOfWeights.php
 *
 * أوزانُ المعايير نسخٌ مرقّمة: يقترح شخصٌ بسببٍ ويعتمد آخر. والأوزانُ للمنشأة كلِّها،
 * فلا يقترحها ولا يعتمدها من عُزل على شركةٍ بعينها.
 */
final class Weights
{
    public const MODEL = 'decision.options';

    public const LEAST = '60';

    /** @return array{weights: array<string, string>, least: string, version: int} */
    public static function inForce(): array
    {
        $own = ScoreWeight::where('model', self::MODEL)->where('state', 'in_force')->orderByDesc('version')->first();

        return $own ? ['weights' => self::ordered($own->weights), 'least' => (string) $own->least_coverage, 'version' => (int) $own->version]
            : ['weights' => Criteria::WEIGHTS, 'least' => self::LEAST, 'version' => 1];
    }

    public static function waiting(): ?ScoreWeight
    {
        return ScoreWeight::where('model', self::MODEL)->where('state', 'proposed')->orderBy('created_at')->orderBy('id')->first();
    }

    public static function mayPropose($user): bool
    {
        return hub_can($user, 'decisions', 'e') && hub_company_ids($user) === null && ! hub_scoped($user);
    }

    /** من اقترح لا يعتمد، ولو كان المالك */
    public static function mayDecide($user, ScoreWeight $one): bool
    {
        return self::mayPropose($user) && hub_flag($user, 'approve') && (string) $one->proposed_by !== (string) $user->id;
    }

    /** @param  array<string, mixed>  $given */
    public static function propose(User $user, array $given, string $why): ScoreWeight
    {
        abort_unless(self::mayPropose($user), 403, 'تغيير الأوزان لمن يعدّل القرارات على المنشأة كلها');
        $weights = [];
        foreach (Criteria::LABELS as $key => $label) {
            $n = $given[$key] ?? null;
            if (! is_scalar($n) || ! preg_match('/^\d{1,3}(\.\d{1,2})?$/', (string) $n)) {
                throw ValidationException::withMessages(["weights.{$key}" => "اكتب وزن «{$label}» رقماً من 0 إلى 100."]);
            }
            $weights[$key] = (string) $n;
        }
        $sum = array_reduce($weights, fn (BigDecimal $s, $w) => $s->plus($w), BigDecimal::zero());
        if (! $sum->isEqualTo(100)) throw ValidationException::withMessages(['weights' => "مجموع الأوزان {$sum}، وينبغي أن يكون 100."]);

        return DB::transaction(function () use ($user, $weights, $why) {
            ScoreWeight::where('model', self::MODEL)->lockForUpdate()->get(['id']);
            if (self::waiting()) throw ValidationException::withMessages(['weights' => 'هناك أوزان تنتظر الاعتماد. احسمها أولاً.']);
            $one = ScoreWeight::create(['model' => self::MODEL, 'weights' => $weights, 'least_coverage' => self::inForce()['least'],
                'why' => $why, 'proposed_by' => $user->id, 'base_version' => self::inForce()['version']]);
            hub_audit(DecisionCase::AUDIT_ACTION, 'decisions', null, 'اقتراح أوزان: ' . $why, ['after' => $weights]);

            return $one;
        });
    }

    public static function decide(User $user, string $id, bool $yes): ScoreWeight
    {
        return DB::transaction(function () use ($user, $id, $yes) {
            ScoreWeight::where('model', self::MODEL)->lockForUpdate()->get(['id']);
            $one = ScoreWeight::where('model', self::MODEL)->findOrFail($id);
            abort_unless($one->state === 'proposed', 422, 'حُسمت هذه الأوزان من قبل');
            abort_unless(self::mayDecide($user, $one), 403, 'يعتمد الأوزانَ شخصٌ غير الذي اقترحها');
            $before = self::inForce();
            $one->update(['state' => $yes ? 'in_force' : 'refused', 'decided_by' => $user->id, 'decided_at' => now(),
                'version' => $yes ? $before['version'] + 1 : null]);
            hub_audit(DecisionCase::AUDIT_ACTION, 'decisions', null, ($yes ? 'اعتماد أوزان: ' : 'رفض أوزان: ') . $one->why,
                ['before' => $before['weights'], 'after' => $yes ? self::ordered($one->weights) : $before['weights']]);

            return $one;
        });
    }

    /** بترتيب المعايير المعلن، فعمودُ JSON في MySQL لا يحفظه */
    public static function ordered(array $weights): array
    {
        return array_map(fn ($k) => (string) ($weights[$k] ?? '0'), array_combine(array_keys(Criteria::WEIGHTS), array_keys(Criteria::WEIGHTS)));
    }
}
