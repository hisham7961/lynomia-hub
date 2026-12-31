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

    /** @var array<string, array<string, true>> */
    private array $met = [];

    public function __construct(private readonly ConnectSource $source, private readonly ConnectImport $import, private readonly Stands $stands) {}

    /**
     * أرقامُ حركاتٍ قالها كشفٌ ينتهي حيث يبدأ هذا، أو يبدأ حيث ينتهي، في يومٍ يجمعهما. ليس شيءٌ منها في هذا الكشف.
     *
     * @param  list<Section>  $all  كشوفُ الملفّ كلُّها
     * @return array<string, true>
     */
    public function takenBy(Section $section, array $all): array
    {
        $its = $section->told();
        $mark = json_encode([$its['statement'], $its['from'], $its['to'], $its['opening'], $its['closing']]);
        if (isset($this->met[$mark])) return $this->met[$mark];

        $keys = [];
        foreach ([['opening', 'from', 'closing', 'to'], ['closing', 'to', 'opening', 'from']] as [$edge, $end, $other, $otherEnd]) {
            foreach ($this->stands->madeOn($this->source, $this->beyond($its, $all, $edge, $end, $other, $otherEnd), (string) $its[$end]) as $key) $keys[$key] = true;
        }

        return $this->met[(string) $mark] = $keys;
    }

    /**
     * أيوافق رصيدُ هذا اليوم ما قاله كشفٌ قبله؟ وnull حيث لا يقول أحدُهما أرصدتَه، فلا يُعرف.
     *
     * @param  list<Section>  $all
     */
    public function agreesOn(string $day, array $all): ?bool
    {
        $isKnown = false;
        foreach ($all as $section) {
            if ($section->from === null || $section->to === null || $day < $section->from || $day > $section->to) continue;
            $its = $section->told();
            $next = [...$this->beyond($its, $all, 'opening', 'from', 'closing', 'to'), ...$this->beyond($its, $all, 'closing', 'to', 'opening', 'from')];
            $said = array_filter($this->others($all), static fn (array $one): bool => $day >= $one['from'] && $day <= $one['to'] && ! in_array($one['id'], $next, true));
            $agree = array_map(static fn (array $one): ?bool => $one['its'] === null ? null : self::meet($its, $one['its']), $said);
            if ($agree === [] || in_array(null, $agree, true)) continue;
            if (! in_array(true, $agree, true)) return false;
            $isKnown = true;
        }

        return $isKnown ? true : null;
    }

    /**
     * ما دخل من ملفّاتٍ تلي هذا الكشفَ من طرفه، ولو تتابعت في يومٍ واحد.
     *
     * @param  Told  $its
     * @param  list<Section>  $all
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

        return [$its['from'], $its['to']] === [$other['from'], $other['to']] && ! ($one['format'] === $this->import->format && isset($its['statement'], $other['statement']) && $its['statement'] !== $other['statement']);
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
     * @param  list<Section>  $all
     * @return list<array{id: int, format: string, from: string, to: string, its: ?Told}> كشوفُ ما دخل في أيّام هذا الملفّ. وجدولٌ دخل فيها لا كشفَ له
     */
    private function others(array $all): array
    {
        if ($this->others !== null) return $this->others;

        $this->others = [];
        $days = array_filter([...array_map(static fn (Section $one): ?string => $one->from, $all), ...array_map(static fn (Section $one): ?string => $one->to, $all)]);
        if ($days === []) return [];

        $taken = ConnectImport::query()->where('connect_source_id', $this->source->id)->whereKeyNot($this->import->id)->whereIn('state', ConnectImport::HOLDS)->whereNotNull('covers_from')->whereNotNull('covers_to')
            ->whereDate('covers_from', '<=', max($days))->whereDate('covers_to', '>=', min($days))->orderBy('id')->get();
        foreach ($taken as $one) {
            $about = ['id' => (int) $one->id, 'format' => (string) $one->format];
            $sections = $one->found['sections'] ?? [];
            if ($sections === []) $this->others[] = [...$about, 'from' => (string) $one->covers_from?->toDateString(), 'to' => (string) $one->covers_to?->toDateString(), 'its' => null];
            foreach ($sections as $its) if (isset($its['from'], $its['to'])) $this->others[] = [...$about, 'from' => $its['from'], 'to' => $its['to'], 'its' => $its];
        }

        return $this->others;
    }
}
