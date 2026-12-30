<?php

namespace App\Support\Connect\Way;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectStorage;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Made;
use App\Support\Connect\Manifest\ManifestCheck;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * أين وضع مزوّدٌ ما صنعه. العنوانُ من جواب، فلا يُصدَّق منه شيء: مضيفُه يسمّيه البيانُ كاملاً، أو قال شخصٌ «نعم» له لهذا
 * الحساب وحده، ولا يذهب معه شيءٌ منّا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Storehouse.php
 */
final readonly class Storehouse
{
    /** حروفُ عنوان، بلا الاثنتين اللتين يعدّهما بعضُهم نهايةً وغيرُهم لا. */
    private const ADDRESS = '~^https://(?<host>[a-z0-9.-]{4,253})(?:[/?][!"$-\[\]^-\~]*)?$~iD';

    private const LONGEST = 8_192;

    /** @throws Refused بلا كلمةٍ من العنوان */
    public function holdsFor(ConnectAccount $account, Made $made, #[SensitiveParameter] string $address): void
    {
        $host = self::hostOf($address) ?? throw new Refused(Refused::NOT_ASKED, 'storage_unfit');

        if (! $made->isNamed($host)) {
            $made->isOfAFamily($host) || throw new Refused(Refused::NOT_ASKED, 'storage_not_named');
            $this->isSaidYesTo($account, $host) || throw new Refused(Refused::NOT_ASKED, 'storage_not_approved');
        }
    }

    public static function hostOf(#[SensitiveParameter] string $address): ?string
    {
        if (strlen($address) > self::LONGEST || preg_match(self::ADDRESS, $address, $met) !== 1) {
            return null;
        }

        $host = strtolower($met['host']);

        return ManifestCheck::isAName($host) ? $host : null;
    }

    /** ما لم يتكلّم عنه أحدٌ بعدُ يُكتب كاملاً ليُحكم فيه. وآخرُ ما لُقي ينتظر مكانَ الذي قبله. */
    private function isSaidYesTo(ConnectAccount $account, string $host): bool
    {
        $its = static fn (): Builder => ConnectStorage::query()->where('company_id', $account->company_id)->where('connect_account_id', $account->id);
        $state = $its()->where('host', $host)->value('state');

        if ($state === null) {
            DB::transaction(static function () use ($account, $host, $its): void {
                $its()->where('state', ConnectStorage::ASKED)->update(['host' => $host, 'seen_at' => now()]) > 0
                    || ConnectStorage::query()->insertOrIgnore(['company_id' => $account->company_id, 'connect_account_id' => $account->id, 'host' => $host, 'state' => ConnectStorage::ASKED, 'waits' => 1, 'seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            });
        }

        return $state === ConnectStorage::APPROVED;
    }
}
