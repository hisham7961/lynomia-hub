<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Commerce\StockScreen;
use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Unavailable;
use App\Support\Sources\MirrorScope;

/** **«ماذا سينفد ومتى؟»** — أرقامُ شاشة المخزون نفسُها (`StockBook`). كميّاتٌ وأيّام بلا قيمةٍ ماليّة. */
final class StockCoverTool implements AskTool
{
    private const NOTE = StockBook::UNITS . ' `unit` وحدةُ الصنف، و`null` يعني لم يذكرها المصدر. ' . Coverage::RETURNS . ' ولا قيمةَ ماليّةَ للمخزون في المصدر فلا تُقدّرها. '
        . '`days_of_cover` = المتاحُ على معدّل البيع اليوميّ لآخر ٩٠ يوماً، وأيّامُ نفاد الصنف تُنزل معدّلَه. '
        . '`suggested_quantity` اقتراحٌ يُراجعه إنسان، و`null` يعني لا اقتراحَ لسببِه في `why`: لا تكتب مكانَه رقماً. ولا تعِد بإنشاء أمر شراء.';

    public function key(): string
    {
        return 'hub_stock_cover';
    }

    public function modules(): array
    {
        return ['stock'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (MirrorScope::areaCompanies('stock', $u) === []) return null;

        return [
            'description' => 'ماذا سينفد من مخزون شركةٍ ومتى: المتاحُ والبيعُ اليوميّ وأيّامُ التغطية وما طُلب من المورّد ولم يصل، والكميّةُ المقترحة. '
                . '**استعملها لكلِّ سؤالٍ عن نفاد الأصناف أو إعادة الطلب.** بلا `state` تعيد ما يحتاج قراراً، الأعجلُ أوّلاً.',
            'properties' => [
                'company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
                'state' => ['type' => 'string', 'enum' => array_keys(StockScreen::filters()), 'description' => implode(' · ', array_map(fn ($k, $n) => "{$k}: {$n}", array_keys(StockScreen::filters()), StockScreen::filters()))],
                'item' => ['type' => 'string', 'description' => 'جزءٌ من اسم صنفٍ أو رمزِه، بدلَ `state`'],
            ],
        ];
    }

    public function check(array $args): ?string
    {
        return isset($args['item'], $args['state']) ? 'إمّا `item` وإمّا `state`' : null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(MirrorScope::areaCompanies('stock', $u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $find = trim((string) ($args['item'] ?? ''));
        $s = StockScreen::read($u, $c->id, $find === '' ? (string) ($args['state'] ?? 'needs') : 'all', 1, $find, self::rows());
        if ($s['state'] !== 'ok') return AskToolResult::unavailable((string) $s['reason']);

        $rows = array_map(fn (array $r) => ['item' => $r['name'], 'state' => StockBook::STATES[$r['state']], 'unit' => $r['unit'], 'available' => $r['free'], 'sold_per_day' => $r['rate'], 'days_of_cover' => $r['cover'], 'runs_out' => $r['runs_out'],
            'ordered_not_received' => $r['incoming'], 'arrives' => $r['arrives'], 'planned_lead_days' => $r['lead'], 'suggested_quantity' => $r['suggest'], 'why' => $r['why'] ?? $r['suggest_why']], $s['rows']->items());
        $link = route('companystock.index', ['company' => $c->id]);
        // الأصنافُ تُصنَّف من المخزون والبيع والشراء معاً، فعمرُها عمرُ أقدمها
        $asOf = min(array_map(fn (string $k) => (string) $s[$k]['complete_through'], array_keys(array_filter(['stock' => true, 'sales' => $s['sales']['state'] === 'ok', 'purchases' => $s['purchases']['state'] === 'ok']))));
        $measured = [];
        foreach (['out', 'short', 'reorder', 'unknown'] as $k) {
            $measured[] = new MeasuredValue('عددُ الأصناف: ' . StockBook::STATES[$k], (string) $s['counts'][$k], 'count', null, $link, self::means($k), null, $asOf);
        }
        $more = $s['rows']->total() - count($rows);
        $note = implode(' ', array_filter(['الشركة: ' . $c->name . '.',
            $s['sales']['state'] === 'ok' ? null : 'معدّلُ البيع غيرُ معلوم: ' . $s['sales']['reason'] . '.',
            $s['purchases']['state'] === 'ok' ? null : 'ما طُلب من المورّدين غيرُ معلوم: ' . $s['purchases']['reason'] . '.',
            $rows === [] ? ($find === '' ? 'لا صنفَ في هذه الحال.' : 'لا صنفَ بهذا الاسم في مخزون الشركة.') : null,
            $more > 0 ? "وبقي {$more} صنفاً غيرَ معروض: قل إن القائمةَ جزءٌ." : null, ...array_unique([...$s['stock']['notes'], ...$s['sales']['notes'], ...$s['purchases']['notes']]), self::NOTE]));

        return AskToolResult::ok($rows, $measured, [], $note, $more > 0, ['companies' => [$c->id], 'purchases' => $s['purchases']['state'] !== Unavailable::NOT_PERMITTED]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        // ما طُلب من المورّد مقروءٌ بإذنه هو؛ وجوابٌ حُفظ قبل هذا المفتاح يُعدّ حاملاً له
        return $ids !== [] && array_diff($ids, MirrorScope::areaCompanies('stock', $u)) === []
            && (($seen['purchases'] ?? true) === false || array_diff($ids, MirrorScope::areaCompanies('purchases', $u)) === []);
    }

    private static function rows(): int
    {
        return \App\Support\Ai\Ask\AskPolicy::MAX_ROWS_PER_TOOL;
    }

    private static function means(string $state): string
    {
        return match ($state) {
            'out' => 'له معدّلُ بيعٍ ولا رصيدَ متاحاً',
            'short' => 'المتاحُ بمعدّل بيعه وما يصل قبل نفاده لا يكفيان حتى يصل طلبٌ جديد',
            'reorder' => 'المتاحُ والقادمُ لا يكفيان المهلةَ والاحتياط',
            default => 'ينقصه معدّلُ البيع أو وحدةُ القياس أو مهلةُ التوريد أو ما طُلب، فلم يُحكم عليه',
        };
    }
}
