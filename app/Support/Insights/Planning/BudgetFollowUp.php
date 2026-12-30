<?php

namespace App\Support\Insights\Planning;

use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Metrics\Planning\Basis;

/** مهمّةُ مراجعةِ مصروفٍ يتجاوز موازنتَه */
final class BudgetFollowUp extends CaseFollowUp
{
    public function watch(): CaseWatch
    {
        return new BudgetWatch();
    }

    protected function remedy(): string
    {
        return 'budget';
    }

    protected function words(string $companyId, array $cases): array
    {
        return ['title' => 'مراجعة مصروف ' . self::company($companyId) . ' مقابل موازنة السنة',
            'body' => "المصروفُ تجاوز موازنةَ السنة أو يُتوقع أن يتجاوزها.\n\nممّا يُفحص: أيُّ حسابات المصروف زاد (قائمةُ الدخل في «دفاتر الشركة»)، وأيُّها يتكرّر، وهل تغيّر ما بُنيت عليه الموازنةُ فتُكتب لها نسخةٌ جديدة."];
    }

    /** بلا راصدٍ لا يُفتح: التجاوزُ حكمُه هو */
    protected function seen(User $u, string $companyId): array
    {
        return [];
    }

    protected function screen(string $companyId, bool $absolute = true): string
    {
        return route('companyoutlook.index', ['company' => $companyId, 'basis' => Basis::EXPENSE, 'part' => 'budget'], $absolute);
    }

    public static function named(string $companyId): string
    {
        return self::company($companyId);
    }
}
