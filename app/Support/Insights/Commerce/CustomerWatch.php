<?php

namespace App\Support\Insights\Commerce;

use App\Support\Metrics\Commerce\CustomerBook;

/**
 * **عملاءُ مهمّون توقّفوا عن الشراء.** الحكمُ في `CustomerBook::lapsed`: بإيقاع العميل نفسِه، والمهمُّ من الفئة أ.
 * ومن توقّف قبل أكثرَ من `FRESH_DAYS` لا يُنبَّه عليه أوّلَ مرّة: خبرٌ قديمٌ مكانُه الشاشة. ويُغلق التنبيهُ حين يشتري.
 */
final class CustomerWatch extends CaseWatch
{
    public const FRESH_DAYS = 180;

    public function feature(): string
    {
        return 'sales.customer_watch';
    }

    public function domain(): string
    {
        return 'customers';
    }

    public function kind(): string
    {
        return 'customer_followup';
    }

    public function module(): string
    {
        return 'fin';
    }

    protected function linked(string $companyId): bool
    {
        return self::mirrored($companyId);
    }

    protected function cases(string $companyId): ?array
    {
        $book = CustomerBook::forCompany($companyId);
        if (! $book->coverage->isWhole()) return null;
        $lapsed = $book->lapsed();
        if ($lapsed['state'] !== 'ok') return null;
        $fresh = array_slice(array_filter($lapsed['rows'], fn (array $r) => $r['important'] && $r['silent'] <= self::FRESH_DAYS), 0, 2 * self::MAX_OPEN + count($this->open($companyId)), true);
        $names = $book->labels(array_keys($fresh));
        $raise = [];
        foreach ($fresh as $key => $r) {
            $raise[$key] = ['title' => 'توقّف عن الشراء «' . $names[$key] . '»', 'subject' => mb_substr($names[$key], 0, 120), 'fields' => ['partner'],
                'body' => "آخرُ أمرٍ مؤكّد {$r['last']}، أي قبل " . \App\Support\Platform\Counted::of($r['silent'], 'day') . ". وكان يشتري كلَّ {$r['every']} يوماً تقريباً.",
                'link' => route('companycustomers.index', ['company' => $companyId], false) . '#lapsed'];
        }

        // من لم يشترِ بعدُ يبقى تنبيهُه وإن خرج من الفئة أ أو طال صمتُه
        return ['raise' => $raise, 'hold' => array_keys($lapsed['rows'])];
    }
}
