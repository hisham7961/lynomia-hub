<?php

namespace App\Support\Insights\Commerce;

use App\Models\User;
use App\Support\Metrics\Commerce\CustomerBook;

/** مهمّةُ التواصل مع عملاءَ توقّفوا: عددُهم فيها، وأسماؤهم في الشاشة لمن يراها */
final class CustomerFollowUp extends CaseFollowUp
{
    public function watch(): CaseWatch
    {
        return new CustomerWatch();
    }

    protected function remedy(): string
    {
        return 'customer';
    }

    protected function words(string $companyId, array $cases): ?array
    {
        $n = count($cases);

        return $n === 0 ? null : ['title' => 'متابعة عملاء مهمّين توقّفوا عن الشراء في ' . self::company($companyId) . " ({$n})",
            'body' => "عملاءُ من الفئة أ كانوا يشترون بانتظام، ومضى على آخر أمرٍ لكلٍّ منهم أضعافُ فجوته المعتادة. العدد: {$n}.\nأسماؤهم وتواريخُ شرائهم في الشاشة، لمن يرى أسماءَ العملاء."
                . "\n\nلم يُقَس السبب. ممّا يُفحص: أمرٌ لم يُؤكَّد بعد، وصنفٌ نفد كانوا يشترونه، وشراءٌ عبر فرعٍ أو شركةٍ أخرى، وموسمُهم."];
    }

    protected function seen(User $u, string $companyId): array
    {
        $l = CustomerBook::forReader($u, $companyId)->lapsed();

        return array_keys(array_filter($l['rows'], fn (array $r) => $r['important'] && $r['silent'] <= CustomerWatch::FRESH_DAYS));
    }

    protected function screen(string $companyId, bool $absolute = true): string
    {
        return route('companycustomers.index', ['company' => $companyId], $absolute);
    }
}
