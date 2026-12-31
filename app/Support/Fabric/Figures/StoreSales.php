<?php

namespace App\Support\Fabric\Figures;

use App\Models\Company;
use App\Models\User;
use App\Support\Fabric\Authority\Speaks;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\Lineage\FigureReference;
use App\Support\Fabric\Lineage\Lineage;
use App\Support\Fabric\Lineage\Reach;
use App\Support\Fabric\Lineage\Together;
use App\Support\Fabric\Lineage\Voice;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * «المطلوب في المتاجر» كما يُقرأ: للويب والجوال و«اسأل Hub» سواءً، فالرابطُ نفسُه يعطي الرقمَ نفسَه أينما فُتح.
 * الحسابُ كلُّه في `Ordered`، والسجلّاتُ من `Lineage`.
 */
final class StoreSales
{
    public const PAGE = 25;

    public function __construct(private readonly Lineage $lineage) {}

    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا له متجرٌ يقرأ هذا الحسابُ طلباتِه */
    public static function companies(User $reader): array
    {
        return self::named(Ordered::companies($reader));
    }

    /** @param list<string> $ids @return array<string, string> بأسمائها وترتيبها */
    public static function named(array $ids): array
    {
        return $ids === [] ? [] : Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /**
     * الفتراتُ هي فتراتُ شاشة المبيعات نفسُها، فيُقرأ الرقمان بجانب بعضهما للأيّام نفسِها.
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, string>  $companies
     * @return array{f: array{company: string, period: string, from: string, to: string, source: string}, bad: ?string}|null null = شركةٌ ليست له
     */
    public static function filters(array $in, array $companies, ?string $default = null): ?array
    {
        $pick = SalesScreen::filters($in, $companies, $default);

        return $pick === null ? null : ['f' => ['company' => $pick['f']['company'], 'period' => $pick['f']['period'], 'from' => $pick['f']['from'], 'to' => $pick['f']['to'], 'source' => SalesScreen::word($in, 'source')], 'bad' => $pick['bad']];
    }

    /**
     * الرقمُ ومن قاله وسجلّاتُه. null = لا يقرأ هذا الحسابُ طلباتِ هذه الشركة، أو ليس فيها هذا المصدر.
     *
     * @return ?array{company: string, from: string, to: string, source: ?string, definition: string, total: ?array<string, mixed>, voices: list<array<string, mixed>>, missing: list<string>, unsure: list<string>, lacks: ?string, records: list<array<string, mixed>>, page: int, pages: int, all: int}
     */
    public function of(User $reader, string $company, string $from, string $to, ?string $source = null, int $page = 1, int $size = self::PAGE): ?array
    {
        $days = new Span(CarbonImmutable::parse($from), CarbonImmutable::parse($to));
        $source = $source === '' ? null : $source;
        $trace = $this->lineage->of(new FigureReference(Ordered::ID, $company, $days, $source), $reader, $page, $size);
        if ($trace === null) return null;
        $voices = array_map(static fn (Voice $one): array => self::voice($one, $days), $trace->figure->voices);
        $names = array_column($voices, 'name', 'id');
        $together = $trace->figure->together;
        $counted = $together?->state === Together::TOLD ? array_filter($voices, static fn (array $one): bool => in_array($one['standing'], [Voice::SPEAKS, Voice::PARTLY], true)) : ($source === null ? [] : $voices);

        return [
            'company' => $company, 'from' => $from, 'to' => $to, 'source' => $source, 'definition' => $trace->figure->figure->definition,
            'total' => $together === null ? null : self::total($together, $names), 'voices' => $voices,
            // من في الرقم وليس كلُّ ما له لهذه الأيّام هنا، لم يُقرأ أو أُزيل: فالرقمُ أقلُّ ممّا طُلب. ومن لا يقول أحدٌ إلى أين قُرئ
            'missing' => array_values(array_column(array_filter($counted, static fn (array $one): bool => $one['reach']['is_whole'] === false), 'name')),
            'lacks' => self::lacks($counted),
            'unsure' => array_values(array_column(array_filter($counted, static fn (array $one): bool => $one['reach']['is_whole'] === null), 'name')),
            'records' => array_map(static fn (array $one): array => [
                'source' => $one['source'], 'source_name' => $names[$one['source']] ?? 'مصدر محذوف', 'dataset' => $one['dataset'], 'key' => $one['key'], 'number' => (string) ($one['number'] ?? $one['key']), 'day' => $one['day'],
                'state' => $one['state'], 'state_label' => Words::word('orders', 'state', $one['state']), 'states' => $one['states'], 'seen_at' => $one['seen_at'], 'taken_at' => $one['taken_at'],
            ] + self::amount(Money::of((string) $one['amount'], (string) $one['currency'])), $trace->records),
            'page' => $trace->page, 'pages' => $trace->pages, 'all' => $trace->all,
        ];
    }

    /**
     * الرقمُ وحدَه لأيّامٍ بعينها، يُعرض بجانب المفوتر ولا يُجمع معه. null = لا متجرَ لهذه الشركة يقرؤه هذا الحساب.
     *
     * @return ?array{state: string, why: ?string, amounts: list<array<string, string>>, orders: int, again: int, asked: int, missing: list<string>, unsure: list<string>, lacks: ?string, voices: int}
     */
    public function beside(User $reader, string $company, string $from, string $to): ?array
    {
        if (! in_array($company, Ordered::companies($reader), true) || ($told = $this->of($reader, $company, $from, $to, size: 1)) === null || $told['total'] === null) return null;

        return array_intersect_key($told['total'], array_flip(['state', 'why', 'amounts', 'orders', 'again', 'asked'])) + ['missing' => $told['missing'], 'unsure' => $told['unsure'], 'lacks' => $told['lacks'], 'voices' => count($told['voices'])];
    }

    /** ممَّ ينقص الرقمُ ولماذا، أو null حيث لا يُعرف نقص @param array<array<string, mixed>> $voices */
    private static function lacks(array $voices): ?string
    {
        $names = static fn (bool $isCleared): string => implode('، و', array_column(array_filter($voices, static fn (array $one): bool => $one['reach']['is_whole'] === false && $one['reach']['is_cleared'] === $isCleared), 'name'));
        $said = array_filter([($unread = $names(false)) === '' ? null : "لم يُقرأ {$unread} كاملاً لهذه الأيام", ($cleared = $names(true)) === '' ? null : "أُزيل بمدة الحفظ بعض ما قاله {$cleared} لهذه الأيام"]);

        return $said === [] ? null : implode('، و', $said);
    }

    /** @return array{currency: string, label: string, amount: string, text: string} */
    public static function amount(Money $one): array
    {
        return ['currency' => $one->currency, 'label' => $label = CurrencyCode::label($one->currency), 'amount' => $one->rounded()->toString(), 'text' => $one->forHumans() . ' ' . $label];
    }

    /** @return array<string, mixed> */
    private static function voice(Voice $one, Span $days): array
    {
        return ['id' => $one->source, 'name' => $one->name, 'provider' => $one->provider, 'orders' => $one->facts, 'amounts' => array_map(self::amount(...), $one->amounts), 'standing' => $one->standing, 'standing_label' => Voice::STANDINGS[$one->standing],
            'booked' => $one->booked, 'is_later' => $one->isLater, 'until' => $one->until, 'taken_at' => $one->takenAt, 'reach' => $reach = Reach::of($one->covered, $days),
            // صفرٌ ممّا لم يُقرأ كلُّه ليس «لم يُطلب شيء»
            'is_unknown' => $one->facts === 0 && $reach['is_whole'] !== true];
    }

    /**
     * @param  array<string, string>  $names
     * @return array{state: string, why: ?string, amounts: list<array<string, string>>, orders: int, again: int, asked: int, speaks: list<array{from: ?string, to: ?string, sources: list<string>, by: ?string, at: ?string, because: ?string}>}
     */
    private static function total(Together $one, array $names): array
    {
        return ['state' => $one->state, 'why' => $one->why(), 'amounts' => array_map(self::amount(...), $one->amounts), 'orders' => $one->facts, 'again' => $one->again, 'asked' => $one->asked,
            'speaks' => array_values(array_map(static fn (Speaks $part): array => ['from' => $part->from, 'to' => $part->to, 'sources' => array_map(static fn (string $id): string => $names[$id] ?? 'مصدر محذوف', $part->sources), 'by' => $part->by, 'at' => $part->at, 'because' => $part->because], $one->parts))];
    }
}
