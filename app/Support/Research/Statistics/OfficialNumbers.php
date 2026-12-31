<?php

namespace App\Support\Research\Statistics;

use App\Models\Strategy\Market;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\ReadingStop;
use App\Support\Research\Rules\Sites;
use App\Support\Research\Way\Door;
use App\Support\Research\Way\Errand;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Statistics/OfficialStatistics.php
 *
 * **إحصاءٌ رسميٌّ عن بلد السوق** (C-053): يطلبه إنسانٌ من صفحة السوق، ويقرؤه `hub:official-numbers`، بلا نموذج. مطفأٌ حتى تُفعَّل القدرةُ
 * للشركة **ويأذن المالكُ** بالموقع بالاسم من «القراءة من الإنترنت». ما لا رقمَ له عند ناشره يُقال، ولا يصير صفراً، وما لم نقرأه غيرُه.
 */
final class OfficialNumbers
{
    public const FEATURE = 'research.statistics';

    public const SERIES = 'official_series';

    public const NUMBERS = 'official_numbers';

    public const AUDIT = 'طلب إحصاء رسمي';

    /** يُعاد كلَّ شهر، وما تعثّر بعد يوم */
    private const AGAIN_DAYS = 30;

    private const A_RUN = 40;

    /** ولا يفتح الجوابُ أكثرَ من هذا */
    private const MAX_BYTES = 300000;

    public static function ready(): bool
    {
        return SchemaCache::hasTable(self::SERIES) && SchemaCache::hasTable(self::NUMBERS);
    }

    /** لماذا لا تُطلب أرقامُ هذا السوق؟ `null` = تُطلب */
    public static function whyNot(Market $m): ?string
    {
        return match (true) {
            Countries::code($m->country) === null => trim((string) $m->country) === '' ? 'اكتب بلدَ السوق في تعريفه لتُقرأ أرقامُه.' : 'لا نعرف البلدَ من الاسم المكتوب. اكتبه وحدَه باسمه المعروف، مثل «الكويت».',
            ReadingStop::on() => 'أوقف المالكُ القراءةَ من الإنترنت.',
            ! Sites::allowed(WorldBank::HOST) => 'لم يأذن المالكُ بعدُ بموقع ' . WorldBank::HOST . ' من «القراءة من الإنترنت».',
            default => null,
        };
    }

    /** يطلبها إنسانٌ يكتب في السوق. والقراءةُ في الجولة القادمة: عشرةُ طلباتٍ بينها وقتٌ لا ينتظرها أحدٌ أمام صفحة */
    public static function ask(User $u, Market $m): void
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $m->company_id);
        abort_unless(self::ready() && CompanyFeatures::on(self::FEATURE, $m->company_id), 404);
        abort_if($m->state !== 'open', 422, 'تركنا هذا السوق');
        abort_if(($no = self::whyNot($m)) !== null, 422, (string) $no);
        $code = (string) Countries::code($m->country);
        DB::table(self::SERIES)->insertOrIgnore(array_map(static fn (string $s) => ['id' => (string) Str::uuid(), 'country' => $code, 'series' => $s, 'state' => 'wanted', 'asked_by' => $u->id, 'created_at' => now(), 'updated_at' => now()], array_keys(WorldBank::SERIES)));
        hub_audit(self::AUDIT, null, $m->id, $m->name, ['company_id' => $m->company_id, 'after' => ['country' => $code]]);
    }

    /** @return array{read: int, failed: int, held: ?string} */
    public static function run(): array
    {
        $out = ['read' => 0, 'failed' => 0, 'held' => null];
        if (! self::ready() || config('hub.outbound', 'on') === 'off' || ReadingStop::on() || ! Sites::allowed(WorldBank::HOST)) return $out;
        $for = self::wantedBy();
        if ($for === []) return $out;
        $due = DB::table(self::SERIES)->whereIn('country', array_keys($for))
            ->where(fn ($q) => $q->whereNull('tried_at')->orWhere('tried_at', '<=', now()->subDays(self::AGAIN_DAYS))->orWhere(fn ($q) => $q->where('state', 'failed')->where('tried_at', '<=', now()->subDay())))
            ->orderByRaw('case when tried_at is null then 0 else 1 end')->orderBy('tried_at')->orderBy('id')->limit(self::A_RUN)->get(['id', 'country', 'series'])->all();
        foreach ($due as $s) {
            $got = Door::get(WorldBank::address($s->series, $s->country), 'official_numbers', 'LynomiaHub-Statistics/1.0', self::MAX_BYTES, 15, 0, static fn (string $h): bool => $h === WorldBank::HOST, 'application/json', strange: true, errand: new Errand($for[$s->country]));
            // لسببٍ من عندنا: لا يُحسب على الناشر، ونكمل في جولةٍ أخرى
            if (Manners::ours($got['error'])) return ['held' => $got['error']] + $out;
            $said = $got['ok'] && ! $got['cut'] ? WorldBank::read($got['body'], $s->series, $s->country) : null;
            self::keep($s, $said, $said === null ? (string) ($got['error'] ?? ($got['ok'] ? 'NOT_AN_ANSWER' : 'HTTP_' . $got['status'])) : null);
            $out[$said === null ? 'failed' : 'read']++;
        }

        return $out;
    }

    /** البلدُ ⇒ شركةٌ مفعَّلٌ لها ولها فيه سوقٌ تدرسه: عليها تُحسب القراءة @return array<string, string> */
    private static function wantedBy(): array
    {
        $on = CompanyFeatures::onlyEnabled(self::FEATURE, CompanyFeatures::onlyEnabled(SectionAccess::MARKET, null));
        $for = [];
        foreach (Market::query()->whereIn('company_id', $on)->where('state', 'open')->whereNotNull('country')->orderBy('id')->get(['company_id', 'country']) as $m) {
            if (($c = Countries::code($m->country)) !== null) $for[$c] ??= $m->company_id;
        }

        return $for;
    }

    /** @param object{id: string, country: string, series: string} $s @param array{published: ?string, years: array<int, string>}|null $said */
    private static function keep(object $s, ?array $said, ?string $why): void
    {
        DB::transaction(static function () use ($s, $said, $why): void {
            $row = DB::table(self::SERIES)->where('id', $s->id)->lockForUpdate()->first(['read_at']);
            if ($row === null) return;
            if ($said === null) {   // ما قُرئ من قبل يبقى بيوم قراءته
                DB::table(self::SERIES)->where('id', $s->id)->update(['state' => 'failed', 'why' => mb_substr((string) $why, 0, 40), 'tried_at' => now(), 'updated_at' => now()]);

                return;
            }
            $now = now();
            $last = [];
            foreach (DB::table(self::NUMBERS)->where('country', $s->country)->where('series', $s->series)->orderBy('id')->get(['id', 'year', 'number']) as $n) $last[(int) $n->year] = $n;
            foreach ($said['years'] as $year => $number) {
                $was = $last[$year] ?? null;
                if ($was !== null && BigDecimal::of((string) $was->number)->isEqualTo($number)) DB::table(self::NUMBERS)->where('id', $was->id)->update(['last_read_at' => $now, 'published_on' => $said['published']]);
                else DB::table(self::NUMBERS)->insert(['country' => $s->country, 'series' => $s->series, 'year' => $year, 'number' => $number, 'published_on' => $said['published'], 'first_read_at' => $now, 'last_read_at' => $now]);
            }
            DB::table(self::SERIES)->where('id', $s->id)->update(['state' => $said['years'] === [] ? 'empty' : 'read', 'why' => null, 'tried_at' => $now, 'read_at' => $now, 'published_on' => $said['published'], 'updated_at' => $now]);
        });
    }

    /**
     * ما يُعرض في صفحة السوق. `null` = القدرةُ مطفأة، فلا يُذكر شيء.
     *
     * @return array{country: ?string, why_not: ?string, asked: bool, source: string, rows: list<array{key: string, label: string, said: ?string, year: ?int, read_on: ?string, published_on: ?string, url: string, note: ?string}>}|null
     */
    public static function of(Market $m): ?array
    {
        if (! self::ready() || ! CompanyFeatures::on(self::FEATURE, $m->company_id)) return null;
        $code = Countries::code($m->country);
        $series = $code === null ? [] : DB::table(self::SERIES)->where('country', $code)->orderBy('id')->get()->keyBy('series')->all();
        $all = [];
        if ($series !== []) foreach (DB::table(self::NUMBERS)->where('country', $code)->orderByDesc('year')->orderByDesc('id')->get() as $n) $all[$n->series][] = $n;
        $rows = [];
        foreach ($series === [] ? [] : WorldBank::SERIES as $k => [, $label, $unit]) {
            $s = $series[$k] ?? null;
            // الأحدثُ ممّا نشره في آخر قراءةٍ ناجحة: سنةٌ سحبها ناشرُها لا تبقى جواباً
            $now = array_values(array_filter($all[$k] ?? [], static fn ($n) => $s?->read_at !== null && $n->last_read_at >= $s->read_at))[0] ?? null;
            $was = $now === null ? null : array_values(array_filter($all[$k], static fn ($n) => $n->year === $now->year && $n->id < $now->id))[0] ?? null;
            $rows[] = ['key' => $k, 'label' => $label, 'said' => $now === null ? null : self::say((string) $now->number, $unit), 'year' => $now === null ? null : (int) $now->year,
                'read_on' => $s?->read_at === null ? null : substr((string) $s->read_at, 0, 10), 'published_on' => $now?->published_on === null ? null : substr((string) $now->published_on, 0, 10), 'url' => WorldBank::address($k, (string) $code),
                'note' => match (true) {
                    $s === null || ($s->tried_at === null) => 'لم يُقرأ بعد. يُقرأ خلال ساعة.',
                    $s->state === 'failed' => $now === null ? 'لم نستطع قراءته. نعيد المحاولة غداً.' : 'تعذّرت آخرُ قراءة، وهذا ما قرأناه قبلها.',
                    $now === null => 'لا ينشر البنكُ الدوليُّ رقماً له لهذا البلد.',
                    $was !== null => 'عدّله ناشرُه. كان ' . self::say((string) $was->number, $unit) . '.',
                    default => null,
                }];
        }

        return ['country' => $code === null ? null : Countries::name($code), 'why_not' => self::whyNot($m), 'asked' => $series !== [], 'source' => WorldBank::NAME, 'rows' => $rows];
    }

    public static function say(string $number, string $unit): string
    {
        $n = BigDecimal::of($number);
        $n = $n->toScale(match (true) { $unit === 'people', $unit === 'usd' && $n->abs()->isGreaterThanOrEqualTo(1000) => 0, $unit === 'index' => 2, default => 1 }, \Brick\Math\RoundingMode::HALF_UP);
        [$whole, $part] = explode('.', (string) $n) + [1 => null];
        $text = (string) preg_replace('/(?<=\d)(?=(\d{3})+$)/', ',', $whole) . ($part === null ? '' : '.' . $part);

        return match ($unit) {
            'percent' => $text . '%',
            'usd' => $text . ' دولار أمريكي',
            'people' => $text . ' نسمة',
            'per_hundred' => $text . ' خط لكل 100 شخص',
            default => $text . ' من 5',
        };
    }
}
