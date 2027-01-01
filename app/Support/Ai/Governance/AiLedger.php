<?php

namespace App\Support\Ai\Governance;

use App\Models\AiUsageEvent;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **سجلُّ الاستهلاك — صفٌّ لكلِّ محاولة** (المرحلة ٤ · P4-W2).
 *
 * ── **لماذا المحاولةُ لا الطلب؟** ──
 *
 * الخطّةُ تشترط حرفاً: «‏Model A → failure → Model B → success يجب أن نرى
 * المحاولتين وعلاقتهما بنفسِ الطلبِ المنطقيّ». وصفٌّ واحدٌ للطلبِ **يُخفي
 * محاولةً أُنفقت**، فتبدو الرحلةُ نجاحاً واحداً بكلفةِ الناجحِ وحدَه — وهو
 * كذبٌ على الفاتورةِ وعلى التشخيصِ معاً:
 *
 *  · **على الفاتورة** لأنّ الفاشلةَ أُنفقت رموزَ مدخلٍ كاملةً عند المزوّد.
 *  · **وعلى التشخيص** لأنّ «هذا النموذجُ يفشل دائماً» لا تُرى إن لم تُسجَّل.
 *
 * فـ`request_id` يجمع المحاولاتِ في طلبٍ منطقيٍّ واحد، و`parent_id` يقول
 * «هذه قفزةٌ عن تلك»، و`relation` يفرّق **الإعادةَ** من **الاحتياط**.
 *
 * ── **وما لا يُكتَب هنا** ──
 *
 * **لا نصَّ سؤالٍ ولا جوابٍ ولا حرفاً منهما.** القرارُ من المرحلةِ الثالثة
 * قائم: السجلُّ يُقرَأ بصلاحيّةِ الرقابةِ لا بصلاحيّةِ السائل، فحفظُ «كم راتبُ
 * فلان؟» فيه يفتح التسريبَ الذي أُغلق بالمسارِ كلِّه. ولا سرَّ ولا ترويسةَ ولا
 * متنَ ردّ — والتصنيفُ وحدَه يُحفَظ.
 *
 * ── **ولا يكتب العميلُ صفّاً هنا أبداً** ──
 *
 * لا مسارَ HTTP يستقبل استهلاكاً، ولا حقلَ في طلبٍ يُترجَم إلى كلفة. كلُّ
 * صفٍّ يُكتَب من **داخلِ** مسارِ التوليدِ بأرقامٍ قرأها الخادمُ من ردِّ
 * البوّابة. فاختلاقُ استهلاكٍ أو تكرارُه لا سطحَ له أصلاً.
 */
final class AiLedger
{
    public const STATUSES  = ['reserved', 'ok', 'failed', 'released', 'expired'];
    public const RELATIONS = ['initial', 'retry', 'fallback'];

    /** (C-008) لمن كان النداء، من سياقه: أعمدةٌ اختياريّةٌ يُجمع بها الدفترُ نفسُه */
    public const WORK = ['office_id', 'deployment_id', 'order_id', 'run_id'];

    /** أوصلت هجرتُها؟ */
    public static function tracksWork(): bool
    {
        return SchemaCache::hasColumns('ai_usage_events', self::WORK);
    }

    /** أوصلت هجرةُ الكلفة المتأخرة؟ الدفترُ يُفتح ويُسوّى قبلها كما كان، بلا معرّف نداء */
    public static function tracksBills(): bool
    {
        return SchemaCache::hasColumns('ai_usage_events', ['call_id', 'billed_at']);
    }

    /**
     * **يفتح صفَّ محاولةٍ قبل النداء** — بحالةِ `reserved`.
     *
     * **والفتحُ قبل النداءِ لا بعدَه** عن قصد: عمليّةٌ تموت في منتصفِ رحلةِ
     * الشبكةِ تترك صفّاً يقول «بدأتُ ولم أُغلَق» — وهو دليلٌ يُقرَأ. أمّا
     * الكتابةُ بعد العودةِ وحدَها فتجعل **كلَّ نداءٍ مات صامتاً كأنّه لم يقع**،
     * وقد أُنفق ماله.
     */
    public static function open(array $ctx): AiUsageEvent
    {
        $e = new AiUsageEvent();
        $e->id = (string) \Illuminate\Support\Str::uuid();

        $e->fill([
            'request_id'     => (string) ($ctx['request_id'] ?? \Illuminate\Support\Str::uuid()),
            'correlation'    => self::clip($ctx['correlation'] ?? null, 64),
            'parent_id'      => $ctx['parent_id'] ?? null,
            'attempt'        => max(1, (int) ($ctx['attempt'] ?? 1)),
            'relation'       => in_array(($ctx['relation'] ?? ''), self::RELATIONS, true)
                ? (string) $ctx['relation'] : 'initial',
            'company_id'     => $ctx['company_id'] ?? null,
            'user_id'        => $ctx['user_id'] ?? null,
            'purpose'        => self::clip($ctx['purpose'] ?? null, 80),
            'feature'        => self::clip($ctx['feature'] ?? null, 60),
            'provider_id'    => $ctx['provider_id'] ?? null,
            'model_id'       => $ctx['model_id'] ?? null,
            'model_name'     => self::clip($ctx['model_name'] ?? null, 191),
            'status'         => 'reserved',
            'cost_micro'     => null,
            'cost_source'    => AiCost::UNKNOWN,
            'currency'       => (string) ($ctx['currency'] ?? AiCost::CURRENCY),
            'reserved_micro' => max(0, (int) ($ctx['reserved_micro'] ?? 0)),
            'estimate_micro' => isset($ctx['estimate_micro']) ? max(0, (int) $ctx['estimate_micro']) : null,
            'holds'          => ($ctx['holds'] ?? []) === [] ? null : array_values((array) $ctx['holds']),
            'budget_id'      => $ctx['budget_id'] ?? null,
            'period_key'     => self::clip($ctx['period_key'] ?? null, 24),
            'started_at'     => now(),
        ]);
        // معرّفُ الصفّ نفسُه هو معرّفُ النداء عند البوّابة، ويُكتب قبل النداء: مسارٌ يموت في وسطه تُعرف كلفتُه بعد (C-006)
        if (self::tracksBills() && ($ctx['call'] ?? true)) $e->forceFill(['call_id' => $e->id]);
        if (($ctx['route'] ?? []) !== [] && self::tracksRoute()) $e->route = array_values((array) $ctx['route']);
        if (($ctx['work'] ?? []) !== [] && self::tracksWork()) $e->forceFill(array_intersect_key((array) $ctx['work'], array_flip(self::WORK)));
        $e->save();

        return $e;
    }

    /** أوصلت هجرةُ أسباب التخطّي (C-009)؟ */
    public static function tracksRoute(): bool
    {
        return SchemaCache::hasColumn('ai_usage_events', 'route');
    }

    /**
     * **يُغلق صفّاً بنجاح** — بكلفةٍ موسومةٍ بمصدرِها.
     *
     * **ولا يُحوَّل مجهولٌ إلى صفر:** `cost_micro` تبقى `null` و`cost_source`
     * تقول `unknown`، فتقرأ الشاشةُ «—» لا «٠٫٠٠».
     */
    public static function succeed(AiUsageEvent $e, array $settled, int $ms,
                                   ?int $httpStatus = 200, array $diag = []): AiUsageEvent
    {
        $t = (array) ($settled['tokens'] ?? []);
        self::diagnose($e, $diag);

        $e->forceFill([
            'status'        => 'ok',
            'failure'       => null,
            'cause'         => null,
            'http_status'   => $httpStatus,
            'input_tokens'  => $t['in']     ?? null,
            'output_tokens' => $t['out']    ?? null,
            'total_tokens'  => $t['total']  ?? self::sum($t['in'] ?? null, $t['out'] ?? null),
            'cached_tokens' => $t['cached'] ?? null,
            'cost_micro'    => $settled['micro'] ?? null,
            'cost_source'   => (string) ($settled['source'] ?? AiCost::UNKNOWN),
            'latency_ms'    => max(0, $ms),
            'settled_at'    => now(),
        ])->save();

        return $e;
    }

    /**
     * **يُغلق صفّاً بإخفاق** — **والمحاولةُ تبقى مُسجَّلةً لأنّها وقعت**.
     *
     * وطلبٌ فاشلٌ **لا يُحسَب كلفةَ نجاح**: `cost_source` يبقى `unknown` ما لم
     * يُبلِّغ المزوّدُ رقماً، فلا يُعَدّ إنفاقاً مؤكَّداً بينما هو ليس كذلك.
     * وبعضُ الإخفاقاتِ تُنفق فعلاً (ردٌّ بدأ ثمّ قُطع) وبعضُها لا (رفضُ
     * اعتماد) — **والسجلُّ يقول ما يعرف ولا يُخمّن**.
     */
    public static function fail(AiUsageEvent $e, ?string $failure, ?string $cause,
                                ?int $httpStatus, int $ms, array $settled = [],
                                array $diag = []): AiUsageEvent
    {
        $t = (array) ($settled['tokens'] ?? []);
        self::diagnose($e, $diag);

        $e->forceFill([
            'status'        => 'failed',
            'failure'       => self::clip($failure, 40),
            'cause'         => self::clip($cause, 32),
            'http_status'   => $httpStatus,
            'input_tokens'  => $t['in']    ?? null,
            'output_tokens' => $t['out']   ?? null,
            'total_tokens'  => $t['total'] ?? null,
            'cost_micro'    => $settled['micro'] ?? null,
            'cost_source'   => (string) ($settled['source'] ?? AiCost::UNKNOWN),
            'latency_ms'    => max(0, $ms),
            'settled_at'    => now(),
        ])->save();

        return $e;
    }

    /** **يُلغي صفّاً لم يقع نداؤه** — حُجز ثمّ تُرك، فلا كلفةَ ولا محاولة */
    public static function release(AiUsageEvent $e, ?string $why = null): AiUsageEvent
    {
        $e->forceFill([
            'status'     => 'released',
            'failure'    => self::clip($why, 40),
            'settled_at' => now(),
        ])->save();

        return $e;
    }

    /**
     * **تليمتري الدورةِ — تصنيفٌ وأرقامٌ لا محتوى** (قبولُ الإنتاج `92dbd557`).
     *
     * وثلاثُ محاولاتٍ مدفوعةٍ مضت خُمِّن سببُها بدل أن يُقرأ، لأنّ ما يلزم
     * التشخيصَ لم يكن يُسجَّل: سببُ الانتهاء، ورموزُ التفكير، والسقفُ
     * المُرسَل، واسمُ الأداةِ المطلوبة.
     *
     * **ولا وسائطَ أداةٍ ولا نصَّ**: الاسمُ من مفرداتٍ مغلقةٍ خمسٍ لا غير.
     */
    private static function diagnose(AiUsageEvent $e, array $diag): void
    {
        if ($diag === []) return;

        $tool = (string) ($diag['tool'] ?? '');

        $e->forceFill(array_filter([
            'finish_reason'     => self::clip($diag['finish'] ?? null, 40),
            'reasoning_tokens'  => isset($diag['reasoning']) ? max(0, (int) $diag['reasoning']) : null,
            'max_output_tokens' => isset($diag['max_output']) ? max(0, (int) $diag['max_output']) : null,
            'tool_requested'    => in_array($tool, \App\Support\Ai\Ask\AskTools::names(), true) ? $tool : null,
            // بوّابةٌ لا تأخذ معرّفَنا تردّ بمعرّفها هي، فبه تُطابَق كلفتُه
            'call_id'           => self::tracksBills() ? self::clip($diag['call'] ?? null, 120) : null,
        ], static fn ($v) => $v !== null));
    }

    /**
     * **المِقصُّ الدوريّ** — حجزٌ معلّقٌ فوق عمرِه يُفرَج عنه ويُوسَم `expired`.
     *
     * **ولولاه لَخُنقت ميزانيّةٌ سليمةٌ بمالٍ لم يُنفَق قطّ**: مسارٌ مات بين
     * الحجزِ والالتزامِ يترك الحجزَ قائماً إلى الأبد.
     *
     * @return int عددُ ما أُفرج عنه
     */
    public static function expireStale(?int $minutes = null): int
    {
        /*
         * **والمفتاحُ يُكتَب حرفيّاً هنا** — لا يُمرَّر متغيّراً.
         *
         * `SettingsCenterTest` يمسح `app/` على النمطِ `setting('<مفتاح>'`
         * ليُثبِت أنّ كلَّ مدخلٍ في شاشةِ الإعداداتِ **له قارئٌ حقيقيّ**، و
         * `SettingsModelTest` يقارن الافتراضيَّ المُعلَنَ بالوسيطِ الثاني
         * الحرفيّ. ومفتاحٌ يصل متغيّراً لا يراه المسحُ — **فتَعِد الشاشةُ بأثرٍ
         * لا دليلَ عليه**.
         *
         * **والأرضيّةُ الصلبةُ دقيقةٌ واحدة**: صفرٌ في الشاشةِ كان سيُفرج عن
         * حجزِ كلِّ طلبٍ لحظةَ وضعِه — فيُبطل السقفَ كلَّه بإدخالٍ واحد.
         */
        $ttl  = $minutes ?? max(1, (int) setting('ai.reservation_ttl_min', 15));
        $cut  = now()->subMinutes($ttl);
        $rows = AiUsageEvent::query()
            ->where('status', 'reserved')->whereNull('settled_at')
            ->where('started_at', '<', $cut)
            ->orderBy('started_at')->orderBy('id')
            ->limit(500)->get();

        $n = 0;
        foreach ($rows as $e) {
            $n += (int) DB::transaction(function () use ($e): bool {
                // تسويةٌ سبقتنا بين القراءةِ والإفراج؟ الصفُّ لها، ولا يُفرَج عن حجزٍ التُزم
                $won = AiUsageEvent::query()->whereKey($e->id)->where('status', 'reserved')->whereNull('settled_at')
                    ->update(['status' => 'expired', 'settled_at' => now()]) === 1;
                if ($won && ($holds = self::holdsNow((string) $e->id)) !== []) AiUsageEvent::query()->whereKey($e->id)->update(['holds' => json_encode(AiBudgets::expire($holds, $e->estimate_micro))]);

                return $won;
            });
        }

        return $n;
    }

    /** حجوزاتُ المحاولة كلُّها — والصفُّ الأقدمُ من عمودِ `holds` يُقرأ من أعمدةِ أوّلِ ميزانيّة @return list<array> */
    public static function holdsOf(object $e): array
    {
        if (is_array($e->holds)) return array_values($e->holds);
        if ($e->budget_id === null || $e->period_key === null) return [];

        return [['budget_id' => (string) $e->budget_id, 'period_key' => (string) $e->period_key, 'micro' => (int) $e->reserved_micro]];
    }

    /** كما هي في الدفتر الآن: سقفٌ وُضع بعد فتح النداء يُضاف إليها، فلا تُؤخذ من صفٍّ قُرئ قبله @return list<array<string, mixed>> */
    public static function holdsNow(string $id): array
    {
        return self::holdsOf(AiUsageEvent::query()->tap(fn ($q) => $q->lockForUpdate())->findOrFail($id));
    }

    /**
     * **من يُغلق المحاولةَ؟ واحدٌ لا غير.** تحديثٌ شرطيٌّ على صفِّ الدفتر:
     * `held` والحجزُ قائم · `late` وقد أُفرج عنه لطولِ الردّ · `null` سُوِّيت من قبل فلا يُحاسَب ثانية
     * (ومنه منتهٍ وصلت كلفتُه من البوّابة قبل جوابه).
     */
    public static function claim(AiUsageEvent $e): ?string
    {
        $row = fn (string $status) => AiUsageEvent::query()->whereKey($e->id)->where('status', $status);

        if ($row('reserved')->whereNull('settled_at')->update(['settled_at' => now()]) === 1) return 'held';
        if ($row('expired')->when(self::tracksBills(), fn (Builder $q) => $q->whereNull('billed_at'))->update(['status' => 'reserved']) === 1) return 'late';

        return null;
    }

    /**
     * ما سُوّي بتقديرٍ أو بلا رقم وقد تصل كلفتُه بعد: عُرف نداؤه عند البوّابة، ولم تُبلَّغ كلفتُه، ولم يُردَّ قبل النموذج
     *
     * @param  ?Builder<AiUsageEvent>  $q
     * @return Builder<AiUsageEvent>
     */
    public static function unbilled(?Builder $q = null): Builder
    {
        $q ??= AiUsageEvent::query();
        if (! self::tracksBills()) {
            $q->whereRaw('1 = 0');

            return $q;
        }
        $q->whereNotNull('call_id')->whereNull('billed_at')
            ->whereIn('status', ['ok', 'failed', 'expired'])->where('cost_source', '!=', AiCost::REPORTED)
            ->where(fn (Builder $w) => $w->whereNull('http_status')->orWhereNotIn('http_status', AiCost::TURNED_AWAY)
                ->orWhere('failure', AskFailures::CONTENT_FILTERED));

        return $q;
    }

    /**
     * **كلفةٌ وصلت بعد التسوية تُكتب مرّةً واحدة** — يُحجز الصفُّ بتحديثٍ شرطيٍّ ثم يُقرأ، فجولتان معاً لا تحسبانها مرّتين.
     *
     * @return ?AiUsageEvent الصفُّ كما كان قبلها، أو `null` إن لم يكن ينتظر كلفة
     */
    public static function bill(AiUsageEvent $e, int $micro, ?int $tokens): ?AiUsageEvent
    {
        if (self::unbilled()->whereKey($e->id)->update(['billed_at' => now()]) !== 1) return null;

        $was = AiUsageEvent::query()->tap(fn ($q) => $q->lockForUpdate())->findOrFail($e->id);
        AiUsageEvent::query()->whereKey($e->id)->update([
            'cost_micro' => max(0, $micro), 'cost_source' => AiCost::REPORTED, 'total_tokens' => $was->total_tokens ?? $tokens]);

        return $was;
    }

    /**
     * **مجموعُ طلبٍ منطقيٍّ واحد** — بكلِّ محاولاتِه وعلاقتِها.
     *
     * **والمصدرُ الأضعفُ يحكم المجموع**: مجموعٌ فيه رقمٌ مُبلَّغٌ وآخرُ مجهولٌ
     * ليس «مُبلَّغاً»، **وليس صفراً عن المجهول** — بل مجموعُ ما عُرف مع عدِّ
     * ما لم يُعرَف.
     *
     * @return array{attempts:int, ok:int, failed:int, cost_micro:?int, cost_source:string,
     *               unknown:int, tokens:int}
     */
    public static function summarize(string $requestId): array
    {
        $rows = AiUsageEvent::query()
            ->where('request_id', $requestId)
            ->orderBy('started_at')->orderBy('id')->get();

        $cost = null; $unknown = 0; $tokens = 0; $ok = 0; $failed = 0;
        $sources = [];

        foreach ($rows as $r) {
            if ((string) $r->status === 'ok')     $ok++;
            if ((string) $r->status === 'failed') $failed++;
            $tokens += (int) ($r->total_tokens ?? 0);

            if ($r->cost_micro === null) {
                // **المجهولُ يُعَدّ ولا يُجمَع** — فلا يصير صفراً في الطريق
                if (in_array((string) $r->status, ['ok', 'failed'], true)) $unknown++;
                continue;
            }

            $cost = (int) ($cost ?? 0) + (int) $r->cost_micro;
            $sources[] = (string) $r->cost_source;
        }

        return [
            'attempts'    => $rows->count(),
            'ok'          => $ok,
            'failed'      => $failed,
            'cost_micro'  => $cost,
            'cost_source' => $unknown > 0 || $sources === []
                ? AiCost::UNKNOWN
                : AiCost::weakest(...$sources),
            'unknown'     => $unknown,
            'tokens'      => $tokens,
        ];
    }

    private static function sum(?int $a, ?int $b): ?int
    {
        return ($a === null && $b === null) ? null : (int) $a + (int) $b;
    }

    private static function clip(mixed $v, int $len): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : mb_substr($s, 0, $len);
    }
}
