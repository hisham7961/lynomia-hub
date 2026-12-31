<?php

namespace App\Support\Insights\Books;

use App\Models\Company;
use App\Models\User;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Books\Kinds\GivenKinds;
use App\Support\Metrics\Books\Kinds\KindList;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\DateRange;
use App\Support\Sources\MirrorScope;

/** اختياراتُ «دفاتر الشركة» وقراءتُها — واحدةٌ للويب والجوال والتصدير، فالرابطُ نفسُه يعطي الرقمَ نفسَه */
final class BooksScreen
{
    /** القائمةُ ⇒ [اسمُها، سؤالُها] */
    public const STATEMENTS = [
        'profit' => ['قائمة الدخل', 'من أين جاء الربحُ وأين ذهب'],
        'balance' => ['الميزانية العموميّة', 'ما للشركة وما عليها في نهاية يوم'],
        'trial' => ['ميزان المراجعة', 'كلُّ حسابٍ: رصيدُه وما تحرّك فيه'],
        'cashflow' => ['حركة النقد', 'ما الذي زاد النقدَ وما الذي نقّصه'],
    ];

    public const TOP = 5;
    /** قوائمُ تُفتح لشركةٍ فُعّل لها تصنيفُ الحسابات (`GivenKinds::FEATURE`) */
    private const BY_KIND = ['expense_kinds' => 'expense', 'income_kinds' => 'income'];


    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا تُقرأ دفاترُه لهذا القارئ */
    public static function companies(User $u): array
    {
        return Company::query()->whereIn('id', MirrorScope::areaCompanies(Books::AREA, $u))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /**
     * @param  array<string, mixed>  $in  قيمُ الرابط كما وصلت
     * @param  array<string, string>  $companies
     * @return array{f: array<string, string>, range: DateRange, bad: ?string}|null null = شركةٌ ليست له
     */
    public static function filters(array $in, array $companies, ?string $default = null): ?array
    {
        $company = SalesScreen::word($in, 'company');
        if ($company !== '' && ! isset($companies[$company])) return null;
        if ($company === '') $company = $default !== null && isset($companies[$default]) ? $default : (string) array_key_first($companies);

        $pick = fn (string $k, array $of, string $or) => in_array($v = $in[$k] ?? null, $of, true) ? $v : $or;
        $f = ['company' => $company, 'period' => $pick('period', array_keys(SalesScreen::PERIODS), 'month'), 'compare' => $pick('compare', array_keys(DateRange::MODES), DateRange::PREVIOUS)];
        $bad = null;
        try {
            $range = $f['period'] === 'custom' ? DateRange::of(SalesScreen::word($in, 'from'), SalesScreen::word($in, 'to'), SalesScreen::word($in, 'span') ?: null) : self::preset($f['period']);
            if ($range->days() > 1100) throw new \InvalidArgumentException('الفترةُ أطولُ من ثلاث سنوات');
        } catch (\InvalidArgumentException $e) {
            $bad = $e->getMessage();
            $range = self::preset('month');
        }

        return ['f' => $f + ['from' => $range->from(), 'to' => $range->to(), 'span' => $range->kind], 'range' => $range, 'bad' => $bad];
    }

    /** «السنة حتى أمس» هنا هي السنةُ الماليّة */
    public static function preset(string $key, ?\Carbon\CarbonImmutable $today = null): DateRange
    {
        $r = SalesScreen::preset($key, $today);
        $start = $key === 'year' ? Books::yearStart($r->to()) : null;

        return $start === null || $start === $r->from() ? $r : DateRange::of($start, $r->to(), 'days');
    }

    /** يومُ الأرصدة من الرابط، وإلا فآخرُ يومٍ في الفترة. واليومُ القادمُ لا رصيدَ له @param array<string, mixed> $in */
    public static function day(array $in, DateRange $range): string
    {
        try {
            $day = DateRange::of($d = SalesScreen::word($in, 'day'), $d)->to();
        } catch (\InvalidArgumentException) {
            return $range->to();
        }

        return min($day, now()->toDateString());
    }

    /**
     * أسئلةُ الشاشة الأربعة: الربحُ، وما لنا، وما علينا، والنقدُ وما قُبض.
     *
     * @return array<string, mixed>
     */
    public static function overview(Books $b, DateRange $range, string $mode): array
    {
        $day = $range->to();
        $out = ['profit' => Statements::profit($b, $range, $mode), 'receipts' => Receipts::compare($b, $range, $mode), 'cash' => Cash::at($b, $day)];
        foreach (array_keys(Aging::SIDES) as $side) {
            $out[$side] = Aging::summary($b, $side, $day) + ['names' => $b->names];
            $out[$side]['top'] = Aging::parties($b, $side, $day, 1, self::TOP)?->items();
        }

        return $out;
    }

    /** القوائمُ التي تُفتح لهذا القارئ: ما يكشف رصيدَ البنوك لا يُعرض رابطُه على من حُجب عنه @return array<string, array{0: string, 1: string}> */
    public static function statements(Books $b): array
    {
        $all = $b->cash ? self::STATEMENTS : array_intersect_key(self::STATEMENTS, ['profit' => 1]);
        foreach (GivenKinds::on($b->companyId) ? self::BY_KIND : [] as $sheet => $side) $all[$sheet] = [KindList::SIDES[$side][1], KindList::SIDES[$side][2]];

        if (RecordedTax::on($b)) $all[RecordedTax::SHEET] = ['الضريبة المسجَّلة', 'كم ضريبةً سُجّلت في الدفاتر، ولأيِّ مجموعة'];

        return $all;
    }

    /** اسمُ قائمةٍ وسؤالُها إن كانت من قوائم هذه الشركة. وما يحجبه رصيدُ البنوك يُسمّى ويقول سببَه @return array{0: string, 1: string}|null */
    public static function named(Books $b, string $sheet): ?array
    {
        return self::STATEMENTS[$sheet] ?? self::statements($b)[$sheet] ?? null;
    }

    /** رابطُ السطور خلف سطرٍ من قائمة @param array<string, string>|null $open */
    public static function linesUrl(string $company, ?array $open): ?string
    {
        return $open === null ? null : route('companybooks.lines', ['company' => $company] + $open, false);
    }
}
