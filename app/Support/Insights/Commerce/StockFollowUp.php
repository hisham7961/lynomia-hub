<?php

namespace App\Support\Insights\Commerce;

use App\Models\User;
use App\Support\Metrics\Commerce\StockBook;

/** مهمّةُ توفيرِ أصنافٍ تنفد: تسمّيها ولا تطلب من مورّد */
final class StockFollowUp extends CaseFollowUp
{
    public function watch(): CaseWatch
    {
        return new StockWatch();
    }

    protected function remedy(): string
    {
        return 'supply';
    }

    protected function words(string $companyId, array $cases): ?array
    {
        $book = StockBook::forCompany($companyId);
        $rows = array_intersect_key($book->rows(), $cases);
        if ($rows === []) return null;
        $names = $book->labels(array_slice(array_keys($rows), 0, 10));
        $n = count($rows);
        $lines = array_map(fn (string $k) => '- ' . $names[$k] . ': ' . ($rows[$k]['state'] === 'out' ? 'نفد' : 'يكفي ' . \App\Support\Platform\Counted::of((int) $rows[$k]['cover'], 'day')), array_keys($names));

        return ['title' => 'توفير أصناف تنفد في ' . self::company($companyId) . " ({$n})",
            'body' => "أصنافٌ تنفد بمعدّل بيعها قبل أن يصل توريدُها:\n" . implode("\n", $lines) . ($n > 10 ? "\nوغيرُها " . ($n - 10) . ' في الشاشة.' : '')
                . "\n\nممّا يُفحص: أمرُ شراءٍ قائمٌ تأخّر، والكميّةُ المقترحةُ في الشاشة، ووحدةُ القياس في البيع والشراء. ولا ينشئ Hub أمرَ شراء."];
    }

    protected function seen(User $u, string $companyId): array
    {
        return array_keys(array_filter(StockBook::forReader($u, $companyId)->rows(), fn (array $r) => in_array($r['state'], ['out', 'short'], true)));
    }

    protected function screen(string $companyId, bool $absolute = true): string
    {
        return route('companystock.index', ['company' => $companyId], $absolute);
    }
}
