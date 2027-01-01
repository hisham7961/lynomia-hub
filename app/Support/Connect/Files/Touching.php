<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Bank\Section;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * كيف يقع كشفٌ على ما دخل قبله في أيّامه: أيمضي من حيث انتهى ذاك، أم يعيد أيّاماً قالها؟ والأرصدةُ وحدَها تقول أيَّهما.
 *
 * حركةٌ بلا رقمٍ من البنك تُعرف بيومها ومبلغها وكلامها، فخصمان متشابهان في يومٍ واحدٍ في كشفين متتاليين يبدوان واحداً. وحيث يبدأ
 * الثاني برصيد الأوّل هما اثنان، وحيث لا يلتقي رصيداهما في يومٍ لا يُعرف. من مراجعة ملفّات المصادر، وليس في الأصل.
 *
 * @phpstan-type Told array<string, mixed>
 */
final class Touching
{
    /** @var list<array{id: int, format: string, from: string, to: string, its: ?Told}>|null */
    private ?array $others = null;

    /** @var array<string, array{taken: array<array-key, string>, doubted: array<array-key, string>}> */
    private array $met = [];

    public function __construct(private readonly ConnectSource $source, private readonly ConnectImport $import, private readonly Stands $stands) {}

    /**
     * أرقامُ حركاتٍ قالها كشفٌ ينتهي حيث يبدأ هذا، أو يبدأ حيث ينتهي، في يومٍ يجمعهما، بمبالغها. ليس شيءٌ منها في هذا الكشف.
     *
     * وأرقامُ البنك منها حيث تحرّك الرصيدُ في ذلك اليوم في كليهما: وإلا فما بدأ حيث انتهى قد يكون اليومَ نفسَه أُحضر ثانية. والجدولُ
     * كذلك، فلكلِّ سطرٍ منه رصيدُه ({@see self::doubtedOf()}).
     *
     * @param  Section|Told  $section  كشفٌ، أو ما قالته أرصدةُ جدول ({@see Seen::stretch()})
     * @param  list<Section|Told>  $all  كشوفُ الملفّ كلُّها
     * @return array<array-key, string>
     */
    public function takenBy(Section|array $section, array $all): array
    {
        return $this->met($section, $all)['taken'];
    }

    /**
     * أرقامُ حركاتٍ قالها ملفٌّ يلي هذا أو يسبقه في يومٍ عاد فيه رصيدُ أحدهما إلى ما كان: يمضي هذا من حيث انتهى ذاك، أو يعيد آخرَه.
     * والطرفان لا يقولان أيَّهما ({@see LookAlikes::unsure()}).
     *
     * @param  Told  $its
     * @return array<array-key, string>
     */
    public function doubtedOf(array $its): array
    {
        return $this->met($its, [$its])['doubted'];
    }

    /**
     * @param  Section|Told  $section
     * @param  list<Section|Told>  $all
     * @return array{taken: array<array-key, string>, doubted: array<array-key, string>}
     */
    private function met(Section|array $section, array $all): array
    {
        $its = self::toldOf($section);
        $mark = (string) json_encode([$its['statement'], $its['from'], $its['to'], $its['opening'], $its['closing']]);
        if (isset($this->met[$mark])) return $this->met[$mark];

        $taken = $doubted = [];
        foreach ([['opening', 'from', 'closing', 'to'], ['closing', 'to', 'opening', 'from']] as [$edge, $end, $other, $otherEnd]) {
            [$day, $beyond] = [(string) $its[$end], $this->beyond($its, $all, $edge, $end, $other, $otherEnd)];
            $moved = ! self::hasMoved($its, $day) ? [] : array_values(array_unique(array_column(array_filter($this->others($all), static fn (array $one): bool => in_array($one['id'], $beyond, true) && $one['its'] !== null && self::hasMoved($one['its'], $day)), 'id')));
            $taken += $this->stands->madeOn($this->source, $moved, $day, true) + ($section instanceof Section ? $this->stands->madeOn($this->source, $beyond, $day, false) : []);
            $doubted += $this->stands->madeOn($this->source, array_values(array_diff($beyond, $moved)), $day, false);
        }

        return $this->met[$mark] = ['taken' => $taken, 'doubted' => array_diff_key($doubted, $taken)];
    }

    /**
     * أيوافق رصيدُ هذا اليوم ما قاله كشفٌ قبله؟ وnull حيث لا يقول أحدُهما أرصدتَه، فلا يُعرف.
     *
     * @param  list<Section|Told>  $all
     */
    public function agreesOn(string $day, array $all): ?bool
    {
        $isKnown = false;
        foreach ($all as $section) {
            [$from, $to] = self::daysOf($section);
            if ($from === null || $to === null || $day < $from || $day > $to) continue;
            $its = self::toldOf($section);
            $next = [...$this->beyond($its, $all, 'opening', 'from', 'closing', 'to'), ...$this->beyond($its, $all, 'closing', 'to', 'opening', 'from')];
            $said = array_filter($this->others($all), static fn (array $one): bool => $day >= $one['from'] && $day <= $one['to'] && ! in_array($one['id'], $next, true));
            $agree = array_map(fn (array $one): ?bool => $one['its'] === null ? null : (self::meet($its, $one['its']) === true && ! self::isOneOfTheOther($its, $one['its'], $day, $one['format'] !== $this->import->format) ? null : self::meet($its, $one['its'])), $said);
            if ($agree === [] || in_array(null, $agree, true)) continue;
            if (! in_array(true, $agree, true)) return false;
            // يوافق أحدَها ولا يلقى آخر: ما قاله ذاك من يومه لا يُعرف أهو في هذا
            if (in_array(false, $agree, true)) continue;
            $isKnown = true;
        }

        return $isKnown ? true : null;
    }

    /**
     * ما دخل من ملفّاتٍ تلي هذا الكشفَ من طرفه، ولو تتابعت في يومٍ واحد.
     *
     * @param  Told  $its
     * @param  list<Section|Told>  $all
     * @return list<int>
     */
    private function beyond(array $its, array $all, string $edge, string $end, string $other, string $otherEnd): array
    {
        [$balance, $day, $found] = [$its[$edge]['amount'] ?? null, $its[$end], []];
        while ($balance !== null && $day !== null) {
            $next = null;
            foreach ($this->others($all) as $at => $one) {
                if (isset($found[$at]) || $one['its'] === null || $one['its'][$otherEnd] !== $day || $one['its']['currency'] !== $its['currency'] || ! isset($one['its'][$other])) continue;
                if (BigDecimal::of($one['its'][$other]['amount'])->isEqualTo($balance) && ! $this->isTheSame($its, $one)) $next ??= $at;
            }
            if ($next === null) break;
            $one = $this->others($all)[$next];
            $found[$next] = $one['id'];
            // كشفٌ كلُّه في ذلك اليوم: وراءه آخرُ في اليوم نفسِه
            $balance = $one['its'][$end] === $day ? $one['its'][$edge]['amount'] ?? null : null;
        }

        return array_values($found);
    }

    /**
     * الكشفُ نفسُه أُحضر ثانيةً، بصيغته أو بأخرى. واثنان من صيغةٍ واحدةٍ لكلٍّ رقمُه ليسا واحداً.
     *
     * @param  Told  $its
     * @param  array{id: int, format: string, from: string, to: string, its: ?Told}  $one
     */
    private function isTheSame(array $its, array $one): bool
    {
        $other = $one['its'] ?? [];
        foreach (['opening', 'closing'] as $edge) if (! isset($its[$edge], $other[$edge]) || ! BigDecimal::of($its[$edge]['amount'])->isEqualTo($other[$edge]['amount'])) return false;

        return ([$its['from'], $its['to']] === [$other['from'], $other['to']] || self::movedOf($its) === self::movedOf($other)) && ! ($one['format'] === $this->import->format && isset($its['statement'], $other['statement']) && $its['statement'] !== $other['statement']);
    }

    /** @param  Told  $its */
    private static function hasMoved(array $its, string $day): bool
    {
        return isset($its['moved'][$day]) && ! BigDecimal::of($its['moved'][$day])->isZero();
    }

    /** @param  Section|Told  $one  @return Told */
    private static function toldOf(Section|array $one): array
    {
        return is_array($one) ? $one : $one->told();
    }

    /** @param  Section|Told  $one  @return array{?string, ?string} */
    private static function daysOf(Section|array $one): array
    {
        return is_array($one) ? [$one['from'], $one['to']] : [$one->from, $one->to];
    }

    /**
     * ما تحرّك في كلِّ يوم. وترتيبُ الأيّام ليس ترتيبَها حين كُتبت: MySQL تعيد ترتيبَ مفاتيح JSON.
     *
     * @param  Told  $its
     * @return array<string, string>|string
     */
    private static function movedOf(array $its): array|string
    {
        if (! isset($its['moved'])) return "{$its['from']}/{$its['to']}";
        $moved = array_filter(array_map(static fn (mixed $one): string => (string) BigDecimal::of($one)->strippedOfTrailingZeros(), $its['moved']), static fn (string $one): bool => $one !== '0');
        ksort($moved);

        return $moved;
    }

    /**
     * أيلتقي رصيداهما في أوّل يومٍ يجمعهما أو في آخره أو بينهما؟
     *
     * @param  Told  $one
     * @param  Told  $other
     */
    private static function meet(array $one, array $other): ?bool
    {
        if (! isset($one['moved'], $other['moved']) || $one['currency'] !== $other['currency'] || (! isset($one['opening']) && ! isset($one['closing'])) || (! isset($other['opening']) && ! isset($other['closing']))) return null;

        [$from, $to] = [max($one['from'], $other['from']), min($one['to'], $other['to'])];
        $days = array_filter([...array_keys($one['moved']), ...array_keys($other['moved'])], static fn (string $day): bool => $day > $from && $day <= $to);
        foreach (array_unique([$from, ...$days, CarbonImmutable::parse($to)->addDay()->toDateString()]) as $day) if (self::before($one, $day)->isEqualTo(self::before($other, $day))) return true;

        return false;
    }

    /**
     * أما قاله أحدُهما عن هذا اليوم بعضُ ما قاله الآخر؟ من قال اليومَ كلَّه قاله. وحيث هو طرفُ كليهما فقد يقعان في وسطه، ويعود الرصيدُ
     * إلى ما كان فيلتقيان ولكلٍّ ما ليس في الآخر: تقولها خطواتُهما ({@see Bank\Steps}).
     *
     * @param  Told  $one
     * @param  Told  $other
     * @param  bool  $isOtherwiseWritten  بصيغةٍ غيرِ صيغة الآخر
     */
    private static function isOneOfTheOther(array $one, array $other, string $day, bool $isOtherwiseWritten): bool
    {
        foreach ([$one, $other] as $its) if (! in_array($day, [$its['from'], $its['to']], true)) return true;
        [$its, $their] = array_map(static fn (array $of): ?array => $of['steps'][$day === $of['from'] ? 'from' : 'to'] ?? null, [$one, $other]);
        if ($its !== null && $their !== null && (Bank\Steps::areWithin($its, $their) || Bank\Steps::areWithin($their, $its))) return true;

        // يبدآن اليومَ وينهيانه معاً، ولكلِّ صيغةٍ ترتيبُها في اليوم: المبالغُ نفسُها هي هي. وما لم تُحفظ خطواتُه يكفيه طرفاه
        $after = CarbonImmutable::parse($day)->addDay()->toDateString();
        if (! self::hasMoved($one, $day) || ! self::before($one, $day)->isEqualTo(self::before($other, $day)) || ! self::before($one, $after)->isEqualTo(self::before($other, $after))) return false;

        return $its === null || $their === null || ($isOtherwiseWritten && Bank\Steps::areOfOneMoney($its, $their));
    }

    /** @param  Told  $its  رصيدُه قبل أن يبدأ اليوم */
    private static function before(array $its, string $day): BigDecimal
    {
        $isForward = isset($its['opening']);
        $balance = BigDecimal::of($its[$isForward ? 'opening' : 'closing']['amount']);
        foreach ($its['moved'] as $on => $moved) {
            if ($isForward && $on < $day) $balance = $balance->plus($moved);
            if (! $isForward && $on >= $day) $balance = $balance->minus($moved);
        }

        return $balance;
    }

    /**
     * @param  list<Section|Told>  $all
     * @return list<array{id: int, format: string, from: string, to: string, its: ?Told}> كشوفُ ما دخل في أيّام هذا الملفّ. وجدولٌ لا تقول أرصدتُه أيّامَه لا كشفَ له
     */
    private function others(array $all): array
    {
        if ($this->others !== null) return $this->others;

        $this->others = [];
        $days = array_filter(array_merge(...array_map(self::daysOf(...), $all)));
        if ($days === []) return [];

        $taken = ConnectImport::query()->where('connect_source_id', $this->source->id)->whereKeyNot($this->import->id)->whereIn('state', ConnectImport::HOLDS)->whereNotNull('covers_from')->whereNotNull('covers_to')
            ->whereDate('covers_from', '<=', max($days))->whereDate('covers_to', '>=', min($days))->orderBy('id')->get();
        foreach ($taken as $one) {
            $about = ['id' => (int) $one->id, 'format' => (string) $one->format];
            $sections = $one->found['sections'] ?? array_filter([$one->found['stretch'] ?? null]);
            if ($sections === []) $this->others[] = [...$about, 'from' => (string) $one->covers_from?->toDateString(), 'to' => (string) $one->covers_to?->toDateString(), 'its' => null];
            foreach ($sections as $its) if (isset($its['from'], $its['to'])) $this->others[] = [...$about, 'from' => $its['from'], 'to' => $its['to'], 'its' => $its];
        }

        return $this->others;
    }
}
