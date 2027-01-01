<?php

namespace App\Support\Law\Advisers;

use App\Models\AccountActivation;
use App\Models\User;
use App\Support\Access\CompanyReach;
use Illuminate\Support\Str;

/**
 * حسابُ المستشار من خارج المنشأة. نوعٌ ثالثٌ يُكتب يومَ يُفتح ولا يتبدّل: لا يصير الموظفُ مستشاراً ولا المستشارُ موظفاً، فما فُتح
 * للأول لا يبقى مع الثاني.
 */
final class AdviserAccount
{
    /** يُنادى قبل كلِّ حفظ */
    public static function guard(User $u): void
    {
        if ($u->exists && $u->isDirty('account_type') && in_array(User::ADVISER, [$u->account_type, $u->getOriginal('account_type')], true)) {
            throw new \LogicException('نوعُ حساب المستشار لا يتبدّل: يُفتح له حسابٌ آخر');
        }
        if (! $u->isAdviser()) return;
        $u->forceFill(['role_id' => null, 'companies' => [], 'clients' => []] + (CompanyReach::ready() ? ['company_reach' => CompanyReach::LISTED] : []));
    }

    /** بلا كلمة مرورٍ يعرفها أحد: يضعها هو من رابطٍ يصل بريدَه */
    public static function open(string $name, string $email): User
    {
        return User::create([
            'name' => $name, 'email' => $email, 'status' => User::STATUS_ACTIVE, 'account_type' => User::ADVISER,
            'password' => Str::random(64), 'password_changed_at' => null,
        ] + (CompanyReach::ready() ? ['company_reach' => CompanyReach::LISTED, 'companies' => []] : []) + (hub_has_col('users', 'password_set_by') ? ['password_set_by' => null] : []));
    }

    /** أوضع كلمتَه يوماً؟ */
    public static function isIn(User $u): bool
    {
        return $u->password_changed_at !== null;
    }

    /** رابطُ التفعيل، وما سبقه منه لا يعمل بعده */
    public static function write(User $u): void
    {
        AccountActivation::query()->where('user_id', $u->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        AccountActivation::issue($u);
    }
}
