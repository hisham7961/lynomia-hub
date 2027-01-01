<?php

namespace App\Support\Access;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Models\UserCompanyGrant;
use App\Models\UserCompanyPermission;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\SchemaCache;
use App\Support\Security\Escalation;
use App\Support\Security\StepUp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/CompanyAuthorityDesk.php
 *
 * **يفتح شركةً لشخصٍ بموعد، ويسحبها بسبب.**
 *
 * لا يمنح أحدٌ شركةً لا يراها، ولا لمدةٍ أطولَ ممّا هي له، ولا لنفسه. ومنحةٌ جديدة تحلّ محلَّ القائمة على
 * الشركة نفسها: تمديدُ الموعد قرارٌ جديد بصاحبه، والقديمُ يبقى في السجلّ.
 *
 * **ويزيد لشخصٍ فعلاً في شركةٍ يراها** (`allow`): يعدّل فواتيرَها ودورُه يقرؤها. ولا يزيد أحدٌ ما لا يملكه هو فيها.
 * وينتهي حين تُغلق عنه الشركةُ أو يتبدّل دورُه أو يُوقف حسابُه، ولا يعود بعودتها: يزيده من يقرّر ذلك ثانيةً.
 */
final class CompanyGrantDesk
{
    public const GIVEN = 'منح شركة بموعد';

    public const TAKEN_BACK = 'سحب منحة شركة';

    public const LIFTED = 'رفع قيد الشركات';

    public const ALLOWED = 'منح صلاحية في شركة';

    public const DISALLOWED = 'سحب صلاحية في شركة';

    public const LEAST_REASON = 10;

    private const REPLACED = 'حلّت محلَّها منحةٌ أحدث';

    private const SHUT = 'أُغلقت عنه الشركة';

    private const ROLE_CHANGED = 'تبدّل دورُه';

    private const MODULE_SHUT = 'حُجبت الوحدةُ عن دوره';

    private const ACCOUNT_OFF = 'أُوقف الحساب أو انتهت مدّته';

    /** ما يردّ المحاولة: الحقلُ الذي يُقال عنده والجملة */
    public const SAY = [
        'not_yours' => ['grant', 'منحُ الشركات لمن يملك إدارةَ المستخدمين'],
        'own_account' => ['grant', 'لا يمنح أحدٌ نفسَه، ولا يسحب من نفسه'],
        'owner_account' => ['grant', 'مالكُ النظام يرى كلَّ الشركات، فلا تفيده منحة'],
        'adviser_account' => ['grant', 'المستشارُ من خارج المنشأة له ما سُلِّم إليه بعينه، لا الشركات'],
        'client_account' => ['grant', 'حسابُ العميل تحدّه عضويّتُه لا الشركات'],
        'account_off' => ['grant', 'الحسابُ موقوف. فعّله أولاً.'],
        'no_company' => ['company_ids', 'اختر شركةً واحدةً على الأقل'],
        'reaches_further' => ['grant', 'ترى أنت مشاريعَك وحدَها، وهو يرى في الشركة أكثرَ منها. يمنحه من يرى الشركةَ كلَّها.'],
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
        // فعلٌ في شركةٍ بعينها
        'no_acts' => ['ops', 'اختر فعلاً واحداً على الأقل'],
        'acts_unknown' => ['mod', 'هذه الوحدة أو هذا الفعل لا يُمنح في شركةٍ واحدة'],
        'company_shut' => ['co', 'هذا الحساب لا يرى هذه الشركة. افتحها له أولاً.'],
        'module_shut' => ['mod', 'دورُه لا يعرض هذه الوحدة، والمنحةُ تزيد فعلاً ولا تفتح وحدة'],
        'acts_in_role' => ['ops', 'دورُه يعطيه هذا الفعل في كلِّ شركاته، فلا يحتاج منحة'],
        'acts_not_yours' => ['ops', 'لا تمنح فعلاً لا تملكه أنت في هذه الشركة'],
        'approve_alone' => ['ops', 'من يعتمد في شركة يحتاج التعديلَ فيها. اختر «تعديل» معه.'],
        'acts_longer_than_yours' => ['ends_on', 'هذا الفعل لك أنت بموعد، فلا تمنحه إلى ما بعده'],
        'longer_than_theirs' => ['ends_on', 'هذه الشركة له إلى موعد. اكتب نهايةً لا تتجاوزه.'],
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

        $no = self::barred($by, $to) ?? self::reachesFurther($by, $to) ?? self::badGrant($companies, $from, $begins, $until, $reason) ?? self::notToGive($by, $companies, $until);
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

            self::endShut($to, $by);
            UserCompanyGrant::query()->whereIn('id', $before)->update(['revoked_at' => $now, 'revoked_by' => $by->id, 'revoked_reason' => self::REPLACED]);
            // ما زِيد له في شركةٍ لا يتجاوز بقاءها له: هذه إلى نهايتها، وما يغلقه التضييقُ إلى يومه
            self::endBy($to, $companies, $until, true);
            if ($narrows) self::endBy($to, $companies, $begins->greaterThan($now) ? $begins : $now->copy()->subSecond(), false, $by);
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

        $no = DB::transaction(function () use ($by, $of, $grant, $reason): ?string {
            $row = UserCompanyGrant::lockForUpdate()->findOrFail($grant->id);
            if (! $row->isOpen()) return 'ended';
            $row->forceFill(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => $reason])->save();
            self::endShut($of, $by);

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
        if (hub_company_ids($by) !== null || hub_scoped($by)) return 'only_unlimited';
        if (mb_strlen($reason = mb_substr(trim($reason), 0, 500)) < self::LEAST_REASON) return 'reason_short';

        $no = DB::transaction(function () use ($by, $of): ?string {
            User::lockForUpdate()->findOrFail($of->id);
            if (! CompanyGrants::begun()->where('user_id', $of->id)->exists()) return 'not_limited';
            if (UserCompanyGrant::query()->open()->where('user_id', $of->id)->exists()) return 'still_open';
            self::endShut($of, $by);
            UserCompanyGrant::query()->where('user_id', $of->id)->whereNull('lifted_at')->update(['lifted_at' => now(), 'lifted_by' => $by->id]);
            CompanyGrants::forget();

            return null;
        });
        if ($no !== null) return $no;
        hub_audit(self::LIFTED, 'users', $of->id, $of->name, ['after' => ['reason' => $reason]]);

        return null;
    }

    // ── فعلٌ في شركةٍ بعينها ──

    /**
     * يزيد لهذا الشخص فعلاً في شركةٍ يراها، فوق دوره. وما يُكتب يحلّ محلَّ القائم على الشركة والوحدة نفسهما.
     *
     * @param  list<string>  $ops
     * @return string|null مفتاحُ ما منعها من `SAY`، أو null وقد مُنحت
     */
    public static function allow(User $by, User $to, string $company, string $module, array $ops, ?Carbon $until, string $reason): ?string
    {
        $ops = array_values(array_unique(array_filter(array_map('strval', $ops))));
        $until = $until?->copy()->startOfSecond();
        $reason = mb_substr(trim($reason), 0, 500);

        $no = self::barred($by, $to) ?? self::badActs($module, $ops, $until, $reason) ?? self::notToGive($by, [$company], $until) ?? self::actsNotToGive($by, $company, $module, $ops, $until);
        if ($no !== null) return $no;

        $no = DB::transaction(function () use ($by, $to, $company, $module, $ops, $until, $reason): ?string {
            // دورُه وشركاتُه كما هي الآن، ومانحان في اللحظة نفسها يلتقيان هنا
            $to = User::lockForUpdate()->with('role')->findOrFail($to->id);
            CompanyGrants::forget();
            if ($no = self::barred($by, $to) ?? self::actsNotToTake($to, $company, $module, $ops, $until)) return $no;
            StepUp::demand('users.grants.allow');      // بعد الحقّ وقبل الكتابة: جلسةٌ مسروقة لا توزّع صلاحيات
            UserCompanyPermission::query()->standing()->where('user_id', $to->id)->where('company_id', $company)->where('module', $module)
                ->update(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => self::REPLACED]);
            UserCompanyPermission::query()->create(['user_id' => $to->id, 'company_id' => $company, 'module' => $module, 'ops' => $ops,
                'starts_at' => now(), 'ends_at' => $until, 'reason' => $reason, 'granted_by' => $by->id]);

            return null;
        });
        if ($no !== null) return $no;

        $names = self::names([$company]);
        $what = self::labels($ops) . ' في «' . (hub_mod($module)['label'] ?? $module) . '»';
        hub_audit(self::ALLOWED, 'users', $to->id, $to->name, ['after' => ['company' => $company, 'names' => $names, 'module' => $module, 'ops' => $ops,
            'what' => $what, 'until' => $until?->toDateTimeString(), 'reason' => $reason]]);
        hub_notify($to->id, 'security', 'صار لك في ' . $names . ': ' . $what . ($until === null ? '.' : '، حتى ' . $until->format('Y-m-d') . '.'));

        return null;
    }

    public static function disallow(User $by, UserCompanyPermission $given, string $reason): ?string
    {
        $of = User::query()->withTrashed()->findOrFail($given->user_id);
        if ($no = self::barred($by, $of, false)) return $no;
        if (($reason = mb_substr(trim($reason), 0, 500)) === '') return 'reason_missing';

        $no = DB::transaction(function () use ($by, $given, $reason): ?string {
            $row = UserCompanyPermission::lockForUpdate()->findOrFail($given->id);
            if (! $row->stands()) return 'ended';
            $row->forceFill(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => $reason])->save();

            return null;
        });
        if ($no !== null) return $no;

        $name = self::names([(string) $given->company_id]);
        $what = self::labels($given->ops) . ' في «' . (hub_mod($given->module)['label'] ?? $given->module) . '»';
        hub_audit(self::DISALLOWED, 'users', $of->id, $of->name, ['after' => ['company' => (string) $given->company_id, 'names' => $name, 'module' => $given->module,
            'ops' => $given->ops, 'what' => $what, 'reason' => $reason]]);
        hub_notify($of->id, 'security', 'سُحب ما زِيد لك في ' . $name . ': ' . $what . '.');

        return null;
    }

    /** ما زِيد له في شركةٍ سُحبت منه ينتهي معها: لا يعود وحدَه إن فُتحت له ثانيةً بعد سنة */
    public static function endShut(User $of, ?User $by): void
    {
        CompanyGrants::forget();
        if (CompanyGrants::holdsActs($of) && ($reach = OneCompany::reach($of)) !== null) self::end($of, $by, self::SHUT, fn (Builder $q) => $q->whereNotIn('company_id', $reach));
    }

    /** قبل أن تُكتب قائمتُه: ما كان مغلقاً عنه إلى الآن لا يفتحه ما يُكتب */
    public static function beforeReach(User $of): void
    {
        if ($of->exists && $of->isDirty(['companies', 'company_reach']) && CompanyGrants::holdsActs($of) && ($was = User::withTrashed()->with('role')->find($of->id)) !== null) self::endShut($was, auth()->user());
    }

    /** بعد حفظ الحساب: دورٌ آخر، أو حسابٌ أُوقف أو حُذف، أو مُدّدت مدّتُه بعد أن انتهت. وما زِيد له كان على ما كان */
    public static function afterAccount(User $of): void
    {
        if (! CompanyGrants::holdsActs($of)) return;
        $by = auth()->user();
        $over = $of->wasChanged('expires_at') && ($day = $of->getRawOriginal('expires_at')) !== null && now()->toDateString() > substr((string) $day, 0, 10);
        if ($over || $of->trashed() || ($of->wasChanged('status') && $of->status !== null && $of->status !== User::STATUS_ACTIVE)) self::end($of, $by, self::ACCOUNT_OFF);
        elseif ($of->wasChanged('role_id')) self::end($of, $by, self::ROLE_CHANGED);
        elseif ($of->wasChanged(['companies', 'company_reach'])) self::endShut($of, $by);
    }

    /** وحدةٌ حُجبت عن الدور ينتهي ما زِيد لأصحابه فيها */
    public static function afterRole(Role $role): void
    {
        if (! $role->wasChanged('matrix') || ! SchemaCache::hasTable('user_company_permissions')) return;
        $sees = fn (mixed $m): array => array_keys(array_filter(is_array($m) ? $m : [], fn ($ops) => is_array($ops) && ! empty($ops['v'])));
        $gone = array_values(array_diff($sees(json_decode((string) $role->getRawOriginal('matrix'), true)), $sees($role->matrix)));
        if ($gone === []) return;
        self::end(null, auth()->user(), self::MODULE_SHUT, fn (Builder $q) => $q->whereIn('module', $gone)->whereIn('user_id', User::withTrashed()->where('role_id', $role->id)->select('id')));
    }

    /** @param (\Closure(Builder<UserCompanyPermission>): mixed)|null $which */
    private static function end(?User $of, ?User $by, string $why, ?\Closure $which = null): void
    {
        $q = UserCompanyPermission::query()->standing()->when($of !== null, fn ($q) => $q->where('user_id', $of?->id));
        if ($which !== null) $which($q);
        if ($q->update(['revoked_at' => now(), 'revoked_by' => $by?->id, 'revoked_reason' => $why]) > 0) CompanyAuthority::reread();
    }

    /** يُنهي ما زِيد له في هذه الشركات (أو فيما عداها) عند `$at`، إن كان يبقى بعدها @param list<string> $companies */
    private static function endBy(User $of, array $companies, Carbon $at, bool $in, ?User $by = null): void
    {
        if (! CompanyGrants::holdsActs($of)) return;
        $q = UserCompanyPermission::query()->standing()->where('user_id', $of->id)->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $at));
        $in ? $q->whereIn('company_id', $companies) : $q->whereNotIn('company_id', $companies);
        if ($q->update(now()->greaterThan($at) ? ['revoked_at' => now(), 'revoked_by' => $by?->id, 'revoked_reason' => self::SHUT] : ['ends_at' => $at]) > 0) CompanyAuthority::reread();
    }

    /**
     * ما زِيد له، وما يستطيع القارئُ أن يزيده: شركةٌ يراها الاثنان، ووحدةٌ يعرضها دورُه، وفعلٌ يملكه المانحُ هناك وليس في دور صاحب الحساب.
     *
     * @return array{rows: list<array{grant: UserCompanyPermission, company: string, module: string, ops: string, by: string, state: string}>, companies: array<string, string>, modules: array<string, string>, co: string, mod: string, ops: array<string, string>|null, role: string, now: ?UserCompanyPermission}
     */
    private static function acts(User $by, User $of, string $co, string $mod): array
    {
        $mine = hub_company_ids($by);
        $theirs = hub_company_ids($of);
        $q = UserCompanyPermission::query()->where('user_id', $of->id)->when($mine !== null, fn ($q) => $q->whereIn('company_id', $mine));
        $q->orderByRaw('CASE WHEN revoked_at IS NULL THEN 0 ELSE 1 END')->orderByDesc('starts_at')->orderByDesc('id')->limit(40);
        $all = $q->get();
        $names = Company::withTrashed()->whereIn('id', $all->pluck('company_id'))->pluck('name_ar', 'id');
        $people = User::withTrashed()->whereIn('id', $all->pluck('granted_by'))->pluck('name', 'id');
        $rows = [];
        foreach ($all as $g) {
            $rows[] = ['grant' => $g, 'company' => (string) ($names[$g->company_id] ?? 'شركة محذوفة'), 'module' => (string) (hub_mod($g->module)['label'] ?? $g->module),
                'ops' => self::labels($g->ops), 'by' => (string) ($people[$g->granted_by] ?? 'حساب محذوف'), 'state' => match (true) {
                    $g->revoked_at !== null => 'revoked',
                    ! $g->stands() => 'ended',
                    ! CompanyAuthority::byRole($of, $g->module, 'v') => 'idle_module',
                    $theirs !== null && ! in_array((string) $g->company_id, $theirs, true) => 'idle_company',
                    default => 'open',
                }];
        }
        $companies = Company::query()->whereNull('deleted_at')->when($mine !== null, fn ($q) => $q->whereIn('id', $mine))->when($theirs !== null, fn ($q) => $q->whereIn('id', $theirs))
            ->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();
        $modules = [];
        foreach (hub_modules() as $key => $def) {
            if (CompanyAuthority::byRole($of, $key, 'v') && self::missing($of, $key) !== []) $modules[$key] = (string) ($def['label'] ?? $key);
        }
        asort($modules);
        $chosen = isset($companies[$co], $modules[$mod]);
        $ops = $chosen ? array_filter(self::missing($of, $mod), fn (string $op) => self::heldUntil($by, $co, $mod, $op) !== false, ARRAY_FILTER_USE_KEY) : null;

        return ['rows' => $rows, 'companies' => $companies, 'modules' => $modules, 'co' => $chosen ? $co : '', 'mod' => $chosen ? $mod : '', 'ops' => $ops,
            'role' => $chosen ? self::labels(array_values(array_filter(['v', ...array_keys(self::offered($mod))], fn ($op) => Escalation::holds($of, $mod, $op)))) : '',
            'now' => $chosen ? $all->first(fn ($g) => $g->stands() && $g->module === $mod && (string) $g->company_id === $co) : null];
    }

    /** ما يُمنح في هذه الوحدة في شركةٍ واحدة @return array<string, string> الفعلُ ⇒ اسمُه */
    private static function offered(string $module): array
    {
        $ops = array_filter(['a', 'e', 'd', ...array_keys(hub_fine_perms_for($module))], fn (string $op) => CompanyAuthority::grantable($module, $op));

        return array_combine($ops, array_map(Escalation::opLabel(...), $ops));
    }

    /** وليس له من دوره @return array<string, string> */
    private static function missing(User $of, string $module): array
    {
        return array_filter(self::offered($module), fn (string $op) => ! Escalation::holds($of, $module, $op), ARRAY_FILTER_USE_KEY);
    }

    /** @param list<string> $ops */
    private static function labels(array $ops): string
    {
        return implode('، ', array_map(Escalation::opLabel(...), $ops));
    }

    /** @param list<string> $ops */
    private static function badActs(string $module, array $ops, ?Carbon $until, string $reason): ?string
    {
        return match (true) {
            $ops === [] => 'no_acts',
            array_diff($ops, array_keys(self::offered($module))) !== [] => 'acts_unknown',
            mb_strlen($reason) < self::LEAST_REASON => 'reason_short',
            $until !== null && now()->greaterThan($until) => 'end_passed',
            default => null,
        };
    }

    /** لا يزيد أحدٌ فعلاً لا يملكه في هذه الشركة، ولا إلى ما بعد موعده فيه @param list<string> $ops */
    private static function actsNotToGive(User $by, string $company, string $module, array $ops, ?Carbon $until): ?string
    {
        foreach ($ops as $op) {
            $end = self::heldUntil($by, $company, $module, $op);
            if ($end === false) return 'acts_not_yours';
            if ($end !== null && ($until === null || $until->getTimestamp() > $end)) return 'acts_longer_than_yours';
        }

        return null;
    }

    /** إلى متى يملك الفعلَ في هذه الشركة؟ null بلا موعد، وfalse لا يملكه */
    private static function heldUntil(User $u, string $company, string $module, string $op): int|false|null
    {
        // المحصورُ بمشاريعَ أو عملاء لا يملكه في الشركة كلِّها ولو حمله دورُه
        if (! hub_is_owner($u) && ! ModuleGate::isWhole($u)) return false;
        if (Escalation::holds($u, $module, $op)) return null;
        $ends = [];
        foreach (array_filter([$op, Escalation::master($op)]) as $way) {
            $terms = CompanyAuthority::terms($u, $module, $way);
            if (array_key_exists($company, $terms)) $ends[] = $terms[$company];
        }

        return match (true) {
            $ends === [] => false,
            in_array(null, $ends, true) => null,
            default => max($ends),
        };
    }

    /** أتنفعه؟ شركةٌ يراها إلى ذلك اليوم، ووحدةٌ يعرضها دورُه، وفعلٌ ليس له @param list<string> $ops */
    private static function actsNotToTake(User $to, string $company, string $module, array $ops, ?Carbon $until): ?string
    {
        $open = self::openUntil($to, $company);

        return match (true) {
            $open === false => 'company_shut',
            ! CompanyAuthority::byRole($to, $module, 'v') => 'module_shut',
            array_filter($ops, fn (string $op) => Escalation::holds($to, $module, $op)) !== [] => 'acts_in_role',
            in_array('approve', $ops, true) && ! in_array('e', $ops, true) && ! CompanyAuthority::byRole($to, $module, 'e') => 'approve_alone',
            $open !== null && ($until === null || $until->greaterThan($open)) => 'longer_than_theirs',
            default => null,
        };
    }

    /**
     * ما تعرضه صفحةُ الحساب: منحُه في الشركات التي يراها القارئ، وعددُ ما سواها بلا اسم.
     *
     * و`narrows`: يومٌ يصير فيه من يرى الكلَّ مقيَّداً بمنحةٍ لم تبدأ بعد.
     *
     * و`acts`: أفعالُه في شركاتٍ بعينها (`acts`)، و`$co` و`$mod` ما اختاره القارئ ليزيد فيه.
     *
     * @return array{rows: list<array{grant: UserCompanyGrant, name: string, by: string, state: string}>, others: int, companies: array<string, string>, unlimited: bool, narrows: ?string, shut: bool, opens: ?string, acts: ?array<string, mixed>}|null
     */
    public static function sheet(User $by, User $of, string $co = '', string $mod = ''): ?array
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
            'acts' => SchemaCache::hasTable('user_company_permissions') ? self::acts($by, $of, $co, $mod) : null,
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
            $to->isAdviser() => 'adviser_account',
            hub_is_client($to) => 'client_account',
            $needsActive && ($to->status !== User::STATUS_ACTIVE || $to->deleted_at !== null) => 'account_off',
            default => null,
        };
    }

    /** المقيَّدُ بمشاريعه لا يفتح شركةً لمن يراها كلَّها: يعطي ما لا يراه، كما يردّه نموذجُ المستخدم */
    private static function reachesFurther(User $by, User $to): ?string
    {
        return hub_scoped($by) && ! hub_scoped($to) ? 'reaches_further' : null;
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
    private static function notToGive(User $by, array $companies, ?Carbon $until): ?string
    {
        $mine = hub_company_ids($by);
        // المجهولةُ والتي لا يراها بجوابٍ واحد: لا يُعرف منه أنّها موجودة
        if ($mine !== null && array_diff($companies, $mine) !== []) return 'company_unseen';
        if (Company::query()->whereNull('deleted_at')->whereIn('id', $companies)->count() !== count($companies)) return 'company_unseen';

        foreach ($companies as $c) {
            $end = self::openUntil($by, $c);
            if ($end === false || ($end !== null && ($until === null || $until->greaterThan($end)))) return 'longer_than_yours';
        }

        return null;
    }

    /** إلى متى تُفتح له هذه الشركة؟ null بلا موعد، وfalse لا يراها الآن */
    private static function openUntil(User $u, string $company): Carbon|false|null
    {
        $lasting = CompanyGrants::lasting($u);
        if ($lasting === null || in_array($company, $lasting, true)) return null;
        $end = UserCompanyGrant::query()->open()->where('user_id', $u->id)->where('company_id', $company)->where('starts_at', '<=', now())->max('ends_at');

        return $end === null ? false : Carbon::parse($end);
    }

    /** @param list<string> $ids */
    private static function names(array $ids): string
    {
        return Company::withTrashed()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar')->map(fn ($n) => '«' . $n . '»')->implode(' و');
    }
}
