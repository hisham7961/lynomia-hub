<?php

namespace App\Support\Ai\Ask\Tools;

use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\BusinessDate;

/** **«من يدين لنا ومنذ متى؟»** (أو لمن ندين) — الأعمارُ في نهاية يوم من `Aging`. والأسماءُ لمن يراها وحدَه، ولغيره المجاميع */
final class BooksDebtTool extends BooksTool
{
    /** تحت سقف صفوف الأداة */
    private const PARTIES = 15;

    public function key(): string
    {
        return 'hub_books_debts';
    }

    protected function describe(): array
    {
        return [
            'description' => 'الذممُ المفتوحةُ في دفاتر شركةٍ وأعمارُها: كم لنا على العملاء (`receivable`) أو كم علينا للمورّدين (`payable`)، ومن صاحبُها، ومنذ متى. '
                . '**استعملها لكلِّ سؤالٍ عمّن لم يسدّد أو ما تأخّر.** بلا يومٍ تقرأ الأرصدةَ الآن.',
            'properties' => ['side' => ['type' => 'string', 'enum' => array_keys(Aging::SIDES)], 'day' => ['type' => 'string', 'description' => 'YYYY-MM-DD — الأرصدةُ في نهاية هذا اليوم'], 'company' => self::COMPANY],
        ];
    }

    public function check(array $args): ?string
    {
        return isset($args['day']) ? self::badDay($args['day'], 'day') : null;
    }

    protected function read(Books $b, string $company, array $args): AskToolResult
    {
        $side = $args['side'] ?? 'receivable';
        $s = Aging::summary($b, $side, $args['day'] ?? BusinessDate::today());
        if ($s['total'] === null) return AskToolResult::unavailable((string) ($s['reason'] ?? 'الرقمُ غيرُ متاح'));

        $source = route('companybooks.aging', ['company' => $b->companyId, 'side' => $side, 'day' => $s['as_of']], false);
        $asOf = (string) ($s['complete_through'] ?? 'غيرُ معلوم');
        $day = ['from' => (string) $s['as_of'], 'to' => (string) $s['as_of']];
        $m = fn (string $label, string $v, string $means, string $unit = 'currency') => new MeasuredValue($s['label'] . ' — ' . $label, $v, $unit, $unit === 'currency' ? (string) $s['currency'] : null, $source, $means, $day, $asOf);
        $measured = [$m('المجموع', $s['total'], (string) $s['definition']), $m('المتأخّر', $s['overdue'], 'المتبقّي ممّا مضى يومُ استحقاقه، قبل خصم دفعاتٍ لم تُطابَق'),
            $m('عددُ الأطراف', (string) $s['parties'], 'من له رصيدٌ مفتوح', 'count'), $m('عددُ السطور المفتوحة', (string) $s['documents'], 'فواتيرُ ودفعاتٌ غيرُ مطابَقة', 'count')];
        foreach ($s['buckets'] as $k) $measured[] = $m($k['label'], $k['amount'], 'المتبقّي بحسب أيّام التأخّر');

        $parties = Aging::parties($b, $side, $s['as_of'], 1, self::PARTIES);
        $rows = array_map(fn (array $p) => ['party' => $p['name'], 'total' => $p['total'], 'currency' => $s['currency'], 'oldest_due' => $p['oldest_due'], 'days_late' => $p['days_late'], 'standing' => $p['standing'], 'open_lines' => $p['documents']], $parties?->items() ?? []);

        return AskToolResult::ok($rows, $measured, [], self::note($company, $s,
            $b->names ? 'الصفوفُ هي الأكبرُ رصيداً' . ($s['parties'] > count($rows) ? '، وليست كلَّ الأطراف' : '') . '. و`oldest_due` أقدمُ استحقاقٍ مفتوح.' : 'لا أسماءَ أطرافٍ لهذا القارئ: قل له ذلك إن سأل مَن، وأعطِه المجاميعَ وأعمارَها.',
            'رصيدٌ سالبٌ دفعةٌ لم تُطابَق مع فاتورة. ولا تستنتج سببَ التأخّر.'),
            $s['parties'] > count($rows) && $b->names, ['companies' => [$b->companyId], 'names' => $b->names]);
    }
}
