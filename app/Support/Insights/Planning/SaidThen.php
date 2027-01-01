<?php

namespace App\Support\Insights\Planning;

use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Metrics\Planning\History;
use App\Support\Metrics\Planning\Track;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **ماذا توقعنا، وماذا كان.** أوّلُ ما يقوله التوقعُ في كلِّ شهرٍ يُحفظ كما قيل ولا يُبدَّل، ثم يُقاس حين تمضي أيامُه. فإصابتُه
 * تُعرف ممّا قيل قبل أن يقع، لا من إعادة الحساب بعده. وما تعذّرت قراءتُه يبقى منتظراً ثم يُقال إنه لا يُعرف، ولا يُعدّ إصابةً.
 *
 * كلُّ رقمٍ يُقرأ هنا بحقِّ مصدره في يوم القراءة، كما في الشاشة نفسِها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Guard/{ForecastBook,HowTheGuardiansDid}.php
 */
final class SaidThen
{
    public const CASH = 'cash';

    private const TABLE = 'planning_said';

    /** المدى ⇒ [موضعُه في ناتج التوقع، اسمُه] */
    private const MONTHS = ['1m' => [1, 'الشهر التالي'], '3m' => [3, 'بعد ثلاثة أشهر']];

    private const WEEKS = ['4w' => [3, 'بعد 4 أسابيع'], '13w' => [12, 'بعد 13 أسبوعاً']];

    /** يُمهَل المصدرُ أن يصل، ثم إن لم يُقرأ بعد شهرين لم يُعرف */
    private const AFTER_DAYS = 3;

    private const GIVE_UP_DAYS = 60;

    /** بأقلَّ من هذا لا يُقال كم أصاب */
    public const ENOUGH = 3;

    private const SHOWN = 12;

    public static function areReady(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    /** للعمل اليوميّ: يحفظ ما لم يُحفظ هذا الشهر ويقيس ما مضى @return array{kept: int, checked: int, unknown: int} */
    public static function work(string $companyId): array
    {
        $none = ['kept' => 0, 'checked' => 0, 'unknown' => 0];

        return self::areReady() && CompanyFeatures::on(Outlook::FORECAST, $companyId) ? ['kept' => self::keep($companyId)] + self::measure($companyId) + $none : $none;
    }

    /**
     * @param  array<string, mixed>|null  $cash  ناتجُ `CashAhead::run` لهذا القارئ
     * @return list<array<string, mixed>> لكلِّ رقمٍ يقرؤه: كم أصاب، وما قيل وما كان
     */
    public static function of(User $u, string $companyId, string $basis, ?array $cash): array
    {
        if (! self::areReady() || ! CompanyFeatures::on(Outlook::FORECAST, $companyId)) return [];
        $what = isset(Outlook::bases($u, $companyId)[$basis]) ? [$basis] : [];
        // النقدُ يجمع ما قد لا يراه: يُقرأ ما قيل عنه حين يُقرأ هو
        if (($cash['state'] ?? null) === 'ok') $what[] = self::CASH;
        $out = [];
        foreach ($what as $w) {
            $rows = DB::table(self::TABLE)->where('company_id', $companyId)->where('what', $w)->orderByDesc('due_on')->orderByDesc('id')->limit(200)->get();
            if ($rows->isEmpty()) continue;
            $tried = $rows->filter(fn (object $r) => $r->state === 'checked' && $r->was_within !== null);
            $off = $rows->filter(fn (object $r) => $r->state === 'checked' && $r->off_percent !== null);
            $n = $tried->count();
            $in = $tried->filter(fn (object $r) => (bool) $r->was_within)->count();
            $mean = $off->count() < self::ENOUGH ? null : (string) $off->reduce(fn (BigDecimal $c, object $r) => $c->plus(BigDecimal::of($r->off_percent)->abs()), BigDecimal::zero())->dividedBy($off->count(), 1, RoundingMode::HalfUp);
            $out[] = ['what' => $w, 'label' => $w === self::CASH ? 'النقد' : Basis::label($w), 'tried' => $n, 'within' => $n < self::ENOUGH ? null : $in, 'mean_off' => $mean,
                'said' => $n < self::ENOUGH ? "مضت أيامُ {$n} ممّا قيل، ويلزم " . self::ENOUGH . ' ليُقال كم أصاب.' : "وقع {$in} من {$n} داخل المدى الذي قيل" . ($mean === null ? '.' : "، ومتوسطُ البعد {$mean}٪."),
                'rows' => $rows->take(self::SHOWN)->map(fn (object $r) => self::row($r))->values()->all()];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function row(object $r): array
    {
        $span = (self::MONTHS + self::WEEKS)[$r->span][1];
        $due = substr((string) $r->due_on, 0, 10);

        return ['for' => isset(self::MONTHS[$r->span]) ? substr($due, 0, 7) : $due, 'span' => $r->span, 'span_label' => $span, 'said_on' => substr((string) $r->said_on, 0, 10), 'currency' => $r->currency, 'currency_label' => CurrencyCode::label($r->currency), 'expected' => $r->expected, 'low' => $r->low, 'high' => $r->high,
            'state' => $r->state, 'actual' => $r->actual, 'off_percent' => $r->off_percent, 'within' => $r->was_within === null ? null : (bool) $r->was_within];
    }

    private static function keep(string $companyId): int
    {
        $month = now()->format('Y-m');
        $have = DB::table(self::TABLE)->where('company_id', $companyId)->where('said_month', $month)->orderBy('id')->get(['what', 'span'])->map(fn (object $r) => $r->what . '|' . $r->span)->flip()->all();
        $n = 0;
        $put = function (string $what, string $span, string $due, string $currency, string $expected, ?string $low, ?string $high) use ($companyId, $month, &$n) {
            // عاملان معاً: يبقى أوّلُ قول
            $n += DB::table(self::TABLE)->insertOrIgnore(['company_id' => $companyId, 'what' => $what, 'span' => $span, 'said_month' => $month, 'said_on' => now()->toDateString(), 'due_on' => $due, 'currency' => $currency, 'expected' => $expected, 'low' => $low, 'high' => $high, 'created_at' => now(), 'updated_at' => now()]);
        };
        foreach (array_keys(Basis::ALL) as $basis) {
            if (isset($have["{$basis}|1m"], $have["{$basis}|3m"])) continue;
            $t = Track::forCompany($companyId, $basis);
            $f = $t->isOk() && $t->whole ? $t->forecast(4) : null;
            if ($f === null || $f['state'] !== 'ok') continue;
            $text = fn (?BigDecimal $v) => $v === null ? null : Money::of($v, (string) $t->currency)->toString();
            foreach (self::MONTHS as $span => [$at]) if (! isset($have["{$basis}|{$span}"]) && isset($f['months'][$at])) {
                $m = $f['months'][$at];
                $put($basis, $span, $m['month'] . '-' . History::daysIn($m['month']), (string) $t->currency, (string) $text($m['value']), $text($m['low']), $text($m['high']));
            }
        }
        if (! isset($have['cash|4w'], $have['cash|13w'])) {
            $c = CashAhead::forCompany($companyId);
            $run = $c->isWhole() ? $c->run() : null;
            foreach (self::WEEKS as $span => [$at]) {
                $w = $run['weeks'][$at] ?? null;
                if ($w !== null && ($w['expected'] ?? null) !== null && ! isset($have["cash|{$span}"])) $put(self::CASH, $span, $w['to'], (string) $run['currency'], $w['expected'], $w['low'], $w['high']);
            }
        }

        return $n;
    }

    /** @return array{checked: int, unknown: int} */
    private static function measure(string $companyId): array
    {
        $out = ['checked' => 0, 'unknown' => 0];
        $due = DB::table(self::TABLE)->where('company_id', $companyId)->where('state', 'waiting')->where('due_on', '<=', today()->subDays(self::AFTER_DAYS)->toDateString())->orderBy('due_on')->orderBy('id')->limit(200)->get();
        $tracks = [];
        foreach ($due as $r) {
            $day = substr((string) $r->due_on, 0, 10);
            [$v, $currency] = $r->what === self::CASH ? self::cashOn($companyId, $day) : self::monthOf($tracks[$r->what] ??= Track::forCompany($companyId, $r->what), substr($day, 0, 7));
            if ($v === null || $currency !== $r->currency) {
                // عملةٌ تبدّلت لا تُقارن: تنتظر كغيرها ثم يُقال إنها لا تُعرف
                if (CarbonImmutable::parse($day)->addDays(self::GIVE_UP_DAYS)->toDateString() >= today()->toDateString()) continue;
                $out['unknown'] += DB::table(self::TABLE)->where('id', $r->id)->where('state', 'waiting')->update(['state' => 'unknown', 'checked_on' => today()->toDateString(), 'updated_at' => now()]);
                continue;
            }
            $said = BigDecimal::of($r->expected);
            $out['checked'] += DB::table(self::TABLE)->where('id', $r->id)->where('state', 'waiting')->update(['state' => 'checked', 'actual' => Money::of($v, $currency)->toString(), 'checked_on' => today()->toDateString(), 'updated_at' => now(),
                'off_percent' => $said->isZero() ? null : (string) $v->minus($said)->multipliedBy(100)->dividedBy($said->abs(), 1, RoundingMode::HalfUp),
                'was_within' => $r->low === null || $r->high === null ? null : $v->isGreaterThanOrEqualTo($r->low) && $v->isLessThanOrEqualTo($r->high)]);
        }

        return $out;
    }

    /** @return array{0: ?BigDecimal, 1: ?string} */
    private static function monthOf(Track $t, string $month): array
    {
        return $t->isOk() && $t->whole && $t->isOver($month) ? [$t->actual($month), $t->currency] : [null, null];
    }

    /** @return array{0: ?BigDecimal, 1: ?string} */
    private static function cashOn(string $companyId, string $day): array
    {
        $b = Books::forCompany($companyId);
        $w = $b->at('books', $day);
        if ($w->stop !== null || $w->held > 0 || ! $w->whole || $w->day() !== $day) return [null, null];
        $c = Cash::at($b, $day, 0);

        return $c['state'] === 'ok' && $c['total'] !== null ? [BigDecimal::of($c['total']), $b->currency] : [null, null];
    }
}
