<?php

namespace App\Support\Reports\Readers;

use App\Models\User;
use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Metrics\DateRange;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\Counted;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportReader;
use App\Support\Reports\ReportRun;

/** هامشُ أوامر البيع من `OrderMargins`: أوامرُ عملة الشركة وحدها، وما بعملةٍ أخرى يُقال عددُه ولا يُجمع معها */
final class MarginReader implements ReportReader
{
    /** @var array<string, mixed>|null */
    private ?array $a = null;

    /** @var array<int, list<array<string, mixed>>> */
    private array $pages = [];

    /** @var list<array<string, mixed>>|null */
    private ?array $all = null;

    public function __construct(private readonly User $u, private readonly ReportFilters $f)
    {
    }

    /** @return array<string, mixed> */
    private function read(int $page = 1, int $per = 1): array
    {
        /** @var DateRange $range */
        $range = $this->f->range;
        $first = OrderMargins::read($this->u, $this->f->company, $range, 'all', $page, $per, $this->a['currency'] ?? null);

        return $first;
    }

    /** @return array<string, mixed> */
    private function about(): array
    {
        return $this->a ??= $this->read();
    }

    public function answer(): array
    {
        $a = $this->about();
        $ok = $a['state'] === 'ok';
        $mine = $this->mine();
        $notes = $a['notes'];
        foreach ($a['sums'] as $s) if ($s['currency'] !== $a['currency']) $notes[] = 'وبعملة ' . CurrencyCode::label($s['currency']) . ' ' . Counted::of($s['orders'], 'sale') . '، هامشُها في مركز التسعير ولا يُجمع هنا.';
        $gaps = $ok && ($mine['incomplete'] ?? 0) > 0 ? [['code' => 'cost_missing', 'amount' => $mine['incomplete_revenue'], 'open' => null, 'text' => 'ناقصةُ التكلفة: ' . Counted::of($mine['incomplete'], 'sale') . '. لا هامشَ لها، ولا تدخل في المجموع.']] : [];

        return ['state' => $a['state'], 'reason' => $a['reason'], 'definition' => OrderMargins::DEFINITION, 'currency' => $a['currency'], 'period' => $a['period'], 'complete_through' => $a['complete_through'],
            'complete' => $ok && $this->awaits() === null && $gaps === [],
            'headline' => $ok ? ReportRun::measure('الهامش على ما عُرفت تكلفتُه', $mine['margin'] ?? null) : null,
            'measures' => $ok && $mine !== null ? [ReportRun::measure('مبيعاتُ الأوامر كلِّها', $mine['revenue']), ReportRun::measure('مبيعاتُ ما عُرفت تكلفتُه', $mine['whole_revenue']), ReportRun::measure('تكلفتُها', $mine['cost']),
                ReportRun::measure('نسبةُ الهامش', $mine['pct'], 'percent'), ReportRun::measure('أوامرُ ناقصةُ التكلفة', (string) $mine['incomplete'], 'count'), ReportRun::measure('أوامرُ بيعت بأقلَّ من تكلفتها', (string) $mine['losing'], 'count')] : [],
            'columns' => [ReportRun::column('name', 'الأمر'), ReportRun::column('day', 'اليوم', 'day'), ReportRun::column('customer', 'العميل'), ReportRun::column('revenue', 'المبيع', 'money'), ReportRun::column('cost', 'التكلفة', 'money'),
                ReportRun::column('margin', 'الهامش', 'money'), ReportRun::column('pct', 'النسبة', 'percent'), ReportRun::column('state', 'الحال')],
            'gaps' => $gaps, 'notes' => $notes, 'source_url' => route('pricing', ['view' => 'orders'] + $this->f->link(), false)];
    }

    /** @return array<string, mixed>|null */
    private function mine(): ?array
    {
        $a = $this->about();
        foreach ($a['sums'] as $s) if ($s['currency'] === $a['currency']) return $s;

        return null;
    }

    public function rows(int $page, int $per): array
    {
        $this->about();
        $rows = $this->all !== null ? array_slice($this->all, ($page - 1) * $per, $per) : ($this->pages[$page] ??= $this->read($page, $per)['rows']);

        return array_map(fn (array $r) => ReportRun::row(['name' => $r['name'], 'day' => $r['day'], 'customer' => $r['customer'], 'revenue' => $r['revenue'], 'cost' => $r['cost'], 'margin' => $r['margin'], 'pct' => $r['pct'],
            'state' => $r['missing'] > 0 ? 'ناقص: ' . Counted::of($r['missing'], 'entry_line') . ' بلا تكلفة' : 'مكتمل']), $rows);
    }

    public function count(): int
    {
        return $this->mine()['orders'] ?? 0;
    }

    public function hold(int $limit): string
    {
        $this->about();

        return sha1(serialize($this->all = $this->read(1, max(1, $limit))['rows']));
    }

    public function awaits(): ?string
    {
        $a = $this->about();
        $asked = $this->f->range?->to();

        return $a['state'] === 'ok' && $asked !== null && ($a['period']['to'] ?? $asked) < $asked ? $a['complete_through'] : null;
    }
}
