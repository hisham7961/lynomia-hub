<?php

namespace App\Support\Insights\Commerce;

use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Sources\MirrorScope;

/** **أصنافٌ تنفد قبل وصول توريدها.** الحكمُ في `StockBook`، وهنا من يُنبَّه ومتى يُغلق: حين يكفي الصنفُ أو يتوقّف بيعُه. */
final class StockWatch extends CaseWatch
{
    public function feature(): string
    {
        return 'supply.stockout_watch';
    }

    public function domain(): string
    {
        return 'supply';
    }

    public function kind(): string
    {
        return 'stockout_followup';
    }

    public function module(): string
    {
        return 'stock';
    }

    public function followUp(): CaseFollowUp
    {
        return new StockFollowUp();
    }

    protected function linked(string $companyId): bool
    {
        return MirrorScope::areaForCompany('stock', $companyId)->isNotEmpty();
    }

    protected function cases(string $companyId): ?array
    {
        $book = StockBook::forCompany($companyId);
        if (! $book->isWhole()) return null;
        $rows = $book->rows();
        $short = array_filter($rows, fn (array $r) => in_array($r['state'], ['out', 'short'], true));
        // الأكثرُ أثراً في المبيعات أوّلاً، ثم الأعجل. وبلا تصنيفٍ معلومٍ يبقى ترتيبُ الأعجل
        $rank = array_map(fn (array $e) => $e['rank'] ?? PHP_INT_MAX, ProductClasses::forCompany($companyId)['entries']);
        $first = fn ($a, $b) => ($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX) ?: ($rows[$a]['cover'] ?? 0) <=> ($rows[$b]['cover'] ?? 0) ?: strcmp((string) $a, (string) $b);
        uksort($short, $first);
        $short = array_slice($short, 0, self::MAX_OPEN, true);
        // ما صار مجهولاً لا يُقال إنه تعافى
        $still = array_keys(array_filter($rows, fn (array $r) => in_array($r['state'], ['out', 'short', 'unknown'], true)));
        usort($still, $first);

        $names = $book->labels(array_keys($short));
        $raise = [];
        foreach ($short as $key => $r) {
            $raise[$key] = ['title' => ($r['state'] === 'out' ? 'نفد «' : 'ينفد قبل وصول التوريد «') . $names[$key] . '»', 'subject' => mb_substr($names[$key], 0, 120), 'body' => self::sentence($r),
                'link' => route('companystock.item', ['company' => $companyId, 'item' => $key], false)];
        }

        return ['raise' => $raise, 'hold' => $still, 'still' => $still];
    }

    /** ممّا يراه قارئُ المخزون وحدَه: ما طُلب من المورّد له إذنُه، فلا يُذكر هنا @param array<string, mixed> $r */
    private static function sentence(array $r): string
    {
        return 'المتاحُ ' . $r['free'] . '، والبيعُ نحو ' . $r['rate'] . ' كلَّ يوم' . ($r['state'] === 'out' ? '، ولا رصيدَ متاحاً الآن.' : '، فيكفي ' . \App\Support\Platform\Counted::of((int) $r['cover'], 'day') . '.');
    }
}
