<?php

namespace App\Support\Insights\Planning;

use App\Models\Budget;
use App\Models\Company;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\BudgetReading;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Metrics\Planning\CashFloor;
use App\Support\Metrics\Planning\Levers;
use App\Support\Metrics\Planning\Track;
use App\Support\Metrics\Planning\Trials;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;

/**
 * «إلى أين نتجه»: هل نصل إلى الموازنة، ومتى يضيق النقد، وماذا لو. قارئٌ واحدٌ للويب والجوال و«اسأل Hub».
 *
 * وكلُّ قسمٍ بابُه بابُ مصدره: من يرى المبيعاتَ وحدَها يرى توقعَها، ولا يرى نقداً ولا موازنةً لا يملكهما.
 */
final class Outlook
{
    public const BUDGETS = 'planning.budgets';
    public const FORECAST = 'planning.forecast';

    /** @return array<string, string> شركاتٌ فُعّل لها أحدُهما ويقرأ هذا الحسابُ من أرقامها شيئاً */
    public static function companies(?User $u, ?string $only = null): array
    {
        if ($u === null) return [];
        $only = $only === null ? null : [$only];
        $ids = array_values(array_unique([...MirrorScope::hubCompanies($u, $only), ...MirrorScope::areaCompanies(Books::AREA, $u, $only)]));
        if ($ids === []) return [];
        $on = [...CompanyFeatures::onlyEnabled(self::FORECAST, $ids), ...CompanyFeatures::onlyEnabled(self::BUDGETS, $ids)];

        return $on === [] ? [] : Company::query()->whereIn('id', $on)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /** لماذا لا يفتح هذا الحسابُ الشاشةَ أصلاً؟ */
    public static function denied(?User $u): ?string
    {
        return MirrorScope::denied($u);
    }

    /** الأرقامُ التي يقرأها في هذه الشركة @return array<string, string> */
    public static function bases(User $u, string $companyId): array
    {
        $out = [];
        if (MirrorScope::hubCompanies($u, [$companyId]) !== []) $out[Basis::SALES] = Basis::label(Basis::SALES);
        if (MirrorScope::areaCompanies(Books::AREA, $u, [$companyId]) !== []) foreach ([Basis::INCOME, Basis::EXPENSE, Basis::PROFIT] as $b) $out[$b] = Basis::label($b);

        return $out;
    }

    /** أيفتح هذا الحسابُ صفحةَ هذه الموازنة؟ بالشروط التي تسألها الصفحة */
    public static function opens(User $u, Budget $b): bool
    {
        $company = (string) $b->company_id;

        return $company !== '' && $b->basis !== null && $b->date_from !== null && isset(self::companies($u, $company)[$company]) && CompanyFeatures::on(self::BUDGETS, $company)
            && BudgetPlan::denied($u) === null && isset(self::bases($u, $company)[(string) $b->basis]) && BudgetPlan::isYear($b->date_from->format('Y-m'));
    }

    /**
     * @param  array<string, mixed>  $in  `basis` ومقابضُ التجربة كما وصلت
     * @return array<string, mixed>|null null = رقمٌ لا يقرؤه
     */
    public static function read(User $u, string $companyId, array $in = []): ?array
    {
        $bases = self::bases($u, $companyId);
        $basis = is_string($in['basis'] ?? null) && $in['basis'] !== '' ? $in['basis'] : (string) array_key_first($bases);
        if (! isset($bases[$basis])) return null;
        [$x, $bad] = self::levers($in);
        $ahead = CompanyFeatures::on(self::FORECAST, $companyId);
        $t = Track::for($u, $companyId, $basis);
        $reach = self::reach($u, $t, $ahead, $x);
        $cash = $ahead ? CashAhead::for($u, $companyId) : null;
        $now = $cash?->run();
        $trial = $x->isZero() || $cash === null || ! $cash->isOk() ? null : $cash->run($x);
        $currency = $reach['currency'] ?? $now['currency'] ?? null;

        return ['company' => $companyId, 'basis' => $basis, 'bases' => $bases, 'budgets_on' => CompanyFeatures::on(self::BUDGETS, $companyId), 'forecast_on' => $ahead, 'currency_label' => $currency === null ? null : CurrencyCode::label($currency),
            'reach' => $reach, 'cash' => $now, 'cash_trial' => $trial, 'kept' => $ahead ? SaidThen::of($u, $companyId, $basis, $now) : [], 'levers' => $x->toArray(), 'lever_words' => $x->isZero() ? [] : $x->inWords((string) $currency), 'lever_error' => $bad,
            'trials' => $ahead && $currency !== null ? Trials::of($u, $companyId, $currency) : [], 'can' => ['floor' => $now !== null && $now['state'] === 'ok' && CashFloor::maySet($u), 'write' => BudgetPlan::mayWrite($u, $companyId)],
            'verdict' => self::verdict($reach), 'cash_verdict' => $now === null ? null : self::cashVerdict($now), 'todo' => self::todo($reach, $now)];
    }

    /**
     * ما يُتابَع بمهمّةٍ من هذه الشاشة، وهو ما تعرضه وحدَه: إليه يقود `#followup` وزرُّ «اسأل Hub».
     *
     * @param  array<string, mixed>|null  $cash  ما حُسب للنقد في هذا الطلب
     * @return array<string, array<string, mixed>>
     */
    public static function follows(User $u, string $companyId, string $basis, ?array $cash = null): array
    {
        $out = [];
        if (CompanyFeatures::on(self::FORECAST, $companyId)) $out['cash'] = (new CashFollowUp($cash === null ? [] : [$companyId => $cash]))->state($u, $companyId);
        // الراصدُ يقترح للمصروف، والمهمّةُ تُعرض حيث تُقرأ أرقامُها
        if ($basis === Basis::EXPENSE && CompanyFeatures::on(self::BUDGETS, $companyId)) $out['budget'] = (new BudgetFollowUp())->state($u, $companyId);

        return array_filter($out, fn (array $f) => $f['task'] !== null || $f['draft'] !== null || $f['taken']);
    }

    /** @return array<string, mixed> */
    public static function reach(User $u, Track $t, bool $ahead, ?Levers $x = null, ?string $year = null): array
    {
        $year ??= BudgetPlan::yearOf($t->asOf ?? now()->toDateString());
        if (! CompanyFeatures::on(self::BUDGETS, $t->companyId)) return BudgetReading::of($t, null, $year, $ahead, 'موازنةُ المؤشّرات غيرُ مفعَّلةٍ لهذه الشركة', $x);

        return BudgetReading::for($u, $t, BudgetPlan::find($t->companyId, $t->basis, $year), $year, $ahead, $x);
    }

    /**
     * جوابُ «هل نصل؟» في جملة. والجوابُ القاطعُ مشروطٌ ببقاء الحال: المدى من أخطاء ما مضى، ولا يعرف ما يتبدّل بعدها.
     *
     * @param  array<string, mixed>  $r
     */
    public static function verdict(array $r): string
    {
        if ($r['state'] !== 'ok') return 'لا جواب: ' . $r['reason'];
        $cost = $r['basis'] === Basis::EXPENSE;
        if (! $r['budget']) return 'لا موازنةَ يُقاس عليها' . ($r['budget_reason'] === null ? '' : ': ' . $r['budget_reason']);
        $y = $r['year_end'];
        if ($y === null) return $r['year_reason'] ?? 'لا نتوقع نهايةَ السنة بعد: ' . ($r['forecast']['reason'] ?? 'التوقعُ غيرُ مفعَّلٍ لهذه الشركة');

        // وما حصل يميل منذ أشهرٍ إلى غير هذا الجواب: يُقال معه
        $lean = $r['forecast']['lean'] ?? null;
        $but = $lean === null || $lean['more'] === (($y['reach'] === 'yes') !== $cost) ? '' : '. لكن ' . BudgetReading::leans($lean);

        return match ($y['reach']) {
            'yes' => ($cost ? 'نبقى ضمن الموازنة إن بقي الحالُ كما كان، حتى في أعلى المدى' : 'نصل إلى الموازنة إن بقي الحالُ كما كان، حتى في أدنى المدى') . $but,
            'no' => ($cost ? 'نتجاوز الموازنة إن بقي الحالُ كما كان، حتى في أدنى المدى' : 'لا نصل إلى الموازنة إن بقي الحالُ كما كان، حتى في أعلى المدى') . $but,
            'maybe' => $cost ? 'قد نبقى ضمن الموازنة وقد نتجاوزها: هي داخل مدى التوقع' : 'قد نصل وقد لا نصل: الموازنةُ داخل مدى التوقع',
            'likely' => ($cost ? 'الأقربُ أن نبقى ضمن الموازنة' : 'الأقربُ أن نصل') . '، بلا مدىً يُقاس بعد',
            'unlikely' => ($cost ? 'الأقربُ أن نتجاوز الموازنة' : 'الأقربُ ألّا نصل') . '، بلا مدىً يُقاس بعد',
            'done' => $cost ? 'انتهت السنةُ ضمن الموازنة' : 'انتهت السنةُ وبلغنا الموازنة',
            default => $cost ? 'انتهت السنةُ وتجاوزنا الموازنة' : 'انتهت السنةُ دون الموازنة',
        };
    }

    /** جوابُ «متى يضيق النقد؟» في جملة @param array<string, mixed> $c */
    public static function cashVerdict(array $c): string
    {
        if ($c['state'] !== 'ok') return 'لا جواب: ' . $c['reason'];
        $limit = $c['floor'] === null ? 'الصفر' : 'الحدّ';
        if (($x = $c['expected']) === null) {
            return ($c['recorded']['below'] === null ? "ممّا هو مسجَّلٌ وحدَه لا ينزل النقدُ عن {$limit} في 13 أسبوعاً" : "ممّا هو مسجَّلٌ وحدَه ينزل النقدُ عن {$limit} في الأسبوع {$c['recorded']['below']['week']}") . '. ولم يُحسب ما سيُباع';
        }
        if ($x['below'] !== null) return "ينزل النقدُ عن {$limit} في الأسبوع {$x['below']['week']}، يومَ {$x['below']['day']}" . ($x['below_even_at_best'] ? '، حتى في أحسن المدى' : '، وقد لا ينزل في أحسن المدى');

        return "لا ينزل النقدُ عن {$limit} في 13 أسبوعاً" . ($x['may_below'] === null ? '' : "، لكنه قد ينزل في الأسبوع {$x['may_below']['week']} إن تأخّر التحصيلُ وقلّت المبيعات");
    }

    /** @param array<string, mixed> $in @return array{0: Levers, 1: ?string} */
    public static function levers(array $in): array
    {
        try {
            return [Levers::from($in), null];
        } catch (\InvalidArgumentException $e) {
            return [Levers::none(), $e->getMessage()];
        }
    }

    /**
     * «ماذا أفعل؟» — ما تقوله الأرقامُ نفسُها، لا نصيحةٌ عامّة. وكلُّ سطرٍ مفتاحُه وأرقامُه، والنصُّ عند العارض.
     *
     * @param  array<string, mixed>  $reach
     * @param  array<string, mixed>|null  $cash
     * @return list<array<string, mixed>>
     */
    private static function todo(array $reach, ?array $cash): array
    {
        $out = [];
        if ($cash !== null && $cash['state'] === 'ok') {
            $line = $cash['expected'] ?? $cash['recorded'];
            if ($line['short'] !== null) {
                // ما يحلّ قبل يوم الضيق: منه يُؤجَّل ومنه يُستعجل
                $due = ['receivable' => BigDecimal::zero(), 'payable' => BigDecimal::zero()];
                $before = $line['below']['week'] ?? 0;
                foreach ($cash['weeks'] as $w) foreach ($due as $k => $v) {
                    if ($k === 'payable' ? $w['week'] <= $before : $w['week'] > $before) $due[$k] = $v->plus($w['parts'][$k] ?? 0);
                }
                $out[] = ['key' => 'short', 'amount' => $line['short'], 'day' => $line['below']['day'], 'lowest_day' => $line['lowest']['day'], 'later' => (string) $due['receivable'], 'bills' => (string) $due['payable']->abs()];
            }
            if ($cash['stuck'] !== null) $out[] = ['key' => 'stuck'] + $cash['stuck'];
            if ($cash['floor'] === null) $out[] = ['key' => 'no_floor'];
            if ($cash['gaps'] !== []) $out[] = ['key' => 'gaps', 'count' => count($cash['gaps'])];
        }
        if (($reach['left']['monthly'] ?? null) !== null && ($reach['year_end']['reach'] ?? null) !== null && $reach['year_end']['reach'] !== 'yes') {
            $out[] = ['key' => 'pace'] + $reach['left'];
        }
        if ($reach['state'] === 'ok' && ! $reach['budget'] && $reach['budget_reason'] === null) $out[] = ['key' => 'no_budget'];

        return $out;
    }
}
