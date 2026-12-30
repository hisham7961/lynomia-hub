<?php

namespace App\Support\Access;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompanyGrant;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/CompanyAuthorityDesk.php
 *
 * **يفتح شركةً لشخصٍ بموعد، ويسحبها بسبب.**
 *
 * لا يمنح أحدٌ شركةً لا يراها، ولا لمدةٍ أطولَ ممّا هي له، ولا لنفسه. ومنحةٌ جديدة تحلّ محلَّ القائمة على
 * الشركة نفسها: تمديدُ الموعد قرارٌ جديد بصاحبه، والقديمُ يبقى في السجلّ.
 */
final class CompanyGrantDesk
{
    public const GIVEN = 'منح شركة بموعد';

    public const TAKEN_BACK = 'سحب منحة شركة';

    public const LIFTED = 'رفع قيد الشركات';

    public const LEAST_REASON = 10;

    private const REPLACED = 'حلّت محلَّها منحةٌ أحدث';

    /** ما يردّ المحاولة: الحقلُ الذي يُقال عنده والجملة */
    public const SAY = [
        'not_yours' => ['grant', 'منحُ الشركات لمن يملك إدارةَ المستخدمين'],
        'own_account' => ['grant', 'لا يمنح أحدٌ نفسَه، ولا يسحب من نفسه'],
        'owner_account' => ['grant', 'مالكُ النظام يرى كلَّ الشركات، فلا تفيده منحة'],
        'client_account' => ['grant', 'حسابُ العميل تحدّه عضويّتُه لا الشركات'],
        'account_off' => ['grant', 'الحسابُ موقوف. فعّله أولاً.'],
        'no_company' => ['company_ids', 'اختر شركةً واحدةً على الأقل'],
        'company_unseen' => ['company_ids', 'شركةٌ غيرُ موجودة أو خارج نطاقك'],
        'has_it' => ['company_ids', 'هذه الشركة في قائمته الدائمة، فلا تحتاج موعداً'],
        'reason_short' => ['reason', 'اكتب السبب في عشرة أحرف على الأقل'],
        'end_passed' => ['ends_on', 'النهاية في الماضي'],
        'end_first' => ['ends_on', 'النهاية قبل البداية'],
        'start_passed' => ['starts_on', 'البداية في الماضي'],
        'longer_than_yours' => ['ends_on', 'هذه الشركة لك أنت بموعد، فلا تمنحها إلى ما بعده'],
        'given_then' => ['starts_on', 'له منحةٌ قائمة على هذه الشركة في هذه المدة. اسحبها أولاً أو ابدأ الجديدة الآن.'],
        'would_narrow' => ['narrow', 'هذا الحساب يرى كلَّ الشركات. من بداية المنحة لا يرى إلا ما مُنح له، وبعد نهايتها لا يرى أيَّ شركة. أكّد ذلك.'],
        'reason_missing' => ['take_back_reason', 'اكتب سببَ السحب'],
        'ended' => ['grant', 'انتهت هذه المنحة من قبل'],
        'still_open' => ['grant', 'له منحٌ قائمة. اسحبها أولاً.'],
        'not_limited' => ['grant', 'لا قيدَ على هذا الحساب من منحٍ سابقة'],
        'only_unlimited' => ['grant', 'لا يفتح كلَّ الشركات إلا من يراها كلَّها'],
    ];

    /**
     * @param  list<string>  $companies
     * @return string|null مفتاحُ ما منعها من `SAY`، أو null وقد مُنحت كلُّها
     */
    public static function give(User $by, User $to, array $companies, ?Carbon $from, Carbon $until, string $reason, bool $narrow = false): ?string
    {
        $companies = array_values(array_unique(array_filter(array_map('strval', $companies))));
        // الجدولُ بالثانية، فالمقارنةُ بها
        $now = Carbon::now()->startOfSecond();
        $until = $until->copy()->startOfSecond();
        $begins = $from !== null && $from->greaterThan($now) ? $from->copy()->startOfSecond() : $now;
        $reason = mb_substr(trim($reason), 0, 500);

        $no = self::barred($by, $to) ?? self::badGrant($companies, $from, $begins, $until, $reason) ?? self::notToGive($by, $companies, $until);
        if ($no !== null) return $no;

        $narrows = false;
        $no = DB::transaction(function () use ($by, $to, $companies, $begins, $now, $until, $reason, $narrow, &$narrows): ?string {
            // مانحان في اللحظة نفسها يلتقيان هنا
            $to = User::lockForUpdate()->findOrFail($to->id);
            CompanyGrants::forget();
            if (($narrows = hub_company_ids($to) === null) && ! $narrow) return 'would_narrow';
            if (array_intersect($companies, CompanyGrants::lasting($to) ?? []) !== []) return 'has_it';

            $before = UserCompanyGrant::query()->open()->where('user_id', $to->id)->whereIn('company_id', $companies)
                ->where('ends_at', '>=', $begins)->where('starts_at', '<=', $until)->orderBy('id')->pluck('id');
            // منحةٌ تبدأ لاحقاً كانت ستُنهي اليوم ما هو قائمٌ إلى يومها
            if ($begins->greaterThan($now) && $before->isNotEmpty()) return 'given_then';

            UserCompanyGrant::query()->whereIn('id', $before)->update(['revoked_at' => $now, 'revoked_by' => $by->id, 'revoked_reason' => self::REPLACED]);
            foreach ($companies as $c) {
                UserCompanyGrant::query()->create(['user_id' => $to->id, 'company_id' => $c, 'starts_at' => $begins, 'ends_at' => $until,
                    'reason' => $reason, 'granted_by' => $by->id]);
            }

            return null;
        });
        if ($no !== null) return $no;

        $names = self::names($companies);
        $later = $begins->greaterThan($now);
        hub_audit(self::GIVEN, 'users', $to->id, $to->name, ['after' => ['companies' => $companies, 'names' => $names,
            'from' => $begins->toDateTimeString(), 'until' => $until->toDateTimeString(), 'reason' => $reason, 'narrowed' => $narrows]]);
        hub_notify($to->id, 'security', ($later ? 'تُفتح لك ' . $names . ' من ' . $begins->format('Y-m-d') : 'فُتحت لك ' . $names) . ' حتى ' . $until->format('Y-m-d') . '.'
            . ($narrows ? ($later ? ' ومن ذلك اليوم' : ' ومن الآن') . ' لا ترى إلا ما مُنح لك.' : ''));

        return null;
    }

    public static function takeBack(User $by, UserCompanyGrant $grant, string $reason): ?string
    {
        $of = User::query()->withTrashed()->findOrFail($grant->user_id);
        if ($no = self::barred($by, $of, false)) return $no;
        if (($reason = mb_substr(trim($reason), 0, 500)) === '') return 'reason_missing';

        $no = DB::transaction(function () use ($by, $grant, $reason): ?string {
            $row = UserCompanyGrant::lockForUpdate()->findOrFail($grant->id);
            if (! $row->isOpen()) return 'ended';
            $row->forceFill(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => $reason])->save();

            return null;
        });
        if ($no !== null) return $no;

        $name = self::names([(string) $grant->company_id]);
        hub_audit(self::TAKEN_BACK, 'users', $of->id, $of->name, ['after' => ['company' => (string) $grant->company_id, 'names' => $name, 'reason' => $reason]]);
        hub_notify($of->id, 'security', now()->lessThan($grant->starts_at) ? 'أُلغي فتحُ ' . $name . ' لك، وكان من ' . $grant->starts_at->format('Y-m-d') . '.' : 'أُغلقت عنك ' . $name . ' قبل موعدها.');

        return null;
    }

    /** يعود الحسابُ بلا قيد كما كان قبل أول منحة. قرارٌ لا يقع بنفسه، ولا يتّخذه مقيَّد */
    public static function lift(User $by, User $of, string $reason): ?string
    {
        if ($no = self::barred($by, $of)) return $no;
        if (hub_company_ids($by) !== null) return 'only_unlimited';
        if (mb_strlen($reason = mb_substr(trim($reason), 0, 500)) < self::LEAST_REASON) return 'reason_short';

        $no = DB::transaction(function () use ($by, $of): ?string {
            User::lockForUpdate()->findOrFail($of->id);
            if (! CompanyGrants::begun()->where('user_id', $of->id)->exists()) return 'not_limited';
            if (UserCompanyGrant::query()->open()->where('user_id', $of->id)->exists()) return 'still_open';
            UserCompanyGrant::query()->where('user_id', $of->id)->whereNull('lifted_at')->update(['lifted_at' => now(), 'lifted_by' => $by->id]);
            CompanyGrants::forget();

            return null;
        });
        if ($no !== null) return $no;
        hub_audit(self::LIFTED, 'users', $of->id, $of->name, ['after' => ['reason' => $reason]]);

        return null;
    }

    /**
     * ما تعرضه صفحةُ الحساب: منحُه في الشركات التي يراها القارئ، وعددُ ما سواها بلا اسم.
     *
     * و`narrows`: يومٌ يصير فيه من يرى الكلَّ مقيَّداً بمنحةٍ لم تبدأ بعد.
     *
     * @return array{rows: list<array{grant: UserCompanyGrant, name: string, by: string, state: string}>, others: int, companies: array<string, string>, unlimited: bool, narrows: ?string, shut: bool, opens: ?string}|null
     */
    public static function sheet(User $by, User $of): ?array
    {
        if (! SchemaCache::hasTable('user_company_grants') || self::barred($by, $of, false) !== null) return null;
        $mine = hub_company_ids($by);
        $all = UserCompanyGrant::where('user_id', $of->id)->whereNull('lifted_at')->orderByDesc('starts_at')->orderByDesc('id')->limit(60)->get();
        $seen = $all->filter(fn ($g) => $mine === null || in_array((string) $g->company_id, $mine, true));
        $names = Company::withTrashed()->whereIn('id', $seen->pluck('company_id'))->pluck('name_ar', 'id');
        $people = User::withTrashed()->whereIn('id', $seen->pluck('granted_by'))->pluck('name', 'id');
        $rows = [];
        foreach ($seen as $g) {
            $rows[] = ['grant' => $g, 'name' => (string) ($names[$g->company_id] ?? 'شركة محذوفة'), 'by' => (string) ($people[$g->granted_by] ?? 'حساب محذوف'),
                'state' => match (true) {
                    $g->revoked_at !== null => 'revoked',
                    ! $g->isOpen() => 'ended',
                    now()->lessThan($g->starts_at) => 'later',
                    default => 'open',
                }];
        }
        $lasting = CompanyGrants::lasting($of) ?? [];
        $has = CompanyGrants::listed($of);
        $next = CompanyGrants::next($of)?->format('Y-m-d');

        return ['rows' => $rows, 'others' => $all->count() - $seen->count(), 'unlimited' => $has === null, 'narrows' => $has === null ? $next : null,
            'shut' => $has === [], 'opens' => $has === [] ? $next : null,
            'companies' => Company::query()->whereNull('deleted_at')->when($mine !== null, fn ($q) => $q->whereIn('id', $mine))
                ->whereNotIn('id', $lasting)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all()];
    }

    /** أيَحقّ لهذا الشخص أن يمنح ذاك أو يسحب منه؟ */
    private static function barred(User $by, User $to, bool $needsActive = true): ?string
    {
        return match (true) {
            ! hub_flag($by, 'users') => 'not_yours',
            (string) $by->id === (string) $to->id => 'own_account',
            (bool) $to->role?->is_owner => 'owner_account',
            hub_is_client($to) => 'client_account',
            $needsActive && ($to->status !== User::STATUS_ACTIVE || $to->deleted_at !== null) => 'account_off',
            default => null,
        };
    }

    /** @param list<string> $companies */
    private static function badGrant(array $companies, ?Carbon $from, Carbon $begins, Carbon $until, string $reason): ?string
    {
        return match (true) {
            $companies === [] => 'no_company',
            mb_strlen($reason) < self::LEAST_REASON => 'reason_short',
            $from !== null && $from->lessThan(now()->startOfDay()) => 'start_passed',
            now()->greaterThan($until) => 'end_passed',
            $begins->greaterThanOrEqualTo($until) => 'end_first',
            default => null,
        };
    }

    /** @param list<string> $companies */
    private static function notToGive(User $by, array $companies, Carbon $until): ?string
    {
        $mine = hub_company_ids($by);
        // المجهولةُ والتي لا يراها بجوابٍ واحد: لا يُعرف منه أنّها موجودة
        if ($mine !== null && array_diff($companies, $mine) !== []) return 'company_unseen';
        if (Company::query()->whereNull('deleted_at')->whereIn('id', $companies)->count() !== count($companies)) return 'company_unseen';

        foreach (array_diff($companies, CompanyGrants::lasting($by) ?? $companies) as $c) {
            $end = UserCompanyGrant::query()->open()->where('user_id', $by->id)->where('company_id', $c)->where('starts_at', '<=', now())->max('ends_at');
            if ($end === null || $until->greaterThan(Carbon::parse($end))) return 'longer_than_yours';
        }

        return null;
    }

    /** @param list<string> $ids */
    private static function names(array $ids): string
    {
        return Company::withTrashed()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar')->map(fn ($n) => '«' . $n . '»')->implode(' و');
    }
}
