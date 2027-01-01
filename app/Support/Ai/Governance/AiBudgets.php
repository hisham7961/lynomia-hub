<?php

namespace App\Support\Ai\Governance;

use App\Models\AiBudget;
use App\Models\AiBudgetPeriod;
use App\Models\AiUsageEvent;
use Illuminate\Support\Facades\DB;
use App\Support\Ai\Ask\AskFailures;

/**
 * **الميزانيّاتُ والحصص — حجزٌ ثمّ التزامٌ أو إفراج** (المرحلة ٤ · P4-W4).
 *
 * ── **لماذا لا يكفي «افحص ثمّ ولّد ثمّ زِد»؟** ──
 *
 * لأنّه **يُنفق فوقَ السقفِ بالبناء**، لا بسوءِ حظّ. طلبان متزامنان عند حافّةِ
 * الميزانيّة: كلاهما يقرأ «بقي دولار»، وكلاهما يرى أنّ دولاراً يكفي، فيُنفَق
 * دولاران. والفجوةُ ليست ميكروثانية: **بين الفحصِ والزيادةِ رحلةُ شبكةٍ
 * كاملةٌ إلى مزوّدٍ خارجيّ** — ثوانٍ يمرّ فيها عشراتُ الطلبات.
 *
 * ── **والحلُّ: القاعدةُ هي الحكَم، بجملةٍ واحدةٍ لا بجملتين** ──
 *
 * ```sql
 * UPDATE ai_budget_periods
 *    SET reserved_micro = reserved_micro + :est, requests = requests + 1
 *  WHERE id = :id AND spent_micro + reserved_micro + :est <= :limit
 * ```
 *
 * الشرطُ والزيادةُ **في عبارةٍ ذرّيّةٍ واحدة**، فالقاعدةُ تُسلسِلها حتماً.
 * ومن أعادت جملتُه صفّاً مُعدَّلاً فاز، ومن أعادت صفراً مُنع — **ولا نافذةَ
 * بينهما أصلاً**.
 *
 * **ولمَ لا `SELECT … FOR UPDATE`؟** لأنّ SQLite لا تعرفه، فكان الحارسُ
 * سيُختبَر على محرّكٍ ويعمل على آخر. **ولا قفلٌ في التطبيق** (`Cache::lock`)
 * لأنّه يسقط مع أوّلِ عامِلٍ ثانٍ أو خادمٍ ثانٍ — وهو بالضبطِ الحالُ التي
 * بُني لها.
 *
 * ── **ودورةُ الحياةِ ثلاثيّةٌ لا ثنائيّة** ──
 *
 * ```
 * reserve ──┬── commit   (وقع نداءٌ: يُنقَص الحجزُ ويُضاف المُنفَق)
 *           ├── release  (لم يقع نداءٌ: يُنقَص الحجزُ ويُردّ عدُّ الطلب)
 *           └── expire   (مات المسارُ بينهما: مِقصٌّ دوريٌّ يُفرج)
 * ```
 *
 * **والانتهاءُ ليس ترفاً:** مهلةٌ تنقضي أو عمليّةٌ تموت بين الحجزِ والالتزامِ
 * تترك حجزاً معلّقاً إلى الأبد، **فتُخنَق الميزانيّةُ بمالٍ لم يُنفَق قطّ**.
 *
 * ── **والمجهولُ لا يمرّ تحت سقفٍ مفروض** ──
 *
 * قاعدةُ `AiRouting::withinBudget` نفسُها في موضعِ المال: تقديرٌ `null` مع
 * سقفٍ قائمٍ **يُرَدّ**، لأنّ تمريرَ ما لا يُقاس يُبطل السقفَ في صمت.
 */
final class AiBudgets
{
    public const PERIODS = ['daily', 'monthly', 'total'];
    public const SCOPES  = ['global', 'company', 'user', 'role', 'purpose', 'office', 'order', 'research'];

    /** كما تُقرأ على الشاشة */
    public const SCOPE_WORDS = ['global' => 'كل الذكاء', 'company' => 'شركة', 'user' => 'مستخدم', 'role' => 'دور', 'purpose' => 'غرض', 'office' => 'مكتب موظفين رقميين', 'order' => 'مهمة بيد موظف رقمي', 'research' => 'خطة استراتيجية'];

    /** (C-003) نطاقاتُ العمل ومفتاحُ كلٍّ منها في سياق النداء: مكتبٌ من الموظفين الرقميين، ومهمّةٌ بعينها، ودراسةٌ بعينها. يكتبها الخادمُ من السجلّ */
    public const OF_WORK = ['office' => 'office_id', 'order' => 'order_id', 'research' => 'research_id'];

    /** حجزُ غيرِنا هو ما ملأها لا إنفاق: يُسأل بعد هذه الدقائق */
    public const HELD_MINUTES = 10;

    /** شكلُ نتيجةِ الحجزِ — لا شكلَ يُخترَع في مُستدعٍ */
    public const SHAPE = ['ok', 'code', 'why', 'budget_id', 'period_key', 'reserved_micro'];

    /** عمرُ الحجزِ المعلّقِ قبل أن يُفرَج عنه قسراً (دقائق) */
    public const RESERVATION_TTL_MIN = 15;

    /**
     * **الميزانيّاتُ التي تحكم هذا الطلب** — واحدةٌ أو أكثرُ أو لا شيء.
     *
     * وترتيبُها **حتميّ**: بالنطاقِ ثمّ بالمفتاح. فرسالةُ «أيُّ ميزانيّةٍ
     * منعتك» يجب أن تكون هي هي على كلِّ محرّك.
     *
     * @return list<AiBudget>
     */
    public static function governing(array $ctx): array
    {
        $userId    = (string) ($ctx['user_id'] ?? '');
        $roleId    = (string) ($ctx['role_id'] ?? '');
        $companyId = (string) ($ctx['company_id'] ?? '');
        $purpose   = (string) ($ctx['purpose'] ?? '');
        $work      = array_map(static fn (string $key) => (string) ($ctx[$key] ?? ''), self::OF_WORK);

        return array_values(AiBudget::query()
            ->where('enabled', true)
            // سقوفُ الأعمال كثيرة (سقفٌ لكلِّ مهمّة): يُقرأ منها ما يعني هذا النداءَ وحدَه
            ->where(static function ($q) use ($work) {
                $q->whereNotIn('scope_type', array_keys($work));
                foreach (array_filter($work, 'filled') as $type => $id) $q->orWhere(static fn ($w) => $w->where('scope_type', $type)->where('scope_id', $id));
            })
            ->orderBy('scope_type')->orderBy('key')->orderBy('id')
            ->get()
            ->filter(static fn ($b) => match ((string) $b->scope_type) {
                'global'  => true,
                'company' => $companyId !== '' && (string) $b->scope_id === $companyId,
                'user'    => $userId    !== '' && (string) $b->scope_id === $userId,
                'role'    => $roleId    !== '' && (string) $b->scope_id === $roleId,
                'purpose' => $purpose   !== '' && (string) $b->scope_id === $purpose,
                default   => ($work[(string) $b->scope_type] ?? '') !== '' && (string) $b->scope_id === $work[(string) $b->scope_type],
            })->all());
    }

    /**
     * **مفتاحُ الفترةِ الحاليّة** — و`total` فترةٌ واحدةٌ لا تنقضي.
     *
     * والتاريخُ يُقرأ من `now()` فيطيع `Carbon::setTestNow` في الاختبار — فلا
     * يُختبَر انقضاءُ فترةٍ بانتظارِ منتصفِ الليل.
     */
    public static function periodKey(string $period, ?\DateTimeInterface $at = null): string
    {
        $t = $at ? \Illuminate\Support\Carbon::instance($at) : now();

        return match ($period) {
            'daily'   => $t->format('Y-m-d'),
            'monthly' => $t->format('Y-m'),
            default   => 'total',
        };
    }

    /** صفُّ الفترةِ — يُنشَأ إن لم يكن، **وسباقُ الإنشاءِ لا يُسقط الطلب** */
    public static function periodRow(AiBudget $b): AiBudgetPeriod
    {
        // محفظةٌ لها مفتاحُها وما أُنفق قبل أن تُفتح (`purse`)
        $key = (string) ($b->getAttributes()['purse_key'] ?? self::periodKey((string) $b->period));

        try {
            return AiBudgetPeriod::firstOrCreate(
                ['budget_id' => (string) $b->id, 'period_key' => $key],
                ['opened_at' => now(), 'spent_micro' => (int) ($b->getAttributes()['purse_spent'] ?? 0)]);
        } catch (\Illuminate\Database\QueryException $e) {
            /*
             * **سبق طلبٌ متزامنٌ إلى الإنشاء** فاصطدم القيدُ الفريد. وهذا
             * **نجاحٌ لا عطل**: الصفُّ موجودٌ الآن وهو ما أردناه. والقراءةُ
             * بعدَه تُعيده. ولو رُفع الاستثناءُ لَسقط طلبٌ سليمٌ لأنّ آخرَ
             * سبقه بميلي‑ثانية.
             */
            $row = AiBudgetPeriod::query()
                ->where('budget_id', (string) $b->id)->where('period_key', $key)->orderBy('id')->first();

            if ($row === null) throw $e;

            return $row;
        }
    }

    /**
     * (C-063) **محفظةُ عملٍ بعينه**: سقفٌ من شروطه لا من شاشة الميزانيّات، يُحجز عليه بالجملة نفسها وفي العدّاد نفسه.
     * لا يُحفظ لها تعريف. و`$spent` ما أُنفق قبل أن يُفتح عدّادُها.
     */
    public static function purse(string $id, string $key, string $label, int $limitMicro, int $spent, string $period = 'total'): AiBudget
    {
        return (new AiBudget)->forceFill(['id' => $id, 'label' => $label, 'scope_type' => 'purse', 'period' => $period, 'limit_micro' => $limitMicro,
            'enforce' => true, 'enabled' => true, 'purse_key' => $key, 'purse_spent' => max(0, $spent)]);
    }

    /**
     * **حجزٌ على كلِّ ميزانيّةٍ حاكمة** — وكلُّها أو لا شيء. و`$ctx['purses']` محافظُ العمل معها (`purse`).
     *
     * **والتراجعُ عند أوّلِ رفضٍ لازم**: لو حُجز على الأولى ثمّ رُفضت الثانية
     * ولم يُفرَج عن الأولى، لَبقي مالٌ محجوزاً لطلبٍ لن يقع — وتراكمُه يَخنق
     * ميزانيّةً سليمةً بلا إنفاقٍ واحد.
     *
     * @param  ?int  $estimateMicro  `null` = كلفةٌ لا تُقدَّر
     * @return array{ok:bool, code:?string, why:?string, holds:list<array{budget_id:string, period_key:string, micro:int}>, retry_at?:?\Carbon\CarbonInterface} `retry_at` متى يُعاد السؤال: لا يُذكر لما لا يتّسع له السقفُ أبداً
     */
    public static function reserve(array $ctx, ?int $estimateMicro, int $estTokens = 0): array
    {
        $holds = [];

        foreach ([...self::governing($ctx), ...array_values((array) ($ctx['purses'] ?? []))] as $b) {
            $enforce = (bool) $b->enforce;
            $row     = self::periodRow($b);

            /*
             * **ومجهولُ الكلفةِ لا يمرّ تحت سقفِ مالٍ مفروض.**
             *
             * `null` ليست صفراً بل «لا نعرف كم يكلّف»، وتمريرُها تحت سقفٍ
             * وُضع عمداً يُبطل السقفَ — وهي قاعدةُ `Tri` ① في موضعِ المال.
             * وبلا سقفِ مالٍ لا شيءَ يُقاس، فتمرّ ويُعَدّ مجهولُها.
             */
            if ($enforce && $b->limit_micro !== null && $estimateMicro === null) {
                self::releaseAll($holds);

                return self::deny(AskFailures::BUDGET_EXCEEDED,
                    'كلفةُ هذا الطلبِ لا تُقدَّر — وميزانيّةُ «' . $b->label
                    . '» مفروضةٌ بسقفِ مال، والمجهولُ لا يمرّ تحتَه', (string) $b->scope_type);
            }

            $micro = max(0, (int) ($estimateMicro ?? 0));

            if (! $enforce) {
                // **مراقبةٌ بلا منع** — تُحجَز وتُحسَب ولا تُرَدّ
                self::bump($row, $micro, +1);
                $holds[] = ['budget_id' => (string) $b->id,
                            'period_key' => (string) $row->period_key, 'micro' => $micro];
                continue;
            }

            [$won, $blocked] = self::tryReserve($b, $row, $micro, $estTokens);

            // حجزٌ مات مسارُه لا يمنع طلباً حيّاً: يُفرَج عنه الآن ويُعاد الحكمُ مرّةً واحدة
            if (! $won && AiLedger::expireStale() > 0) {
                [$won, $blocked] = self::tryReserve($b, $row, $micro, $estTokens);
            }

            if (! $won) {
                self::releaseAll($holds);

                return self::deny(
                    $blocked === 'money' ? AskFailures::BUDGET_EXCEEDED : AskFailures::QUOTA_EXCEEDED,
                    self::blockWhy($b, $blocked), (string) $b->scope_type, self::again($b, $row, $blocked, $micro, $estTokens));
            }

            $holds[] = ['budget_id' => (string) $b->id,
                        'period_key' => (string) $row->period_key, 'micro' => $micro];
        }

        return ['ok' => true, 'code' => null, 'why' => null, 'holds' => $holds];
    }

    /**
     * **الالتزام** — وقع نداءٌ فعلاً: يُنقَص الحجزُ ويُضاف ما أُنفق.
     *
     * **وعدُّ الطلبِ لا يُردّ** ولو فشل النداء: محاولةٌ بلغت المزوّدَ محاولةٌ
     * وقعت، وحصّةٌ تتجاهل المحاولاتِ الفاشلةَ تُشجّع على إغراقِ المزوّدِ بطلباتٍ
     * ساقطةٍ بلا حساب.
     *
     * **و`null` لا تُنزل صفراً:** يُنفَق ما حُجز (التقدير) ويُعَدّ الحدثُ «بلا كلفةٍ مُقاسة».
     *
     * @param  list<array{budget_id:string, period_key:string, micro:int}>  $holds
     * @param  bool  $measured  أكلفةٌ أبلغتها البوّابةُ أو حُسبت من رموزٍ حقيقيّة؟
     * @param  bool  $held      أما زال الحجزُ قائماً؟ `false` = أُفرج عنه لتأخّرِ الردّ، فيُعاد عدُّ طلبِه ولا يُخصم حجز
     */
    public static function commit(array $holds, ?int $actualMicro, int $tokens = 0,
                                  bool $measured = true, bool $held = true): void
    {
        $unknown = $actualMicro === null || ! $measured ? 1 : 0;

        foreach ($holds as $h) {
            $spent = max(0, (int) ($actualMicro ?? $h['micro'] ?? 0));
            // حُسب بتقديره يومَ انتهى حجزُه: يُصحَّح الفرقُ وحدَه
            if (! $held && ! empty($h['kept'])) {
                self::rebill([$h], 0, $spent, $tokens, $unknown === 0, true);
                continue;
            }
            $micro = $held ? max(0, (int) ($h['micro'] ?? 0)) : 0;

            DB::update(
                'UPDATE ai_budget_periods
                    SET reserved_micro = CASE WHEN reserved_micro >= ? THEN reserved_micro - ? ELSE 0 END,
                        spent_micro = spent_micro + ?,
                        tokens = tokens + ?,
                        requests = requests + ?,
                        unknown_cost_events = unknown_cost_events + ?,
                        updated_at = ?
                  WHERE budget_id = ? AND period_key = ?',
                [$micro, $micro, $spent, max(0, $tokens), $held ? 0 : 1, $unknown, now(),
                 (string) $h['budget_id'], (string) $h['period_key']]);
        }
    }

    /**
     * **فرقُ كلفةٍ وصلت بعد الالتزام** (C-006) — على كلِّ ما حُجز عليه، وفي فترةِ النداء لا فترةِ اليوم.
     *
     * @param  bool  $unknown  أعُدّ من قبل «بلا كلفةٍ مُقاسة»؟ فيُنقَص عددُها
     * @param  bool  $counted  أحُسب طلباً من قبل؟ المنتهي حجزُه رُدّ عدُّه، فيُعاد مع كلفته
     *
     * وما بقي محسوباً بتقديره بعد انتهاء حجزه (`kept`) يُصحَّح من تقديره هو، وطلبُه معدود.
     */
    public static function rebill(array $holds, int $was, int $now, int $tokens, bool $unknown, bool $counted): void
    {
        [$wasAll, $unknownAll, $countedAll] = [$was, $unknown, $counted];
        foreach ($holds as $h) {
            [$was, $unknown, $counted] = empty($h['kept']) ? [$wasAll, $unknownAll, $countedAll] : [max(0, (int) ($h['micro'] ?? 0)), $unknownAll || ! $countedAll, true];
            DB::update(
                'UPDATE ai_budget_periods
                    SET spent_micro = CASE WHEN spent_micro + ? >= ? THEN spent_micro + ? - ? ELSE 0 END,
                        tokens = tokens + ?,
                        requests = requests + ?,
                        unknown_cost_events = CASE WHEN unknown_cost_events >= ? THEN unknown_cost_events - ? ELSE 0 END,
                        updated_at = ?
                  WHERE budget_id = ? AND period_key = ?',
                [$now, $was, $now, $was, max(0, $tokens), $counted ? 0 : 1, (int) $unknown, (int) $unknown, now(),
                 (string) $h['budget_id'], (string) $h['period_key']]);
        }
    }

    /**
     * **انتهاءُ حجزٍ مات مسارُه.** لا يُعرف أوصل نداؤه أم لا. سقوفُ الذكاء العامّة يُفرَج عنها فلا يخنقها مالٌ لم يُنفَق، وسقفُ عملٍ بعينه
     * (مهمّةٌ ومكتبٌ ودراسةٌ ومحفظةُ جولة) يبقى محسوباً بتقديره: من يعيد العملَ لا يدفع مرّتين تحت سقفٍ يسع واحدة. وكلفتُه إن وصلت صحّحته.
     *
     * @param  list<array<string, mixed>>  $holds
     * @param  ?int  $likely  تقديرُ ما كلّف، وقد يكون أقلَّ من المحجوز
     * @return list<array<string, mixed>> الحجوزاتُ وقد وُسم ما بقي منها محسوباً (`kept`)
     */
    public static function expire(array $holds, ?int $likely = null): array
    {
        $wide = AiBudget::query()->tap(static fn ($q) => $q->whereIn('id', array_column($holds, 'budget_id'))->whereNotIn('scope_type', array_keys(self::OF_WORK)))->orderBy('id')->pluck('id')->map(strval(...))->flip();
        $out = [];
        foreach ($holds as $h) {
            if ($wide->has((string) $h['budget_id'])) self::releaseAll([$h]);
            else self::commit([$h], $likely, 0, false);
            $out[] = $wide->has((string) $h['budget_id']) ? $h : ['kept' => true] + ($likely === null ? [] : ['micro' => $likely]) + $h;
        }

        return $out;
    }

    /**
     * **ما على سقف المهمّة هو دفترُ نداءاتها، متى وُضع السقف.** كلُّ نداءٍ لها لا يحمله بعد (سبق وضعَه، أو وقع وهو معطّل) يُضاف إليه مرّةً
     * ويُكتب في حجوزاته، فجوابُه وفاتورتُه وانتهاؤه تبلغ السقفَ بعد ذلك كغيره. وما يحمله لا يُمسّ، فلا يُحسب نداءٌ مرّتين.
     *
     * يُقفل النداءُ قبل العدّاد، كما تفعل التسوية.
     */
    public static function adopt(AiBudget $b): void
    {
        if ($b->scope_type !== 'order' || ! $b->enabled || $b->trashed() || ! AiLedger::tracksWork()) return;
        DB::transaction(static function () use ($b): void {
            $id = (string) $b->id;
            $key = self::periodKey((string) $b->period);
            $add = ['reserved_micro' => 0, 'spent_micro' => 0, 'tokens' => 0, 'requests' => 0, 'unknown_cost_events' => 0];
            $calls = AiUsageEvent::query()->tap(static fn ($q) => $q->where('order_id', $b->scope_id)->where('status', '!=', 'released')->orderBy('id')->lockForUpdate())->get();
            foreach ($calls as $e) {
                $holds = AiLedger::holdsOf($e);
                if (in_array($id, array_column($holds, 'budget_id'), true) || self::periodKey((string) $b->period, $e->started_at ?? $e->created_at) !== $key) continue;
                $guess = max(0, (int) ($e->estimate_micro ?? $e->reserved_micro));
                $open = $e->status === 'reserved';
                $away = $e->status === 'failed' && AiCost::turnedAway($e->http_status, $e->failure);
                $add['requests']++;
                $add['tokens'] += (int) $e->total_tokens;
                $add[$open ? 'reserved_micro' : 'spent_micro'] += $open ? $guess : (int) ($e->cost_micro ?? ($away ? 0 : $guess));
                $add['unknown_cost_events'] += (int) (! $open && ! AiCost::isActual((string) $e->cost_source));
                $holds[] = ['budget_id' => $id, 'period_key' => $key, 'micro' => $guess] + ($e->status === 'expired' ? ['kept' => true] : []);
                AiUsageEvent::query()->whereKey($e->id)->update(['holds' => json_encode($holds)]);
            }
            $row = self::periodRow($b);
            if ($add['requests'] > 0) AiBudgetPeriod::query()->whereKey($row->id)->incrementEach($add);
        });
    }

    /** سقفٌ وُضع للمهمّة بين حجز ندائها وفتح صفِّه في الدفتر: القراءةُ تنتظر من يكتبه */
    public static function catchUp(AiUsageEvent $e): void
    {
        if (! AiLedger::tracksWork() || blank($e->order_id)) return;
        $has = array_column(AiLedger::holdsOf($e), 'budget_id');
        $caps = AiBudget::query()->tap(static fn ($q) => $q->where('scope_type', 'order')->where('scope_id', $e->order_id)->where('enabled', true)->whereNotIn('id', $has)->orderBy('id')->sharedLock())->get();
        foreach ($caps as $b) self::adopt($b);
    }

    /** ما بقي محسوباً بعد انتهاء حجزه وتبيّن أن نداءه لم يقع @param list<array<string, mixed>> $holds */
    public static function forget(array $holds): void
    {
        foreach (array_filter($holds, static fn (array $h) => ! empty($h['kept'])) as $h) {
            self::rebill([$h], 0, 0, 0, true, true);
            self::releaseAll([['micro' => 0] + $h]);
        }
    }

    /** **الإفراج** — لم يقع نداءٌ: يُنقَص الحجزُ **ويُردّ عدُّ الطلب** */
    public static function releaseAll(array $holds): void
    {
        foreach ($holds as $h) {
            $micro = max(0, (int) ($h['micro'] ?? 0));

            DB::update(
                'UPDATE ai_budget_periods
                    SET reserved_micro = CASE WHEN reserved_micro >= ? THEN reserved_micro - ? ELSE 0 END,
                        requests = CASE WHEN requests > 0 THEN requests - 1 ELSE 0 END,
                        updated_at = ?
                  WHERE budget_id = ? AND period_key = ?',
                [$micro, $micro, now(), (string) $h['budget_id'], (string) $h['period_key']]);
        }
    }

    /**
     * **حالةُ ميزانيّةٍ للعرض** — و**المجهولُ يُعرَض عدداً لا يُطوى في الصفر**.
     *
     * @return array{limit_micro:?int, spent_micro:int, reserved_micro:int, available_micro:?int,
     *               requests:int, tokens:int, unknown_cost_events:int, period_key:string, pct:?int}
     */
    public static function status(AiBudget $b): array
    {
        $row  = self::periodRow($b);
        $lim  = $b->limit_micro === null ? null : (int) $b->limit_micro;
        $used = (int) $row->spent_micro + (int) $row->reserved_micro;

        return [
            'limit_micro'         => $lim,
            'spent_micro'         => (int) $row->spent_micro,
            'reserved_micro'      => (int) $row->reserved_micro,
            'available_micro'     => $lim === null ? null : max(0, $lim - $used),
            'requests'            => (int) $row->requests,
            'tokens'              => (int) $row->tokens,
            'unknown_cost_events' => (int) $row->unknown_cost_events,
            'period_key'          => (string) $row->period_key,
            'pct'                 => ($lim === null || $lim <= 0) ? null
                : (int) min(100, (int) floor($used * 100 / $lim)),
        ];
    }

    // ── الداخل ────────────────────────────────────────────────────────

    /**
     * **الجملةُ الذرّيّة** — وعليها يقوم الحارسُ كلُّه.
     *
     * @return array{0:bool, 1:?string}  فاز؟ وإن لا، فأيُّ سقفٍ منع
     */
    private static function tryReserve(AiBudget $b, AiBudgetPeriod $row, int $micro, int $tokens): array
    {
        $sql  = 'UPDATE ai_budget_periods
                    SET reserved_micro = reserved_micro + ?, requests = requests + 1, updated_at = ?
                  WHERE id = ?';
        $bind = [$micro, now(), (string) $row->id];

        if ($b->limit_micro !== null) {
            $sql   .= ' AND spent_micro + reserved_micro + ? <= ?';
            $bind[] = $micro;
            $bind[] = (int) $b->limit_micro;
        }
        if ($b->limit_requests !== null) {
            $sql   .= ' AND requests < ?';
            $bind[] = (int) $b->limit_requests;
        }
        if ($b->limit_tokens !== null) {
            $sql   .= ' AND tokens + ? <= ?';
            $bind[] = max(0, $tokens);
            $bind[] = (int) $b->limit_tokens;
        }

        if (DB::update($sql, $bind) === 1) return [true, null];

        /*
         * **ولماذا يُقرَأ الصفُّ بعد الرفضِ لا قبلَه؟**
         *
         * لأنّ القراءةَ هنا **للرسالةِ وحدَها** لا للقرار. القرارُ وقع في
         * الجملةِ أعلاه ذرّيّاً، وهذه قراءةٌ لاحقةٌ تقول «أيُّ سقفٍ منعك»
         * — وحتّى لو تغيّر الصفُّ بينهما لم يتغيّر أنّ الطلبَ مُنع.
         */
        $fresh = AiBudgetPeriod::query()->where('id', (string) $row->id)->first();
        if ($fresh === null) return [false, 'money'];

        if ($b->limit_requests !== null && (int) $fresh->requests >= (int) $b->limit_requests) {
            return [false, 'requests'];
        }
        if ($b->limit_tokens !== null && (int) $fresh->tokens + max(0, $tokens) > (int) $b->limit_tokens) {
            return [false, 'tokens'];
        }

        return [false, 'money'];
    }

    /** زيادةٌ بلا شرطٍ — لميزانيّةٍ «تراقب ولا تمنع» */
    private static function bump(AiBudgetPeriod $row, int $micro, int $requests): void
    {
        DB::update(
            'UPDATE ai_budget_periods
                SET reserved_micro = reserved_micro + ?, requests = requests + ?, updated_at = ?
              WHERE id = ?',
            [$micro, $requests, now(), (string) $row->id]);
    }

    private static function blockWhy(AiBudget $b, ?string $blocked): string
    {
        return match ($blocked) {
            'requests' => 'بلغت ميزانيّةُ «' . $b->label . '» سقفَ عددِ الطلباتِ لهذه الفترة',
            'tokens'   => 'بلغت ميزانيّةُ «' . $b->label . '» سقفَ الرموزِ لهذه الفترة',
            default    => 'بلغت ميزانيّةُ «' . $b->label . '» سقفَ الإنفاقِ لهذه الفترة',
        };
    }

    /** `scope` نطاقُ الميزانيّةِ التي منعت — فسقفُ شركةٍ لا يوقف جولةً لشركاتٍ أخرى */
    private static function deny(string $code, string $why, string $scope, ?\Carbon\CarbonInterface $again = null): array
    {
        return ['ok' => false, 'code' => $code, 'why' => $why, 'holds' => [], 'scope' => $scope, 'retry_at' => $again];
    }

    /**
     * (C-063) **متى يُعاد؟** ما ملأه حجزُ غيرِنا يُسأل بعد دقائق، وما أُنفق ينتظر الفترةَ التالية. وما لا يتّسع له السقفُ كلُّه لا يتّسع غداً: null.
     * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Costs/RunPurse.php
     */
    private static function again(AiBudget $b, AiBudgetPeriod $row, ?string $blocked, int $micro, int $tokens): ?\Carbon\CarbonInterface
    {
        if (match ($blocked) {
            'requests' => (int) $b->limit_requests < 1,
            'tokens'   => $tokens > (int) $b->limit_tokens,
            default    => $micro > (int) $b->limit_micro,
        }) return null;
        if ($blocked === 'money' && (int) AiBudgetPeriod::query()->whereKey($row->id)->value('spent_micro') + $micro <= (int) $b->limit_micro) return now()->addMinutes(self::HELD_MINUTES);

        return match ((string) $b->period) {
            'daily'   => now()->addDay()->startOfDay(),
            'monthly' => now()->addMonthNoOverflow()->startOfMonth(),
            default   => null,
        };
    }
}
