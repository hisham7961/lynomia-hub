<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Platform\TwoPeople;

/**
 * أثرُ ملفِّ الكيانات: ما الذي تغيّر ويومُه، بلا قيمةِ حقيقةٍ ولا رقم. يقرؤه حاملُ راية التدقيق وحدَه: لا وحدةَ له، فلا يظهر
 * في سجل الشركة ولا في «آخر النشاطات» لمن يرى الشركةَ ولا يقرأ ملفَّها. وشركتُه المربوطةُ عليه لعزل المدقّقين.
 */
final class LawLog
{
    /** @param array<string, mixed> $extra */
    public static function write(string $action, LegalEntity|Company $of, string $what, array $extra = []): void
    {
        $company = $of instanceof Company ? $of->id : $of->verified()->orderBy('verified_at')->orderBy('id')->value('company_id');
        hub_audit($action, null, null, ($of instanceof Company ? (string) $of->name_ar : $of->name()) . ': ' . $what, $extra + ['company_id' => $company]);
    }

    /** المالكُ تحقّق ممّا كتبه هو: مسموحٌ له وحدَه، ويُسجَّل استثناءً (`TwoPeople`) @param list<string> $hands ومن أعدّه غيرُ من كُتب على صفِّه */
    public static function ownerDecidedOwn(User $u, object $row, LegalEntity|Company $of, string $what, array $hands = []): void
    {
        if (hub_is_owner($u) && (TwoPeople::isOwn($u, $row) || in_array((string) $u->id, $hands, true))) self::write(TwoPeople::AUDIT_OWNER_SELF, $of, $what, ['reason' => 'كاتبُه هو من تحقّق منه، ومسموحٌ للمالك وحدَه']);
    }
}
