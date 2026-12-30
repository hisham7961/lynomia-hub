<?php

namespace App\Support\Insights\Commerce;

use App\Support\Metrics\Commerce\CustomerBook;

/**
 * **عملاءُ مهمّون توقّفوا عن الشراء.** الحكمُ في `CustomerBook::lapsed`: بإيقاع العميل نفسِه، والمهمُّ من الفئة أ.
 * ومن توقّف قبل أكثرَ من `FRESH_DAYS` خبرٌ قديمٌ مكانُه الشاشة: لا يُنبَّه عليه، ويُغلق تنبيهُه فلا يشغل خانةَ غيره.
 * ويُغلق كذلك حين يشتري.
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

    public function followUp(): CaseFollowUp
    {
        return new CustomerFollowUp();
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
        $fresh = array_filter($lapsed['rows'], fn (array $r) => $r['silent'] <= self::FRESH_DAYS);
        $hold = array_keys($fresh);   // الأكبرُ شراءً أوّلاً كما في الكتاب
        $fresh = array_slice(array_filter($fresh, fn (array $r) => $r['important']), 0, self::MAX_OPEN, true);
        $names = $book->labels(array_keys($fresh));
        $raise = [];
        foreach ($fresh as $key => $r) {
            $raise[$key] = ['title' => 'توقّف عن الشراء «' . $names[$key] . '»', 'subject' => mb_substr($names[$key], 0, 120), 'fields' => ['partner'],
                'body' => "آخرُ أمرٍ مؤكّد {$r['last']}، أي قبل " . \App\Support\Platform\Counted::of($r['silent'], 'day') . ". وكان يشتري كلَّ {$r['every']} يوماً تقريباً.",
                'link' => route('companycustomers.index', ['company' => $companyId], false) . '#lapsed'];
        }

        // من خرج من الفئة أ ولم يشترِ يبقى تنبيهُه ما بقي حديثاً
        return ['raise' => $raise, 'hold' => $hold, 'still' => array_keys($lapsed['rows'])];
    }
}
