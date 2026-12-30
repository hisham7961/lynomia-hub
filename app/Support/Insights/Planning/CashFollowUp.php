<?php

namespace App\Support\Insights\Planning;

use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Metrics\Planning\CashAhead;

/** مهمّةُ تدبير نقدٍ يضيق. نصُّها لا يقول إن النقدَ يضيق ولا متى: قد تُسند إلى من حُجب عنه رصيدُ البنوك، والسببُ في الشاشة لمن يفتحها */
final class CashFollowUp extends CaseFollowUp
{
    /** @param array<string, array<string, mixed>|null> $known الشركةُ ⇒ ما حسبه `CashAhead::run` لها في هذا الطلب، فلا يُقرأ الدفترُ ثانيةً */
    public function __construct(private readonly array $known = [])
    {
    }

    public function watch(): CaseWatch
    {
        return new CashWatch();
    }

    protected function remedy(): string
    {
        return 'cash';
    }

    protected function source(): string
    {
        return 'outlook-watch';
    }

    protected function words(string $companyId, array $cases): ?array
    {
        $r = $this->known[$companyId] ?? CashAhead::forCompany($companyId)->run();
        $below = $r['expected']['below'] ?? null;

        return $below === null ? null : ['title' => 'مراجعة تحصيل ' . self::company($companyId) . ' ودفعاتها القادمة',
            'body' => "ممّا يُفحص: ما على العملاء ولم يُسدَّد، وما يمكن تأجيلُه من فواتير المورّدين، والتزاماتٌ تتجدّد قريباً. والسببُ والأرقامُ في الشاشة لمن يملك رؤيتَها."];
    }

    protected function seen(User $u, string $companyId): array
    {
        $r = $this->known[$companyId] ?? CashAhead::for($u, $companyId)->run();

        return ($r['expected']['below'] ?? null) === null ? [] : [CashWatch::CASE];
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
