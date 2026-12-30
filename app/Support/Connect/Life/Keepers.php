<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;

/**
 * **من يدير حساباتِ المصادر**: المالكُ، أو من يحمل المفتاحَ الدقيق `connect` على وحدة `apis`؛ في شركاته وحدها، وحيث
 * فُعِّلت القدرة. ومن يرى الوحدةَ وحدَها يقرأ الصحّةَ ولا يغيّر شيئاً.
 */
final class Keepers
{
    public const MODULE = 'apis';

    public const KEY = 'connect';

    public static function holds(?User $user, string $company): bool
    {
        return self::companies($user, [$company]) !== [];
    }

    /**
     * @param  list<string>|null  $only  تضييقٌ لا يوسّع
     * @return list<string> الشركاتُ التي يدير حساباتِها
     */
    public static function companies(?User $user, ?array $only = null): array
    {
        return hub_can($user, self::MODULE, self::KEY) ? self::among($user, $only) : [];
    }

    /**
     * @param  list<string>|null  $only
     * @return list<string> الشركاتُ التي يرى حساباتِها وصحّتَها
     */
    public static function readers(?User $user, ?array $only = null): array
    {
        return hub_can($user, self::MODULE, 'v') ? self::among($user, $only) : [];
    }

    /** الحسابُ لمن يراه، أو ٤٠٤: من لا يراه لا يعرف أهو موجود */
    public static function account(?User $user, string $id, bool $isToChange = false): ConnectAccount
    {
        $account = ConnectAccount::query()->find($id);
        $its = $account === null ? [] : ($isToChange ? self::companies(...) : self::readers(...))($user, [(string) $account->company_id]);

        return $account !== null && $its !== [] ? $account : abort(404);
    }

    /** مصدرٌ لمن يدير شركتَه الآن، أو ٤٠٤. ومن يملك الحسابَ وحدَه يفصله ولا يسترجع ما أُسند منه إلى غيره */
    public static function source(?User $user, string $id): ConnectSource
    {
        $source = ConnectSource::query()->find($id);

        return $source !== null && self::holds($user, (string) $source->company_id) ? $source : abort(404);
    }

    /**
     * @param  list<string>|null  $only
     * @return list<string>
     */
    private static function among(?User $user, ?array $only): array
    {
        $allowed = hub_company_ids($user);
        if ($only !== null) $allowed = $allowed === null ? array_values(array_unique($only)) : array_values(array_intersect($allowed, $only));

        return CompanyFeatures::onlyEnabled(FactScope::FEATURE, $allowed);
    }
}
