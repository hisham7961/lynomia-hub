<?php

namespace App\Support\Ai\Governance;

use App\Models\AiModel;
use App\Models\AiUsageEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Platform\Redactor;

/**
 * **بابُ الحوكمةِ الواحد** (المرحلة ٤ · P4-W5) — حيث تلتقي الطبقاتُ الثلاث.
 *
 * ```
 * تخويلُ Hub → سياسةُ الذكاء → الميزانيّة → الغرض → المرشَّحون
 *   → صحّةُ المزوّد/النموذج → التوجيه → التنفيذ → السجلّ → الأثر
 * ```
 *
 * ── **ولماذا بابٌ واحدٌ لا ثلاثةُ نداءاتٍ في كلِّ مُستدعٍ؟** ──
 *
 * لأنّ **الترتيبَ نفسَه ضمانٌ**، وثلاثةُ نداءاتٍ متفرّقةٍ تُرتَّب في كلِّ
 * موضعٍ من جديد — فيُقدَّم الحجزُ على السياسةِ في موضعٍ واحدٍ سهواً،
 * **فيُحجَز مالٌ لعمليّةٍ ممنوعةٍ ثمّ يُنسى الإفراجُ عنه**. وهنا الترتيبُ
 * مكتوبٌ مرّةً ويُختبَر مرّةً.
 *
 * ── **وإعادةُ التقييمِ عند كلِّ قفزةٍ هي لبُّ هذه الطبقة** ──
 *
 * > **السماحُ بالنموذجِ «أ» ليس سماحاً بالنموذجِ «ب».**
 *
 * فلو قُرئت السياسةُ والميزانيّةُ مرّةً عند فتحِ الرحلةِ وحدَها، لَصار
 * **الاحتياطُ بابَ التفافٍ عليهما**: تُمنَع سلسلةٌ غاليةٌ في السياسة، ثمّ
 * يُبلَغُها بإسقاطِ الأرخصِ منها — قصداً أو صدفة. ولذلك `gateFor()` تُحقَن في
 * `AiRouteRun` فتُقرَأ السياسةُ **لكلِّ مرشَّحٍ قبل القفزِ إليه**.
 *
 * ── **وثابتُ الاستئجارِ مفروضٌ هنا لا موعود** ──
 *
 * لا صفَّ استهلاكٍ يُنسَب إلى شركةٍ خارج شركاتِ صاحبِ الطلب. ومعرّفُ شركةٍ
 * يصل من خارجٍ **لا يُصدَّق**: يُشتَقُّ من المستخدمِ نفسِه، وإن خالف قائمتَه
 * سقط الطلب. فاختلاقُ شركةٍ لإنفاقِ ميزانيّتِها لا سطحَ له.
 */
final class AiGovernance
{
    /** شكلُ نتيجةِ القبول — لا شكلَ يُخترَع في مُستدعٍ */
    public const SHAPE = ['ok', 'code', 'why', 'holds', 'event', 'limits', 'tools'];

    /**
     * **سياقُ طلبٍ منطقيٍّ واحد** — ويُشتَقُّ من المستخدمِ لا يُستقبَل.
     *
     * @return array{request_id:string, correlation:?string, user:mixed, user_id:?string,
     *               role_id:?string, company_id:?string, purpose:?string, feature:?string,
     *               hub_allowed:bool}
     */
    public static function context(mixed $user, ?string $purpose = null,
                                   ?string $feature = null, ?string $correlation = null): array
    {
        $u = $user ?? auth()->user();

        return [
            'request_id'  => (string) Str::uuid(),
            'correlation' => $correlation,
            'user'        => $u,
            'user_id'     => $u === null ? null : (string) ($u->id ?? ''),
            'role_id'     => $u === null ? null : (string) ($u->role_id ?? ''),
            'company_id'  => self::companyOf($u),
            'purpose'     => $purpose,
            'feature'     => $feature,
            'hub_allowed' => false,   // **يُرفَع بالتخويلِ لا بالبناء**
        ];
    }

    /**
     * **شركةُ صاحبِ الطلبِ — مشتقّةٌ لا مُستقبَلة.**
     *
     * `hub_company_ids()` تعود `null` لمن لا عزلَ عليه (المالكُ مثلاً)، وقائمةً
     * لمن عليه عزل. **وواحدةٌ بعينِها تُنسَب فقط حين لا لبس**: من له شركتان
     * لا تُنسَب عمليّتُه إلى إحداهما بالقرعة — تُترَك بلا شركةٍ وتُحسَب على
     * الميزانيّةِ العامّة، **وهذا أصدقُ من نسبةٍ مخترَعة**.
     */
    public static function companyOf(mixed $user): ?string
    {
        if ($user === null) return null;

        $ids = hub_company_ids($user);
        if (is_array($ids) && count($ids) === 1) return (string) $ids[0];

        $own = trim((string) ($user->company_id ?? ''));

        // **وشركةُ العمودِ تُقبَل فقط إن كانت ضمنَ المسموحِ له** — أو بلا عزلٍ أصلاً
        if ($own !== '' && ($ids === null || in_array($own, array_map('strval', $ids), true))) {
            return $own;
        }

        return null;
    }

    /** شركةُ دفعةٍ من سجلّاتٍ: الواحدةُ إن اتّفقت كلُّها، وإلّا null — لا تُنسب دفعةٌ مختلطةٌ بالقرعة */
    public static function soleCompany(iterable $companyIds): ?string
    {
        $seen = [];
        foreach ($companyIds as $id) $seen[trim((string) $id)] = true;

        return count($seen) === 1 && ! isset($seen['']) ? (string) array_key_first($seen) : null;
    }

    /**
     * **هل يجوز هذا النموذجُ الآن؟** — سياسةٌ وصحّةٌ بلا حجزِ مال.
     *
     * تُستعمَل لتصفيةِ المرشَّحين **قبل** أن يُنفَق عليهم شيء، وتُحقَن في
     * `AiRouteRun` فتحكم كلَّ قفزةِ احتياط.
     *
     * @return array{ok:bool, code:?string, why:?string}
     */
    public static function admitModel(array $ctx, AiModel $model, bool $requireEnabled = true): array
    {
        /*
         * ① **النموذجُ المُعطَّلُ أو المُزالُ لا يُنادى** — منعٌ بالأصلِ لا سياسة.
         *
         * **و`$requireEnabled = false` للفاحصِ وحدَه، وهو ليس ثغرة:** وظيفةُ
         * الفاحصِ أن يُجرِّب نموذجاً **قبل** أن يُوثَق به ويُفعَّل — فاشتراطُ
         * التفعيلِ يجعله عديمَ الفائدةِ في غرضِه الأوّل، ويدفع المالكَ إلى
         * تفعيلِ نموذجٍ مجهولٍ لِيفحصَه. والسياسةُ والميزانيّةُ تبقيان فوقَه
         * كاملتين، والمُزالُ من المنبعِ يبقى ممنوعاً في الحالين.
         */
        if (! $model->exists || $model->trashed() || ($requireEnabled && ! $model->enabled)) {
            return ['ok' => false, 'code' => AskFailures::MODEL_UNAVAILABLE,
                    'why' => 'النموذجُ غيرُ مُفعَّلٍ الآن'];
        }
        if (in_array((string) $model->health, ['UNAVAILABLE'], true)) {
            return ['ok' => false, 'code' => AskFailures::MODEL_UNAVAILABLE,
                    'why' => 'النموذجُ مُزالٌ من المنبع'];
        }

        // ② السياسةُ — بأبعادِ هذا النموذجِ بعينِه
        $verdict = AiPolicy::evaluate($ctx + [
            'provider_id' => (string) $model->provider_id,
            'model_id'    => (string) $model->id,
        ]);

        return $verdict['allowed']
            ? ['ok' => true, 'code' => null, 'why' => null]
            : ['ok' => false, 'code' => (string) $verdict['code'], 'why' => (string) $verdict['why']];
    }

    /** **حاكمٌ يُحقَن في الرحلة** — فتُعاد السياسةُ عند كلِّ قفزةِ احتياط */
    public static function gateFor(array $ctx): \Closure
    {
        return static fn (AiModel $m): bool => (bool) self::admitModel($ctx, $m)['ok'];
    }

    /**
     * **القبولُ الكاملُ لمحاولةٍ واحدة** — بالترتيبِ الذي لا يُعاد ترتيبُه.
     *
     * @param  ?int  $estMicro  تقديرُ الكلفةِ بالميكرو، أو `null` إن لا تُقدَّر
     * @return array{ok:bool, code:?string, why:?string, holds:list<array>,
     *               event:?AiUsageEvent, limits:array, tools:bool}
     */
    public static function admit(array $ctx, AiModel $model, ?int $estMicro,
                                 int $estTokens = 0, array $attempt = [],
                                 bool $requireEnabled = true): array
    {
        // ① تخويلُ Hub — والسياسةُ لا تُقرَأ قبلَه
        $verdict = AiPolicy::evaluate($ctx + [
            'provider_id' => (string) $model->provider_id,
            'model_id'    => (string) $model->id,
        ]);

        if (! $verdict['allowed']) {
            self::auditDenied($ctx, $model, (string) $verdict['code'], (string) $verdict['why']);

            return self::no((string) $verdict['code'], (string) $verdict['why']);
        }

        // ② صحّةُ النموذجِ — **بعد السياسةِ عمداً**: سياسةٌ تمنع تمنع ولو كان سليماً
        $health = self::admitModel($ctx, $model, $requireEnabled);
        if (! $health['ok']) {
            return self::no((string) $health['code'], (string) $health['why']);
        }

        // ③ الميزانيّةُ — **آخرَ ما يُفحَص لأنّها وحدَها تكتب**
        $reserve = AiBudgets::reserve($ctx, $estMicro, $estTokens);
        if (! $reserve['ok']) {
            self::auditDenied($ctx, $model, (string) $reserve['code'], (string) $reserve['why']);

            return self::no((string) $reserve['code'], (string) $reserve['why']) + ['scope' => $reserve['scope'] ?? null, 'retry_at' => $reserve['retry_at'] ?? null];
        }

        $holds = (array) $reserve['holds'];
        $first = $holds[0] ?? null;

        $event = AiLedger::open([
            'request_id'     => (string) $ctx['request_id'],
            'correlation'    => $ctx['correlation'] ?? null,
            'parent_id'      => $attempt['parent_id'] ?? null,
            'attempt'        => (int) ($attempt['attempt'] ?? 1),
            'relation'       => (string) ($attempt['relation'] ?? 'initial'),
            'company_id'     => $ctx['company_id'] ?? null,
            'user_id'        => $ctx['user_id'] ?? null,
            'purpose'        => $ctx['purpose'] ?? null,
            'feature'        => $ctx['feature'] ?? null,
            'provider_id'    => (string) $model->provider_id,
            'model_id'       => (string) $model->id,
            'model_name'     => (string) $model->litellm_model_name,
            'reserved_micro' => (int) ($first['micro'] ?? 0),
            // ما يُحسب إن لم يُعرف ما كلّف. والمحجوزُ قد يكون أكثر: أقصى ما قد يكلّفه
            'estimate_micro' => $attempt['likely'] ?? $estMicro,
            'holds'          => $holds,
            'budget_id'      => $first['budget_id'] ?? null,
            'period_key'     => $first['period_key'] ?? null,
            'call'           => (bool) ($attempt['call'] ?? true),
            'work'           => array_intersect_key($ctx, array_flip(AiLedger::WORK)),
            'route'          => (array) ($attempt['route'] ?? []),
        ]);
        AiBudgets::catchUp($event);

        return [
            'ok' => true, 'code' => null, 'why' => null,
            'holds' => $holds, 'event' => $event,
            'limits' => (array) $verdict['limits'], 'tools' => (bool) $verdict['tools'],
        ];
    }

    /**
     * **إغلاقُ محاولةٍ ناجحة** — كلفةٌ موسومةٌ بمصدرِها في السجلِّ والعدّاد معاً.
     *
     * وما لم تُبلَّغ كلفتُه ولم تُحسَب يُسوّى **بتقديرِه** موسوماً `estimated`: لا صفرَ يمرّ تحت السقف.
     */
    public static function settleOk(AiUsageEvent $e, array $holds, array $usage,
                                    array $pricing, int $ms, ?int $status = 200,
                                    array $diag = []): array
    {
        $settled = AiCost::orEstimate(AiCost::settle($usage, $pricing), $e->estimate_micro);

        return self::close($e, $holds, $settled,
            fn () => AiLedger::succeed($e, $settled, $ms, $status, $diag));
    }

    /**
     * **إغلاقُ محاولةٍ فاشلة** — **والالتزامُ يقع لأنّ المحاولةَ وقعت**.
     *
     * فالنداءُ بلغ المزوّدَ وأنفق رموزَ مدخلِه ولو لم يعد بجواب: مهلةٌ أو عطلٌ بعد الإرسال
     * يُنزلان التقدير. **ورفضٌ قبل النموذج** (`AiCost::turnedAway`) يُعدّ محاولةً بلا كلفةٍ معروفة.
     */
    public static function settleFailed(AiUsageEvent $e, array $holds, ?string $failure,
                                        ?string $cause, ?int $status, int $ms,
                                        array $usage = [], array $pricing = [],
                                        array $diag = []): array
    {
        $settled = AiCost::settle($usage, $pricing);
        $away    = $settled['micro'] === null && AiCost::turnedAway($status, $failure);
        if (! $away) $settled = AiCost::orEstimate($settled, $e->estimate_micro);

        return self::close($e, $holds, $settled,
            fn () => AiLedger::fail($e, $failure, $cause, $status, $ms, $settled, $diag), $away);
    }

    /** **إفراجٌ عن محاولةٍ لم تقع** — لا كلفةَ ولا عدَّ طلب */
    public static function abandon(AiUsageEvent $e, array $holds, ?string $why = null): void
    {
        DB::transaction(function () use ($e, $holds, $why) {
            if (($claim = AiLedger::claim($e)) === null) return;
            AiLedger::release($e, $why);
            if ($claim === 'held') AiBudgets::releaseAll(self::held($e, $holds));
            else AiBudgets::forget(self::now($e));
        });
    }

    /**
     * **كلفةٌ وصلت بعد التسوية** (C-006) — تُعدّل الفرقَ وحدَه ومرّةً واحدة، في الصفِّ وعدّاداتِه معاً.
     * وما أبلغته البوّابةُ مع جوابه لا يُمسّ.
     *
     * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Budget/BudgetKeeper.php
     */
    public static function billed(AiUsageEvent $e, int $micro, ?int $tokens = null): bool
    {
        $micro = max(0, $micro);

        return DB::transaction(function () use ($e, $micro, $tokens): bool {
            if (($was = AiLedger::bill($e, $micro, $tokens)) === null) return false;

            $counted = (string) $was->status !== 'expired';
            // جوابٌ متأخرٌ سبق الفاتورة صحّح التقدير: فما بقي على السقف كلفتُه المسجّلة لا تقديرُه، ولا يُصحَّح مرّتين
            $holds = array_map(static fn (array $h) => $counted ? array_diff_key($h, ['kept' => 1]) : $h, AiLedger::holdsOf($was));
            AiBudgets::rebill($holds, (int) $was->cost_micro, $micro, $was->total_tokens === null ? (int) $tokens : 0,
                $counted && ! AiCost::isActual((string) $was->cost_source), $counted);

            return true;
        });
    }

    /** حجوزاتُه كما صارت بعد انتهائها @return list<array<string, mixed>> */
    private static function now(AiUsageEvent $e): array
    {
        return AiLedger::holdsNow((string) $e->id);
    }

    /** ما في يد العامل، ومعه سقفٌ وُضع للمهمّة ونداؤها في الطريق (`AiBudgets::adopt`) @param list<array<string, mixed>> $holds @return list<array<string, mixed>> */
    private static function held(AiUsageEvent $e, array $holds): array
    {
        $mine = array_column($holds, 'budget_id');

        return [...$holds, ...array_filter(self::now($e), static fn (array $h) => ! in_array($h['budget_id'], $mine, true))];
    }

    /** الصفُّ والعدّاداتُ في معاملةٍ واحدة، ولمُغلِقٍ واحد — فالتسويةُ الثانيةُ لا أثرَ لها */
    private static function close(AiUsageEvent $e, array $holds, array $settled, \Closure $write, bool $away = false): array
    {
        DB::transaction(function () use ($e, $holds, $settled, $write, $away) {
            if (($claim = AiLedger::claim($e)) === null) return;
            $write();
            $t = (array) ($settled['tokens'] ?? []);
            AiBudgets::commit($claim === 'held' ? self::held($e, $holds) : self::now($e), $away ? 0 : $settled['micro'],
                (int) ($t['total'] ?? ((int) ($t['in'] ?? 0) + (int) ($t['out'] ?? 0))),
                AiCost::isActual((string) $settled['source']), $claim === 'held');
        });

        return $settled;
    }

    // ── الأثر ─────────────────────────────────────────────────────────

    /**
     * **كلُّ منعِ حوكمةٍ يُسجَّل** — فمنعٌ لا أثرَ له شكوى لا دليل.
     *
     * **ولا سؤالَ ولا جوابَ ولا سرَّ في الأثر** — تصنيفٌ وسببٌ ومعرّفاتٌ فقط.
     */
    private static function auditDenied(array $ctx, AiModel $model, string $code, string $why): void
    {
        hub_audit('منعُ حوكمةِ ذكاءٍ', AiUsageEvent::MODULE,
            (string) ($ctx['request_id'] ?? ''), (string) $model->display_name,
            ['after' => Redactor::arr([
                'code'    => $code,
                'why'     => mb_substr($why, 0, 300),
                'purpose' => (string) ($ctx['purpose'] ?? ''),
                'feature' => (string) ($ctx['feature'] ?? ''),
                'model'   => (string) $model->litellm_model_name,
            ])]);
    }

    private static function no(string $code, string $why): array
    {
        return ['ok' => false, 'code' => $code, 'why' => $why,
                'holds' => [], 'event' => null,
                'limits' => ['max_output_tokens' => null, 'max_calls_per_request' => null],
                'tools' => true];
    }
}
