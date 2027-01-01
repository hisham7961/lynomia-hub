<?php

namespace App\Support\Access;

use App\Models\Role;
use App\Models\User;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/CompanyContext.php
 *
 * **أيرى الحسابُ كلَّ الشركات، أم ما كُتب له منها؟** (`users.company_reach`)
 *
 * - `all` يراها كلَّها. و`listed` ما في `users.companies` وحدَه، فقائمةٌ فارغة لا شركةَ فيها.
 * - وغيابُها (قبل الترحيل، أو صفٌّ عاد من نسخةٍ أقدم منه) يُقرأ كما كان يومَه: الفارغةُ كلُّ الشركات.
 * - وحسابٌ يُفتح بلا شركةٍ ولا نطاقٍ مكتوب مغلقٌ: `listed` بلا شركة. من أراد «الكلّ» كتبها.
 * - وقائمةٌ فيها شركةٌ تَحصر ولو كُتب معها `all`: الأضيقُ هو النافذ.
 *
 * ومن كتبها ومتى يُكتب هنا وحدَه، عند حفظ الحساب من أيِّ باب. وما كتبه مالكٌ مؤكَّدٌ بكتابته، وما كتبه غيرُه أو كان
 * قبل هذا العمود ينتظر مالكاً يؤكّده أو يحصره.
 */
final class CompanyReach
{
    public const ALL = 'all';

    public const LISTED = 'listed';

    /** ما يُكتب لحسابٍ جديدٍ لم يُذكر له شيء. وللاختبارات `null`: حساباتُها حساباتُ ما قبل العمود (`Tests\TestCase`) */
    public static ?string $unstated = self::LISTED;

    public const CONFIRMED = 'تأكيد رؤية كل الشركات';

    public static function ready(): bool
    {
        return SchemaCache::hasColumn('users', 'company_reach');
    }

    /** لا قائمةَ له، فهل ذلك «لا شركة»؟ */
    public static function none(mixed $user): bool
    {
        if ($user instanceof User && $user->exists && ! array_key_exists('company_reach', $user->getAttributes()) && self::ready()) {
            // قُرئ الحسابُ بلا هذا العمود: يُسأل عنه ولا يُفترض
            return User::withTrashed()->whereKey($user->getKey())->value('company_reach') === self::LISTED;
        }

        return ($user->company_reach ?? null) === self::LISTED;
    }

    /** أعمدةٌ تكفي لسؤال `hub_company_ids` عن حسابٍ لم يُقرأ كلُّه @param list<string> $and @return list<string> */
    public static function columns(array $and): array
    {
        return self::ready() ? [...$and, 'company_reach'] : $and;
    }

    /** عند حفظ الحساب */
    public static function mark(User $u): void
    {
        if (! self::ready()) {
            $u->offsetUnset('company_reach');   // شيفرةٌ سبقت ترحيلَها تعمل كما كانت

            return;
        }
        $list = array_filter((array) $u->companies);
        // من كتب شركاتٍ فقد حصره بها، وقائمةٌ أُفرغت لا تصير «الكلّ» بفراغها
        if ($u->isDirty('companies') && ! $u->isDirty('company_reach')
            && ($list !== [] || ($u->exists && array_filter((array) json_decode((string) $u->getRawOriginal('companies'), true)) !== []))) {
            $u->company_reach = self::LISTED;
        }
        if (! $u->exists && $u->company_reach === null && self::$unstated !== null) $u->company_reach = self::$unstated;
        if (! $u->isDirty('company_reach')) return;
        if (! in_array($u->company_reach, [null, self::ALL, self::LISTED], true)) throw new \InvalidArgumentException('نطاقُ شركاتٍ غيرُ معروف: ' . $u->company_reach);

        $by = auth()->user();
        $owner = $by instanceof User && hub_is_owner($by);
        $u->forceFill(['company_reach_at' => now(), 'company_reach_by' => $by?->getAuthIdentifier(),
            'company_reach_ok_at' => $owner ? now() : null, 'company_reach_ok_by' => $owner ? $by->id : null]);
    }

    /** من يرى كلَّ الشركات وليس مالكاً ولا عميلاً. ومن له منحٌ مؤرَّخة تحدّه فليس منهم @return Collection<int, User> */
    public static function wide(): Collection
    {
        $all = self::people()->with('role')->get()->filter(self::unbound(...));

        return $all->sortBy([fn (User $a, User $b) => [$a->company_reach_ok_at !== null, $a->name, $a->id] <=> [$b->company_reach_ok_at !== null, $b->name, $b->id]])->values();
    }

    /** ومن لم يؤكّده مالكٌ بعد */
    public static function waiting(): int
    {
        return self::ready() ? self::wide()->whereNull('company_reach_ok_at')->count() : 0;
    }

    private static function unbound(User $u): bool
    {
        return ! hub_is_client($u) && CompanyGrants::listed($u) === null;
    }

    /** @return Builder<User> */
    private static function people(): Builder
    {
        return User::query()->where('status', User::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('company_reach')->orWhere('company_reach', self::ALL))
            ->where(fn ($q) => $q->whereNull('role_id')->orWhereNotIn('role_id', Role::query()->where('is_owner', true)->select('id')));
    }

    /** مالكٌ يقول: نعم، يرى كلَّ الشركات. وتُكتب «الكلّ» إن لم تكن مكتوبة */
    public static function confirm(User $owner, User $of): void
    {
        $of->forceFill(['company_reach' => self::ALL])->save();
        $of->forceFill(['company_reach_ok_at' => now(), 'company_reach_ok_by' => $owner->id])->save();
        hub_audit(self::CONFIRMED, 'users', $of->id, $of->name, ['after' => ['company_reach' => self::ALL]]);
    }
}
