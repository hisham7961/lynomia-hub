<?php

namespace App\Support\Insights\Duties;

use App\Models\Company;
use App\Models\WorkCalendar;
use Carbon\CarbonImmutable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Calendar/{WorkingDays,HolidayLists,DateStanding}.php
 *
 * **أيّامُ العمل لمواعيد الالتزامات وحدَها.** الأسبوعُ والعطلُ وقاعدةُ الانتقال كتبها المالك لشركته أو لبلدها، والأقربُ
 * يغلب. سنةٌ لم تُعلن قائمتُها مكتملةً لا يُجزم في يومٍ منها، والموعدُ يبقى كما كُتب. لا صلةَ له بالإجازات ولا الرواتب
 * (تقرأ `cost.weekend`).
 */
final class WorkDays
{
    public const WORKING = 'working';

    public const WEEKEND = 'weekend';

    public const HOLIDAY = 'holiday';

    public const UNKNOWN = 'unknown';

    public const AUDIT_ACTION = 'تقويم العمل';

    public const RULES = ['none' => 'يبقى في يومه', 'next' => 'إلى يوم العمل التالي', 'previous' => 'إلى يوم العمل السابق'];

    public const WEEK = [7 => 'الأحد', 1 => 'الإثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت'];

    /** أطولُ من أيّ عطلةٍ متّصلة، فلا يدور بحثٌ في قائمةٍ أخطأ كاتبُها */
    private const LOOK = 45;

    /**
     * @param  list<int>|null  $weekend
     * @param  array<string, string>  $off  اليومُ ⇒ اسمُ العطلة
     * @param  array<int, string>  $years  السنةُ المعلَنة ⇒ مرجعُها
     */
    public function __construct(public readonly ?array $weekend = null, public readonly ?string $rule = null, public readonly array $off = [], public readonly array $years = [])
    {
    }

    public static function forCompany(string $companyId): self
    {
        $country = trim((string) Company::query()->whereKey($companyId)->value('country'));
        $own = self::load(self::scope('company', $companyId));
        $wide = $country === '' ? null : self::load(self::scope('country', $country));
        [$off, $years] = [[], []];
        foreach (array_filter([$wide, $own]) as $c) {
            foreach ($c->daysOff as $d) $off[$d->day->toDateString()] = (string) $d->name;
            foreach ($c->years as $y) $years[(int) $y->year] = (string) $y->source;
        }

        return new self($own->weekend ?? $wide->weekend ?? null, $own->move_rule ?? $wide->move_rule ?? null, $off, $years);
    }

    public static function scope(string $kind, string $of): string
    {
        return $kind . ':' . mb_substr(trim($of), 0, 100);
    }

    public static function load(string $scope): ?WorkCalendar
    {
        return WorkCalendar::where('scope', $scope)->with(['daysOff', 'years'])->orderBy('id')->first();
    }

    /** @return array{state: string, name: ?string} */
    public function day(string $date): array
    {
        $d = CarbonImmutable::parse($date);

        return match (true) {
            isset($this->off[$d->toDateString()]) => ['state' => self::HOLIDAY, 'name' => $this->off[$d->toDateString()]],
            $this->weekend === null => ['state' => self::UNKNOWN, 'name' => null],
            in_array($d->isoWeekday(), $this->weekend, true) => ['state' => self::WEEKEND, 'name' => self::WEEK[$d->isoWeekday()]],
            ! isset($this->years[$d->year]) => ['state' => self::UNKNOWN, 'name' => null],
            default => ['state' => self::WORKING, 'name' => null],
        };
    }

    /**
     * الموعدُ بعد قاعدة المالك. وما لا يُجزم به يبقى في يومه المكتوب مع سببه.
     *
     * @return array{day: string, moved: bool, certain: bool, why: ?string}
     */
    public function move(string $date): array
    {
        $written = CarbonImmutable::parse($date)->toDateString();
        $stay = fn (bool $certain, ?string $why) => ['day' => $written, 'moved' => false, 'certain' => $certain, 'why' => $why];
        if (! in_array($this->rule, ['next', 'previous'], true)) return $stay(true, null);

        $first = $this->day($written);
        if ($first['state'] === self::WORKING) return $stay(true, null);
        $missing = $this->weekend === null ? 'لم تُكتب أيّامُ نهاية الأسبوع' : 'لم تُعلن قائمةُ العطل مكتملةً لسنة ';
        for ($i = 0, $d = CarbonImmutable::parse($written); $i < self::LOOK; $i++, $d = $d->addDays($this->rule === 'next' ? 1 : -1)) {
            $at = $this->day($d->toDateString());
            if ($at['state'] === self::UNKNOWN) {
                return $stay(false, ($i === 0 ? 'لا نعرف هل هو يومُ عمل: ' : 'يقع في عطلة، ولا نعرف إلى أيّ يومٍ ينتقل: ') . $missing . ($this->weekend === null ? '' : $d->year));
            }
            if ($at['state'] === self::WORKING) {
                return ['day' => $d->toDateString(), 'moved' => true, 'certain' => true,
                    'why' => "كان {$written} وهو " . ($first['state'] === self::HOLIDAY ? "عطلة «{$first['name']}»" : 'يوم ' . $first['name'] . ' من نهاية الأسبوع')];
            }
        }

        return $stay(false, 'لا يومَ عملٍ قريباً منه في التقويم المكتوب');
    }
}
