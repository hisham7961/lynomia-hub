<?php

namespace App\Support\Ai\Benchmark;

use App\Contracts\AskGenerator;
use App\Models\AiBenchmarkCase;
use App\Models\AiBenchmarkRun;
use App\Models\AiModel;
use App\Models\AiUsageEvent;
use App\Models\User;
use App\Support\Ai\Ask\AskContext;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Governance\AiCost;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Ai\Routing\AiRouting;
use App\Support\Ai\Workforce\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **جولاتُ قياسِ النماذج** (C-054). لا شيءَ منها يعمل قبل أن يبدأها المالكُ بميزانيّةٍ يعلنها. قائمةُ الأسئلةِ تُكتب أوّلاً ثم
 * تُسأل على دفعات، فما انقطع يُكمَل من حيث وقف. والميزانيّةُ تُسأل قبل كلِّ محاولة، وما أُنفق يُقرأ من الدفتر نفسِه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Benchmark/BenchmarkRunner.php
 */
final class Runs
{
    public const STARTED = 'بدءُ قياسِ النماذج';

    public const RAISED = 'رفعُ ميزانيّةِ قياسِ النماذج';

    public const STOPPED = 'إيقافُ قياسِ النماذج';

    public const MAX_MODELS = 4;

    /** أسئلةُ الدفعةِ الواحدة، وأقصى ما يبدأ فيه سؤالٌ جديد */
    public const PER_PASS = 10;

    public const SECONDS = 220;

    /** سؤالٌ تعذّر لعطلٍ حول النموذج يُعاد إلى هذا الحدّ */
    public const MAX_TRIES = 3;

    /** أقصرُ من أدنى مدّةٍ يُحفظ فيها الدفتر، فلا يُنسى إنفاقُ جولةٍ ما زالت مفتوحة */
    public const MAX_DAYS = 28;

    /** ينتظر من يُصلحه: لا يُحسب محاولةً ولو ردّه المزوّد */
    private const WAITS = [AskFailures::PROVIDER_CREDITS, AskFailures::MODEL_UNAVAILABLE];

    private const OWN = ['model_gone' => 'حُذف النموذج أثناء القياس.', 'model_changed' => 'تغيّر ما وراء هذا النموذج أثناء القياس.',
        'cut_off' => 'انقطع السؤال مراراً قبل أن يكتمل.', 'not_priced' => 'لم يعد للنموذج سعر معلوم.'];

    public static function open(): ?AiBenchmarkRun
    {
        return AiBenchmarkRun::query()->tap(fn ($q) => $q->orderBy('id'))->where('open_slot', 1)->first();   // فريد: صفٌّ واحدٌ على الأكثر
    }

    /** ما وراء الاسمِ الآن: نتيجةُ نموذجٍ لا تُنسب إلى آخرَ حلَّ محلَّه */
    public static function printOf(AiModel $m): string
    {
        return substr(hash('sha256', $m->litellm_model_name . '|' . $m->upstream_model), 0, 16);
    }

    public static function failure(string $code): string
    {
        return self::OWN[$code] ?? AskFailures::message($code);
    }

    /** ترتيبُ كلِّ نموذجٍ صالحٍ في سلسلةِ «اسأل Hub» الآن @return array<string, int> */
    public static function ranks(): array
    {
        return ($p = AskPolicy::profile()) === null ? [] : array_flip(AiProfiles::chain($p, AiPurposes::ASK)->pluck('id')->values()->all());
    }

    /**
     * النماذجُ المفعّلةُ وما يمنع قياسَ كلٍّ منها.
     *
     * @return array<string, array{model: AiModel, rank: ?int, cost: ?int, why: ?string}> بمعرّفِ النموذج، ونماذجُ «اسأل Hub» أوّلاً
     */
    public static function offer(): array
    {
        $ranks = self::ranks();
        $out = [];
        $models = AiModel::query()->with('provider')->where('enabled', true)->get()->sortBy([['display_name', 'asc'], ['id', 'asc']]);
        foreach ($models as $m) {
            if ($m->provider === null || ! $m->provider->enabled || (string) $m->provider->credential_state === 'missing'
                || in_array(mb_strtoupper((string) $m->health), AiProfiles::UNROUTABLE, true)) continue;
            $fit = AiPurposes::suitability($m, AiPurposes::BENCHMARK);
            $cost = self::roughly($m);
            $out[$m->id] = ['model' => $m, 'rank' => $ranks[$m->id] ?? null, 'cost' => $cost,
                'why' => $fit['ok'] ? ($cost === null ? 'لا سعر معلوماً له، فلا يُقاس تحت ميزانية' : null) : $fit['why']];
        }
        uasort($out, fn (array $a, array $b) => [$a['rank'] ?? PHP_INT_MAX, $a['why'] !== null] <=> [$b['rank'] ?? PHP_INT_MAX, $b['why'] !== null]);

        return $out;
    }

    /** كلفةُ سؤالٍ بنداءين كاملي المخرَج: تقديرٌ أعلى من المعتاد */
    private static function roughly(AiModel $m): ?int
    {
        $sample = new SampleCompany;
        $chars = mb_strlen(LiteLlmAskGenerator::SYSTEM) + mb_strlen((string) json_encode(AskTools::schema($sample->catalog(), null, $sample->without()), JSON_UNESCAPED_UNICODE)) + 2500;
        $one = AiCost::estimate((array) ($m->pricing ?? []), (int) ceil($chars / AskContext::CHARS_PER_TOKEN), AskPolicy::maxOutputTokens());

        return $one === null ? null : $one * 2;
    }

    /** أُنفق حتى الآن، والمجهولُ بتقديرِه */
    public static function spent(AiBenchmarkRun $run): int
    {
        return Money::counted(AiUsageEvent::query()->where('correlation', $run->id));
    }

    /**
     * @param  array<array-key, mixed>  $modelIds
     * @return ?string ما يمنع البدء
     */
    public static function start(User $by, array $modelIds, int $budget): ?string
    {
        $offer = self::offer();
        $ids = array_values(array_unique(array_filter($modelIds, 'is_string')));
        if ($ids === []) return 'اختر نموذجاً واحداً على الأقل.';
        if (count($ids) > self::MAX_MODELS) return 'أربعة نماذج على الأكثر في القياس الواحد.';
        foreach ($ids as $id) {
            if (($offer[$id] ?? null) === null) return 'أحد النماذج المختارة لم يعد متاحاً. اختر من القائمة.';
            if ($offer[$id]['why'] !== null) return $offer[$id]['model']->display_name . ': ' . $offer[$id]['why'];
            if ($offer[$id]['cost'] > $budget) return 'الميزانية أقل من كلفة سؤال واحد على ' . $offer[$id]['model']->display_name . ' (نحو ' . self::say((int) $offer[$id]['cost']) . ').';
        }
        if (($why = AskPolicy::whyNot($by)) !== null) return 'لا يبدأ القياس الآن: ' . $why . '.';

        try {
            DB::transaction(function () use ($by, $ids, $offer, $budget): void {
                $run = AiBenchmarkRun::create(['started_by' => $by->id, 'questions_version' => Questions::version(), 'budget_micro' => $budget, 'state' => 'running', 'open_slot' => 1]);
                $rows = [];
                foreach (array_keys(Questions::ALL) as $question) {
                    foreach ($ids as $id) $rows[] = ['id' => (string) Str::uuid(), 'run_id' => $run->id, 'model_id' => $id, 'model_print' => self::printOf($offer[$id]['model']),
                        'question' => $question, 'position' => count($rows), 'state' => 'waiting', 'tries' => 0, 'created_at' => now(), 'updated_at' => now()];
                }
                AiBenchmarkCase::query()->insert($rows);
                hub_audit(self::STARTED, null, null, null, ['after' => ['run' => $run->id, 'budget' => Money::usd($budget), 'currency' => AiCost::CURRENCY,
                    'models' => array_map(fn (string $id) => (string) $offer[$id]['model']->litellm_model_name, $ids)]]);
            });
        } catch (UniqueConstraintViolationException) {
            return 'هناك قياس مفتوح. أوقفه أو انتظر نهايته.';
        }

        return null;
    }

    /** @return ?string ما يمنع الرفع */
    public static function raise(AiBenchmarkRun $run, int $budget): ?string
    {
        return DB::transaction(function () use ($run, $budget): ?string {
            $now = AiBenchmarkRun::query()->whereKey($run->id)->tap(fn ($q) => $q->lockForUpdate())->first();
            if ($now === null || ! in_array($now->state, AiBenchmarkRun::OPEN, true)) return 'انتهى هذا القياس. ابدأ قياساً جديداً.';
            if (self::old($now)) return 'مضى على هذا القياس أكثر من أربعة أسابيع. أوقفه وابدأ قياساً جديداً.';
            if ($budget <= $now->budget_micro) return 'اكتب ميزانية أعلى من الحالية (' . self::say($now->budget_micro) . ').';
            $before = $now->budget_micro;
            $now->forceFill(['budget_micro' => $budget, 'state' => 'running', 'why' => null])->save();
            hub_audit(self::RAISED, null, null, null, ['before' => ['budget' => Money::usd($before)], 'after' => ['run' => $now->id, 'budget' => Money::usd($budget), 'currency' => AiCost::CURRENCY]]);

            return null;
        });
    }

    public static function stop(AiBenchmarkRun $run): bool
    {
        if (! self::close($run, 'stopped', null)) return false;
        hub_audit(self::STOPPED, null, null, null, ['after' => ['run' => $run->id]]);

        return true;
    }

    /** المفتوحةُ وحدَها تُغلق، فلا يُكتب إيقافٌ فوق نهاية */
    private static function close(AiBenchmarkRun $run, string $state, ?string $why): bool
    {
        return AiBenchmarkRun::query()->whereKey($run->id)->whereIn('state', AiBenchmarkRun::OPEN)
            ->update(['state' => $state, 'why' => $why, 'spent_micro' => self::spent($run), 'open_slot' => null, 'finished_at' => now()]) === 1;
    }

    /** دفعةٌ واحدةٌ من الجولةِ المفتوحة، ولا دفعتان معاً: السؤالُ الأخيرُ قد يطول بعد انتهاءِ وقتِها @return int كم سؤالاً سُئل */
    public static function tick(int $seconds = self::SECONDS): int
    {
        $run = self::open();
        if ($run === null || $run->state !== 'running') return 0;
        $lock = Cache::lock('ai-benchmark', $seconds + 900);
        if (! $lock->get()) return 0;
        try {
            return self::pass($run, $seconds);
        } finally {
            $lock->release();
        }
    }

    private static function pass(AiBenchmarkRun $run, int $seconds): int
    {
        $by = User::query()->find($run->started_by);
        $over = match (true) {
            $by === null || $by->status !== 'نشط' || ! hub_is_owner($by) => 'من بدأ القياس لم يعد مالكاً.',
            $run->questions_version !== Questions::version() => 'تغيّرت أسئلة القياس أو تعليمات المساعد بعد تحديث النظام.',
            self::old($run) => 'لم يكتمل القياس في أربعة أسابيع.',
            default => null,
        };
        if ($over !== null || $by === null) {
            self::close($run, 'stopped', $over);

            return 0;
        }
        if (($why = AskPolicy::whyNot($by)) !== null) {
            self::note($run, rtrim($why, '.') . '. يُكمَل حين يعود.');

            return 0;
        }

        $until = microtime(true) + $seconds;
        $resting = [];
        for ($n = 0; $n < self::PER_PASS && microtime(true) < $until; $n++) {
            // أُوقف أو رُفعت ميزانيّتُه أثناء السؤالِ السابق؟
            $run = $run->fresh();
            if ($run === null || $run->state !== 'running') return $n;
            $case = $run->cases()->tap(fn ($q) => $q->orderBy('position'))->where('state', 'waiting')->whereNotIn('model_id', $resting)->with('model.provider')->first();
            if ($case === null) break;
            if (($rest = self::ask($run, $case, $by)) === false) return $n;
            if ($rest) $resting[] = $case->model_id;
        }
        if (! $run->cases()->where('state', 'waiting')->exists()) self::close($run, 'done', null);

        return $n;
    }

    /** @return ?bool null سُئل · true ليرتح هذا النموذجُ في هذه الدفعة · false وقف القياسُ عند ميزانيّتِه */
    private static function ask(AiBenchmarkRun $run, AiBenchmarkCase $case, User $by): ?bool
    {
        $model = $case->model;
        $gone = match (true) {
            $model === null || $model->trashed() => 'model_gone',
            self::printOf($model) !== $case->model_print => 'model_changed',
            default => null,
        };
        if ($gone !== null || $model === null) {
            $run->cases()->where('model_id', $case->model_id)->where('state', 'waiting')->reorder()->update(['state' => 'failed', 'failure' => $gone]);

            return true;
        }
        if (AiRouting::inCooldown((string) $model->provider_id)) {
            self::note($run, 'مزوّد ' . $model->display_name . ' في تهدئة بعد إخفاقات متتالية. يُعاد بعد دقائق.');

            return true;
        }
        if ($case->tries >= self::MAX_TRIES) {
            $case->forceFill(['state' => 'failed', 'failure' => 'cut_off'])->save();

            return null;
        }
        // المحاولةُ تُكتب قبل النداء: عمليّةٌ ماتت في منتصفه لا تُعيده بلا نهاية
        if (AiBenchmarkCase::query()->whereKey($case->id)->where('state', 'waiting')->where('tries', $case->tries)->update(['tries' => $case->tries + 1]) !== 1) return null;
        $case->tries++;
        $case->syncOriginalAttribute('tries');

        $was = self::spent($run);
        // الميزانيّةُ من القاعدة: قد يرفعها المالكُ والسؤالُ في منتصفه
        $exam = new Exam(app(AskGenerator::class), $model, $run->id, $case->id,
            fn (): int => (int) AiBenchmarkRun::query()->whereKey($run->id)->value('budget_micro') - self::spent($run));
        $q = Questions::ALL[$case->question];
        try {
            $said = AskPipeline::ask($q['q'], $by, $exam, sample: new SampleCompany);
        } catch (\Throwable $e) {
            report($e);
            $said = ['ok' => false, 'failure' => AskFailures::PROVIDER_FAILURE];
        }

        if ($exam->broke()) return self::broke($run, $case, $model);
        $code = (string) ($said['failure'] ?? '');
        if (Score::counts($said)) {
            $verdict = Score::of($q, $said, $exam->calls());
            $case->forceFill(['state' => 'asked', 'verdict' => $verdict, 'passed' => Score::passed($verdict), 'asked_at' => now(), 'failure' => in_array($code, ['', AskFailures::PARTIAL_RESULT], true) ? null : $code,
                'cost_micro' => self::spent($run) - $was, 'ms' => (int) ($said['meta']['ms'] ?? 0)])->save();
            self::note($run, null);

            return null;
        }
        // ما لم يُرسَل ليس محاولة: منعٌ أو توقّفٌ ينتهي ولا يُسقط السؤال
        $sent = ($said['meta']['calls'] ?? 1) > 0 && ! in_array($code, self::WAITS, true);
        $case->forceFill(match (true) {
            ! $sent => ['tries' => $case->tries - 1],
            $case->tries >= self::MAX_TRIES => ['state' => 'failed', 'failure' => $code],
            default => [],
        })->save();
        self::note($run, $model->display_name . ': ' . self::failure($code));

        return true;
    }

    /** لم يبقَ ما يكفي: السؤالُ يعود إلى مكانِه ويقف القياس. ونموذجٌ جُهل سعرُه يخرج وحدَه */
    private static function broke(AiBenchmarkRun $run, AiBenchmarkCase $case, AiModel $model): bool
    {
        if (self::roughly($model) === null) {
            $run->cases()->where('model_id', $model->id)->where('state', 'waiting')->reorder()->update(['state' => 'failed', 'failure' => 'not_priced']);

            return true;
        }
        $case->forceFill(['tries' => $case->tries - 1])->save();
        AiBenchmarkRun::query()->whereKey($run->id)->where('state', 'running')
            ->update(['state' => 'budget', 'why' => 'ما بقي من الميزانية لا يكفي السؤال التالي. ارفعها ليُكمل من حيث وقف.']);

        return false;
    }

    private static function old(AiBenchmarkRun $run): bool
    {
        return $run->created_at === null || $run->created_at->lt(now()->subDays(self::MAX_DAYS));
    }

    private static function note(AiBenchmarkRun $run, ?string $why): void
    {
        AiBenchmarkRun::query()->whereKey($run->id)->where('state', 'running')->update(['why' => $why === null ? null : mb_substr($why, 0, 300)]);
    }

    public static function say(int $micro): string
    {
        return Money::say(Money::usd($micro));
    }

    /** كلفةُ سؤالٍ واحدٍ أصغرُ من أن تُقرأ، فتُقال لألف @param int $micro كلفةُ `$of` سؤالاً */
    public static function perThousand(int $micro, int $of = 1): string
    {
        return $micro === 0 ? 'بلا كلفة' : (string) BigDecimal::of($micro)->multipliedBy(1000)->dividedBy(AiCost::SCALE * $of, 2, RoundingMode::HALF_UP) . ' دولار';
    }
}
