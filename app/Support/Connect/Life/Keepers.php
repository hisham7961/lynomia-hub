<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;

/**
 * **من يدير حساباتِ المصادر**: المالكُ، أو من يحمل المفتاحَ الدقيق `connect` على وحدة `apis`؛ في شركاته وحدها، وحيث
 * فُعِّلت القدرة. ومن يرى الوحدةَ وحدَها يقرأ الصحّةَ ولا يغيّر شيئاً.
 */
final class Keepers
{
    public const MODULE = 'apis';

    public const KEY = 'connect';

    /** لماذا لا يرى هذا الحسابُ حساباتِ المصادر؟ null = يراها (في شركاته). وهي على مستوى الشركة فلا تُجزَّأ لمن حُدّ */
    public static function denied(?User $user): ?string
    {
        if ($user === null || hub_is_client($user)) return 'هذه الشاشةُ لفريق المنشأة';
        // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: لا شاشةَ تسأل جدولاً لم يُنشأ
        if (! SchemaCache::hasTable('connect_hooks')) return 'الموصلات غير جاهزة بعد: لم يُستكمل تحديث قاعدة البيانات';
        if (! hub_can($user, self::MODULE, 'v')) return 'الموصلات لمن يرى وحدة «التكاملات و APIs»';
        if (hub_client_ids($user) !== null || hub_scoped($user)) return 'حسابك محدود بعملاء أو مشاريع، والموصلات على مستوى الشركة';

        return null;
    }

    public static function sees(?User $user): bool
    {
        return self::denied($user) === null;
    }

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
        return self::sees($user) && hub_can($user, self::MODULE, self::KEY) ? self::among($user, $only) : [];
    }

    /**
     * @param  list<string>|null  $only
     * @return list<string> الشركاتُ التي يرى حساباتِها وصحّتَها
     */
    public static function readers(?User $user, ?array $only = null): array
    {
        return self::sees($user) ? self::among($user, $only) : [];
    }

    /** الحسابُ لمن يراه، أو ٤٠٤: من لا يراه لا يعرف أهو موجود */
    public static function account(?User $user, string $id, bool $isToChange = false): ConnectAccount
    {
        $account = ConnectAccount::query()->find($id);
        $its = $account === null ? [] : ($isToChange ? self::companies(...) : self::readers(...))($user, [(string) $account->company_id]);

        return $account !== null && $its !== [] ? $account : abort(404);
    }

    /** أيقرأ الآن ما كُتب له رابطُه يومَ كان يقرؤه؟ @param  'account'|'source'  $what */
    public static function mayRead(?User $user, string $what, string $id): bool
    {
        $company = ($what === 'source' ? ConnectSource::query() : ConnectAccount::query())->whereKey($id)->value('company_id');

        return $company !== null && self::readers($user, [(string) $company]) !== [];
    }

    /** مصدرٌ لمن يدير شركتَه الآن، أو يراها، أو ٤٠٤. ومن يملك الحسابَ وحدَه يفصله ولا يسترجع ما أُسند منه إلى غيره */
    public static function source(?User $user, string $id, bool $isToChange = true): ConnectSource
    {
        $source = ConnectSource::query()->find($id);
        $its = $source === null ? [] : ($isToChange ? self::companies(...) : self::readers(...))($user, [(string) $source->company_id]);

        return $source !== null && $its !== [] ? $source : abort(404);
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
