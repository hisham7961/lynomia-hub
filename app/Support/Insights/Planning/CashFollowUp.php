<?php

namespace App\Support\Insights\Planning;

use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Metrics\Planning\CashAhead;

/** مهمّةُ تدبير نقدٍ يضيق: بلا مبلغ، وما يُفحص من أرقام الشاشة نفسِها */
final class CashFollowUp extends CaseFollowUp
{
    public function watch(): CaseWatch
    {
        return new CashWatch();
    }

    protected function remedy(): string
    {
        return 'cash';
    }

    protected function words(string $companyId, array $cases): ?array
    {
        $r = CashAhead::forCompany($companyId)->run();
        $below = $r['expected']['below'] ?? null;

        return $below === null ? null : ['title' => 'تدبير نقد ' . self::company($companyId) . ' قبل ' . $below['day'],
            'body' => "يُتوقع أن ينزل النقدُ عن الحدّ يومَ {$below['day']}.\n\nممّا يُفحص: ما على العملاء ولم يُسدَّد، وما يمكن تأجيلُه من فواتير المورّدين قبل ذلك اليوم، والتزاماتٌ تتجدّد قبله. والأرقامُ في الشاشة لمن يملك رؤيتَها."];
    }

    protected function seen(User $u, string $companyId): array
    {
        return (CashAhead::for($u, $companyId)->run()['expected']['below'] ?? null) === null ? [] : [CashWatch::CASE];
    }

    protected function screen(string $companyId, bool $absolute = true): string
    {
        return route('companyoutlook.index', ['company' => $companyId, 'part' => 'cash'], $absolute);
    }

    public static function named(string $companyId): string
    {
        return self::company($companyId);
    }
}
