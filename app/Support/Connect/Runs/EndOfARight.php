<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectAccount;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Way\Signing;
use Illuminate\Support\Facades\DB;

/**
 * قال مزوّدٌ إنّ حقَّ حسابٍ انتهى: يقف الحسابُ كلُّه، أيّاً كان من سمعه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/EndOfARight.php
 */
final readonly class EndOfARight
{
    public function __construct(private AccountDesk $accounts) {}

    /** بماذا يمضي من سأل: الرفضُ كما جاء، أو أنّه قيل عن حقٍّ لم يعد الحسابُ يحمله */
    public function heard(ConnectAccount $account, Refused $refused): Refused
    {
        return $refused->why !== Refused::AUTHORITY_ENDED || $this->of($account, $refused->right) ? $refused : new Refused(Refused::RIGHT_REPLACED);
    }

    /**
     * @param  list<int>|null  $right  الذي قيل عنه، كما تقوله {@see Signing::rightOf()}؛ وnull لأيِّ حقٍّ يحمله
     * @return bool هل هو الحقُّ الذي يحمله الحساب
     */
    public function of(ConnectAccount $account, ?array $right = null): bool
    {
        return DB::transaction(function () use ($account, $right): bool {
            // من يعطي حقّاً آخرَ يقفل هذا الصفّ، فيُعرف هنا أيُّهما سبق
            $held = ConnectAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($right !== null && $right !== Signing::rightOf($held)) return false;
            if ($held->state !== ConnectAccount::NEEDS_AUTHORITY) $this->accounts->rightEnded($held);

            return true;
        });
    }
}
