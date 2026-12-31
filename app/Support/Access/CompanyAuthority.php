<?php

namespace App\Support\Access;

use App\Http\Middleware\MobileContext;
use App\Models\Company;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Platform\Modules\ModuleTenancy;
use App\Support\Platform\RecordCompany;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/CompanyAuthority.php
 *
 * **فعلٌ يملكه الشخصُ في شركةٍ دون أخرى**: محاسبُ شركتين يعدّل في واحدة ويقرأ الأخرى.
 *
 * الدورُ يقول ما يفعله في كلِّ ما يراه، والمنحةُ تزيد فعلاً في شركةٍ بعينها لمن يراها. لا تفتح شركةً ولا وحدة.
 *
 * والسؤالُ `hub_can` لا يعرف عن أيِّ سجلٍّ يُسأل، والأبوابُ مئات. فلا يُترك لكلِّ بابٍ أن يتذكّر:
 *  · لا تُحسب المنحةُ إلا في بابٍ روجع في `config/hub_company_rights.php`، وشركةُ السجلِّ الذي يسمّيه المسارُ هي الفيصل.
 *  · ومن دخل بها يُسأل ثانيةً عند كتابة كلِّ سجلٍّ (`CompanyGate`): شركتُه قبل الكتابة وبعدها. وما لا تُعرف شركتُه يُرفض.
 *  · وما عدا ذلك مغلق: بابٌ جديد، وعملٌ في الطابور، وهويّةٌ ليست صاحبَ الجلسة.
 */
final class CompanyAuthority
{
    private const KEEP = 60;

    private const NO = 'لا تملك صلاحية على هذه الوحدة';

    /** @var array<string, array{at: int, rows: array<string, list<array{ops: list<string>, company: string, ends: ?int}>>}> ما لكلِّ شخص، بالوحدة */
    private array $held = [];

    /** ما قيل في طلبٍ لا يُورَّث لغيره */
    private ?Request $request = null;

    /** @var array<string, array<string, list<string>>> ما أُجيب فيه بنعم لأجل منحة: الوحدة ⇒ الفعل ⇒ الشركات */
    private array $leaned = [];

    /** @var array<string, string> شركاتُ ما سُئل عنه بمعرّفه في هذا الطلب، والكتابةُ تُعيد سؤالَ السجلّ نفسِه */
    private array $known = [];

    /** @var array{kind: ?string, module: ?string, company: ?string}|null */
    private ?array $door = null;

    private bool $roleOnly = false;

    /** ما يُكتب الآن بسلطة رابطٍ لا بسلطة من في الجلسة */
    private ?ByLink $link = null;

    // ── السؤال ──

    /** من `hub_can` حين يقول الدورُ لا: أتقولها منحةُ شركةٍ في هذا الباب؟ */
    public static function gives(mixed $user, string $module, string $op): bool
    {
        $me = app(self::class);
        if ($me->roleOnly || $me->current()->link !== null || $op === 'v' || ! $user instanceof User || ($given = self::companies($user, $module, $op)) === []) return false;

        return $me->here($user, $module, $op, $given);
    }

    /** ما يقوله الدورُ وحدَه */
    public static function byRole(mixed $user, string $module, string $op): bool
    {
        $me = app(self::class);
        [$was, $me->roleOnly] = [$me->roleOnly, true];
        try {
            return hub_can($user, $module, $op);
        } finally {
            $me->roleOnly = $was;
        }
    }

    /**
     * الشركاتُ التي له فيها هذا الفعلُ بمنحةٍ قائمة. والمنحةُ لا تنفع في شركةٍ أُغلقت عنه، ولا في وحدةٍ حجبها عنه دورُه.
     *
     * @return list<string>
     */
    public static function companies(User $user, string $module, string $op): array
    {
        return array_map('strval', array_keys(self::terms($user, $module, $op)));
    }

    /**
     * وإلى متى في كلٍّ منها؟ لشاشة «لماذا يملك» ولمن يمنح ما هو له بموعد.
     *
     * @return array<string, ?int> الشركةُ ⇒ آخرُ لحظةٍ له فيها، والفارغُ إلى أن تُسحب
     */
    public static function terms(User $user, string $module, string $op): array
    {
        if (! $user->exists || ! CompanyGrants::holdsActs($user)) return [];
        if (! self::grantable($module, $op) || hub_is_client($user) || ! self::byRole($user, $module, 'v')) return [];
        $t = now()->getTimestamp();
        $on = [];
        foreach (app(self::class)->held($user)[$module] ?? [] as $r) {
            if (! in_array($op, $r['ops'], true) || ($r['ends'] !== null && $t > $r['ends'])) continue;
            $c = $r['company'];
            $on[$c] = match (true) {
                ! array_key_exists($c, $on) => $r['ends'],
                $on[$c] === null || $r['ends'] === null => null,
                default => max($on[$c], $r['ends']),
            };
        }
        $reach = hub_company_ids($user);

        return $reach === null ? $on : array_intersect_key($on, array_flip($reach));
    }

    /**
     * ما زِيد له في هذه الوحدة وليس من دوره: للجوال يُرسل بجانب ما يملكه في كلِّ ما يراه.
     *
     * @return array<string, list<string>> الفعلُ ⇒ شركاتُه
     */
    public static function onlyIn(User $user, string $module): array
    {
        if (! CompanyGrants::holdsActs($user)) return [];
        $in = [];
        foreach (['a', 'e', 'd', ...array_keys(hub_fine_perms_for($module))] as $op) {
            if (($on = self::companies($user, $module, $op)) !== [] && ! self::byRole($user, $module, $op)) $in[$op] = $on;
        }

        return $in;
    }

    /**
     * كلُّ ما زِيد له فوق دوره ويعمل الآن.
     *
     * @return array<string, array<string, list<string>>> الوحدةُ ⇒ الفعلُ ⇒ شركاتُه
     */
    public static function added(User $user): array
    {
        if (! CompanyGrants::holdsActs($user)) return [];
        $in = [];
        foreach (array_keys(app(self::class)->held($user)) as $module) $in[$module] = self::onlyIn($user, $module);

        return array_filter($in);
    }

    /**
     * أله الفعلُ على هذا السجلّ بعينه؟ لبابٍ يسمّي سجلَّه في الطلب لا في المسار. ومن أُجيب بنعم يُسأل ثانيةً عند الكتابة.
     */
    public static function may(mixed $user, string $module, string $op, object|string|null $record): bool
    {
        return self::byRole($user, $module, $op) || self::granted($user, $module, $op, $record);
    }

    /** أله الفعلُ على هذا السجلّ بمنحة شركته، لا بدوره؟ */
    public static function granted(mixed $user, string $module, string $op, object|string|null $record): bool
    {
        if (blank($record) || ! $user instanceof User || ($given = self::companies($user, $module, $op)) === []) return false;
        $me = app(self::class)->current();
        $of = is_string($record) ? $me->known[$module . '|' . $record] ??= (string) RecordCompany::of($module, $record) : (string) RecordCompany::of($module, $record);

        return $me->holds($user, $module, $op, $of, $given);
    }

    /** أله الفعلُ في هذه الشركة؟ لخدمةٍ تعرف شركتَها قبل أن يوجد السجلّ (موازنةُ شركة) */
    public static function in(mixed $user, string $module, string $op, string $companyId): bool
    {
        if (self::byRole($user, $module, $op)) return true;

        return $user instanceof User && app(self::class)->holds($user, $module, $op, $companyId, self::companies($user, $module, $op));
    }

    /**
     * لصفوف قائمة: أيُّ الصفوف له فيها الفعل. بلا استعلامٍ لمن دورُه يجيب، وباستعلامٍ واحدٍ على الأكثر لمن سواه.
     *
     * @param  iterable<object>  $rows
     * @return \Closure(string, object): bool
     */
    public static function among(string $module, iterable $rows): \Closure
    {
        $user = auth()->user();
        $of = null;
        $by = [];

        return function (string $op, object $row) use ($user, $module, $rows, &$of, &$by): bool {
            $by[$op] ??= self::byRole($user, $module, $op) ? true : ($user instanceof User ? self::companies($user, $module, $op) : []);
            if (! is_array($by[$op])) return true;
            if ($by[$op] === []) return false;
            $of ??= RecordCompany::many($module, $rows);

            return in_array((string) ($of[(string) $row->id] ?? ''), $by[$op], true);
        };
    }

    // ── الاعتماد ──

    /** أيحسم هذا الطلب؟ برايته، أو باعتمادٍ له في شركة السجلّ المطلوب تغييرُه */
    public static function approves(mixed $user, object $approval): bool
    {
        return hub_approver($user) || self::granted($user, (string) ($approval->mod ?? ''), 'approve', $approval->record_id ?? null);
    }

    /** أله اعتمادٌ في شركةٍ ما؟ لباب الطوابير، وللتأكيد قبل القرار */
    public static function approver(mixed $user): bool
    {
        return $user instanceof User && self::approvesIn($user) !== [];
    }

    /**
     * من يعتمد على هذا السجلّ في شركته ويبلغ بابَ الطلبات: لمن يُشعَر ومن يُسند إليه. ونطاقُه على السجلّ يفحصه المنادي.
     *
     * @return list<string>
     */
    public static function approvers(string $module, string $recordId): array
    {
        if (! self::grantable($module, 'approve') || ! SchemaCache::hasTable('user_company_permissions') || ($company = RecordCompany::of($module, $recordId)) === null) return [];
        $ids = UserCompanyPermission::query()->standing()->where('company_id', $company)->where('module', $module)->orderBy('user_id')->get(['user_id', 'ops'])
            ->filter(fn (UserCompanyPermission $p) => in_array('approve', $p->ops, true))->pluck('user_id')->unique();

        return $ids->isEmpty() ? [] : User::query()->whereNull('deleted_at')->where('status', User::STATUS_ACTIVE)->with('role')->whereIn('id', $ids)->orderBy('id')->get()
            ->filter(fn (User $u) => in_array($company, self::companies($u, $module, 'approve'), true) && hub_can($u, 'approvals', 'v'))
            ->map(fn (User $u) => (string) $u->id)->values()->all();
    }

    /**
     * طلباتٌ لم تُحسم على سجلّات شركاتٍ له فيها الاعتماد: الجوابُ نفسُه الذي يسمح به بابُ الحسم.
     *
     * @return list<string>
     */
    public static function awaiting(User $user): array
    {
        if (($in = self::approvesIn($user)) === []) return [];
        $asks = hub_scope(DB::table('approvals')->whereNull('deleted_at'), 'approvals', $user)->whereNull('decided_at')
            ->whereIn('mod', array_keys($in))->whereNotNull('record_id')->orderBy('id')->get(['id', 'mod', 'record_id']);
        $out = [];
        foreach ($asks->groupBy('mod') as $module => $rows) {
            $of = RecordCompany::many($module, DB::table(hub_mod($module)['table'])->whereIn('id', $rows->pluck('record_id')->unique()->values())->get());
            foreach ($rows as $a) {
                if (in_array((string) ($of[(string) $a->record_id] ?? ''), $in[$module], true)) $out[] = (string) $a->id;
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> الوحدةُ ⇒ الشركاتُ التي يعتمد فيها بمنحة */
    private static function approvesIn(User $user): array
    {
        if (! $user->exists || ! CompanyGrants::holdsActs($user)) return [];
        $in = [];
        foreach ((array) hub_fine_perms()['approve']['modules'] as $module) $in[$module] = self::companies($user, $module, 'approve');

        return array_filter($in);
    }

    /** أيُمنح هذا الفعلُ في شركةٍ واحدة؟ الكتابةُ على سجلٍّ له شركة، لا القراءةُ ولا ما يعمّ المنشأة */
    public static function grantable(string $module, string $op): bool
    {
        if (hub_mod($module) === null || in_array($module, ['users', 'companies', 'endpoints'], true) || hub_tenancy_exempt($module)) return false;

        return in_array($op, ['a', 'e', 'd'], true) || ! empty(hub_fine_perms_for($module)[$op]['company']);
    }

    // ── الرفض ──

    /** بابُ فعل: يمرّ أو يُردّ بـ٤٠٣. ومن له الفعلُ في شركةٍ أخرى يُقال له أين، لا «لا صلاحية» */
    public static function demand(mixed $user, string $module, string $op, string $say = self::NO): void
    {
        abort_unless(hub_can($user, $module, $op), 403, self::why($user, $module, $op, $say));
    }

    /** سببُ الرفض بلسانه: أين له هذا الفعل، ولمن هذا السجلّ إن كان يراه */
    public static function why(mixed $user, string $module, string $op, string $say = self::NO): string
    {
        if (! $user instanceof User || ($given = self::companies($user, $module, $op)) === []) return $say;
        $door = app(self::class)->door();

        return self::only($module, $op, $given) . match (true) {
            $door['kind'] === 'record' => self::whose($user, $door['company']),
            $door['kind'] === 'list' && ($on = self::active($user)) !== '' => '، والشركةُ المختارة الآن ' . self::names([$on]) . '.',
            default => '. افعله من صفحة السجلّ نفسِه.',
        };
    }

    /** عند حقل الشركة: أين يكتب @param list<string> $only */
    public static function where(string $module, array $only): string
    {
        return $only === [] ? self::NO : 'صلاحيتُك في «' . (hub_mod($module)['label'] ?? $module) . '» لـ' . self::names($only) . (count($only) === 2 ? ' وحدَهما. اختر إحداهما.' : ' وحدَها. اخترها.');
    }

    /** @param list<string> $given */
    private static function only(string $module, string $op, array $given): string
    {
        $what = ['a' => 'الإضافةُ في', 'e' => 'التعديلُ في', 'd' => 'الحذفُ من'][$op] ?? '«' . (hub_fine_perms()[$op]['label'] ?? $op) . '» في';

        return 'لك ' . $what . ' «' . (hub_mod($module)['label'] ?? $module) . '» في ' . self::names($given) . (count($given) === 2 ? ' وحدَهما' : ' وحدَها');
    }

    /** لمن السجلّ: يُسمّى إن كانت شركتُه ممّا يراه، وغيرُ الموجود وما لا يراه بجوابٍ واحد */
    private static function whose(User $user, ?string $company): string
    {
        $reach = hub_company_ids($user);

        return $company !== null && ($reach === null || in_array($company, $reach, true)) ? '، وهذا السجلُّ لـ' . self::names([$company]) . '.' : '، وهذا السجلُّ ليس لها.';
    }

    /** @param list<string> $ids */
    private static function names(array $ids): string
    {
        return Company::withTrashed()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar')->map(fn ($n) => '«' . $n . '»')->implode(' و');
    }

    // ── عند الكتابة ──

    /**
     * ما يُكتب في هذا الطلب من وحدةٍ دخلها صاحبُه بمنحة: لا يكون إلا لشركاتها. null حين لا يعتمد على منحة.
     *
     * @return list<string>|null
     */
    public static function bound(string $module, bool $adding): ?array
    {
        $me = app(self::class)->current();
        $on = $me->leaned[$module] ?? [];
        $on = $adding ? array_intersect_key($on, ['a' => 1]) : array_diff_key($on, ['a' => 1]);
        if ($on === []) return null;

        return array_values(array_intersect(...array_values($on)));
    }

    /**
     * يناديها `CompanyGate` قبل كلِّ كتابة على سجلِّ وحدة، أيّاً كان البابُ والأثر: من تحدّه شركاتُه لا يكتب في غيرها، ومن
     * دخل بمنحةٍ فلا يكتب إلا في شركاتها.
     */
    public static function writing(Model $m, bool $adding): void
    {
        $me = app(self::class)->current();
        if ($me->link !== null) return;
        $module = (string) constant($m::class . '::MODULE');
        if (! $adding) self::within($module, $m);
        if ($me->leaned === []) return;
        $given = self::bound($module, $adding);
        $of = array_unique([...$adding ? [] : [(string) RecordCompany::of($module, (object) $m->getRawOriginal())], (string) RecordCompany::of($module, $m), ...RecordCompany::joined($module, $m)]);

        // وحدةٌ لم يُسأل عنها: أثرٌ جانبيّ. يقع كما يقع لغيره، إلا على شركةٍ غيرِ التي دخل بها ولا يملك الكتابةَ فيها بدوره
        if ($given === null) {
            if (self::byRole(auth()->user(), $module, $adding ? 'a' : 'e')) return;
            $given = $me->leanedOn();
            $of = array_filter($of);
        }
        if (($out = array_diff($of, $given)) === []) return;

        $u = auth()->user();
        abort(403, ($adding ? 'لا يُضاف هذا السجلّ' : 'لا يُحفظ هذا التغيير') . ' في «' . (hub_mod($module)['label'] ?? $module) . '»: صلاحيتُك فيها لـ' . self::names($given) . (count($given) === 2 ? ' وحدَهما' : ' وحدَها')
            . ($out === [''] || ! $u instanceof User ? '، وهو بلا شركة.' : self::whose($u, array_values(array_filter($out))[0])));
    }

    /** حقلٌ يسمّي سجلّاً ثانياً يُكتب عليه من باب الأوّل: ساعاتُ المهمّة، وحالُ الأصل، ورصيدُ الصنف والموظف، وأرقامُ المشروع */
    private const WRITES_INTO = ['updates' => ['task_id', 'tasks'], 'assetlog' => ['asset_id', 'assets'], 'stockmv' => ['item_id', 'stock'],
        'leaves' => ['emp_id', 'hr'], 'changeorders' => ['project_id', 'projects']];

    /** ومن `CompanyGate` أيضاً، ولكلِّ من تحدّه شركاتُه: ما يسمّيه السجلُّ ممّا سيُكتب عليه، حين يُسمّى */
    public static function naming(Model $m, bool $adding): void
    {
        [$col, $module] = self::WRITES_INTO[(string) constant($m::class . '::MODULE')] ?? [null, ''];
        if ($col === null || (! $adding && ! $m->isDirty($col)) || blank($id = $m->getAttribute($col))) return;
        self::touching($module, (string) $id);
    }

    /**
     * سجلٌّ يُكتب عليه جملةً أو خاماً فلا يمرّ بـ`CompanyGate`: يُسأل عنه حيث تُكتب الكتابةُ نفسُها، بالسؤال نفسِه. وبلا
     * استعلامٍ لمن لا تحدّه شركةٌ ولا منحة. والكتاباتُ الخامُ معدودةٌ في `EffectsAskTheirCompanyTest`، فلا تُضاف واحدةٌ صامتة.
     */
    public static function touching(string $module, string $id): void
    {
        $u = auth()->user();
        $me = app(self::class)->current();
        if (! $u instanceof User || $me->link !== null) return;
        $reach = self::limits($u);
        if (($reach === null && $me->leaned === []) || ($row = DB::table((string) hub_mod($module)['table'])->where('id', $id)->first()) === null) return;
        if ($reach !== null) self::ask($u, $module, $row, $reach);
        if ($me->leaned === [] || ($of = RecordCompany::of($module, $row)) === null) return;

        $given = self::bound($module, false);
        if ($given === null && self::byRole($u, $module, 'e')) return;
        $given ??= $me->leanedOn();
        abort_unless(in_array($of, $given, true), 403, 'لا يُكتب من هنا على سجلٍّ في «' . (hub_mod($module)['label'] ?? $module) . '»' . self::whose($u, $of));
    }

    /** أتحدّه شركاتُه أو منحةٌ دخل بها؟ فيُكتب ما يفعله كلُّه أو لا شيءَ منه (`whole`) */
    public static function bounded(): bool
    {
        $u = auth()->user();

        return $u instanceof User && app(self::class)->current()->link === null && (self::limits($u) !== null || CompanyGrants::holdsActs($u));
    }

    /**
     * فعلٌ يكتب على أكثرَ من سجلّ: إن رُدّ أثرُه رُدّ معه. ولمن لا يُردّ له شيءٌ لا معاملةَ تُفتح.
     *
     * @template T
     *
     * @param  \Closure(): T  $act
     * @return T
     */
    public static function whole(\Closure $act): mixed
    {
        return self::bounded() ? DB::transaction($act) : $act();
    }

    /**
     * عملٌ يخوّله رابطٌ يحمله صاحبُه لا حسابُ من في المتصفّح: عميلٌ يوقّع، أو موظّفٌ يفتح رابطاً وصله وهو داخل. فلا تُسأل
     * شركاتُ الجلسة ولا تُحسب منحُها ما دام فيه. ولا يُدخل إلا بـ`ByLink`، ولا يُصنع إلا من رمزٍ صحيح.
     *
     * @template T
     *
     * @param  \Closure(): T  $act
     * @return T
     */
    public static function through(ByLink $link, \Closure $act): mixed
    {
        $me = app(self::class)->current();
        [$was, $me->link] = [$me->link, $link];
        try {
            return $act();
        } finally {
            $me->link = $was;
        }
    }

    /** سجلٌّ قائمٌ شركتُه من شركات الكاتب. وشركةُ الجديد وما يُنقل إليه يضبطها نموذجُه (`ModuleTenancy`) */
    private static function within(string $module, Model $m): void
    {
        $u = auth()->user();
        if (! $u instanceof User || ($reach = self::limits($u)) === null || $module === 'users') return;
        self::ask($u, $module, (object) $m->getRawOriginal(), $reach);
    }

    /**
     * ما تعرضه له القائمةُ يُكتب، بقاعدتها نفسِها (`ModuleTenancy::holds`)، وما لشركةٍ غيرِ شركاته يُردّ. وما لا شركةَ له ولا
     * تعرضه بابُه مغلقٌ عنه أصلاً، ويبقى أثراً لعمله على سجلّه: الصنفُ والأصلُ المشتركان، لا شركةَ يمسّها.
     *
     * @param  list<string>  $reach
     */
    private static function ask(User $u, string $module, object $row, array $reach): void
    {
        if (ModuleTenancy::holds($module, $row, $reach) || ModuleTenancy::company($module, $row) === null || self::theirs($u, $module, $row)) return;
        abort(403, self::outside($module));
    }

    /**
     * شركاتُه كلُّها لا المختارةُ وحدَها، فمن له الشركتان يُتمّ ما بدأه غيرُه. و`null` لمن لا تحدّه، وللعميل: حدُّه عميلُه.
     *
     * @return list<string>|null
     */
    private static function limits(User $u): ?array
    {
        return ($reach = OneCompany::reach($u)) === null || hub_is_client($u) ? null : $reach;
    }

    /** ما هو له أينما كان: ملفُّه الوظيفيُّ وإجازتُه وحضورُه وتقريرُه وطلبُه */
    private static function theirs(User $u, string $module, object $row): bool
    {
        return match ($module) {
            'hr' => (string) ($row->user_id ?? '') === (string) $u->id,
            'leaves', 'attend' => filled($row->emp_id ?? null) && DB::table('employees')->where('id', $row->emp_id)->value('user_id') === $u->id,
            'updates' => (string) ($row->created_by ?? '') === (string) $u->id,
            'approvals' => in_array((string) $u->id, [(string) ($row->requested_by ?? ''), (string) ($row->created_by ?? '')], true),
            default => false,
        };
    }

    /** ولا يُسمّى السجلُّ ولا شركتُه: هو لا يراهما */
    private static function outside(string $module): string
    {
        return 'لم يُحفظ شيء: هذا الفعلُ يغيّر سجلّاً في «' . (hub_mod($module)['label'] ?? $module) . '» خارج الشركات المفتوحة لك. يُتمّه زميلٌ له الشركتان.';
    }

    /** ما حُفظ عن الأشخاص يُنسى حين تُكتب منحةٌ أو تُسحب، وما قيل في الطلب يبقى */
    public static function reread(): void
    {
        app(self::class)->held = [];
        CompanyGrants::forget();
        hub_data_bump('users');
    }

    // ── الداخل ──

    /** كلُّ شركةٍ دخل بمنحتها في هذا الطلب @return list<string> */
    private function leanedOn(): array
    {
        return array_values(array_unique(array_merge(...array_map(fn ($ops) => array_merge(...array_values($ops)), array_values($this->leaned)))));
    }

    /** @param list<string> $given */
    private function here(User $user, string $module, string $op, array $given): bool
    {
        // الإجابةُ عن غير صاحب الجلسة (من يُشعَر، شاشةُ صلاحياته) لا تُبنى على سجلِّ هذا الطلب: لها `may` و`companies`
        if (! $user->is(auth()->user())) return false;
        $door = $this->current()->door();
        $yes = match ($door['kind']) {
            'record' => in_array((string) $door['company'], $given, true),
            'each' => $door['module'] === $module && in_array($op, ['a', 'e', 'd'], true),
            'list' => self::covers($user, $op, $given),
            default => false,
        };
        if ($yes) $this->lean($user, $module, $op, $given);

        return $yes;
    }

    /** @param list<string> $given */
    private function holds(User $user, string $module, string $op, string $company, array $given): bool
    {
        if (! in_array($company, $given, true)) return false;
        $this->lean($user, $module, $op, $given);

        return true;
    }

    /** @param list<string> $given */
    private function lean(User $user, string $module, string $op, array $given): void
    {
        if ($user->is(auth()->user())) $this->current()->leaned[$module][$op] = $given;
    }

    /** في قائمة: الإضافةُ لمن له شركةٌ يضيف فيها، وغيرُها لمن يملكه في كلِّ ما تعرضه. وما بينهما يُجاب صفّاً صفّاً (`among`) @param list<string> $given */
    private static function covers(User $user, string $op, array $given): bool
    {
        if (($on = self::active($user)) !== '') return in_array($on, $given, true);
        if ($op === 'a') return true;
        $reach = hub_company_ids($user);

        return $reach !== null && array_diff($reach, $given) === [];
    }

    /** الشركةُ المختارة في الشريط أو في ترويسة الجوال، إن كانت ممّا يراه */
    private static function active(User $user): string
    {
        $on = MobileContext::company(request()) ?? (string) session('hub.company', '');
        $reach = hub_company_ids($user);

        return $reach === null || in_array($on, $reach, true) ? $on : '';
    }

    private function current(): self
    {
        if ($this->request !== request()) {
            $this->request = request();
            $this->leaned = $this->known = [];
            $this->door = $this->link = null;
        }

        return $this;
    }

    /** @return array{kind: ?string, module: ?string, company: ?string} عمّ يُسأل في هذا الطلب؟ */
    private function door(): array
    {
        if ($this->current()->door !== null) return $this->door;
        $route = request()->route();
        $says = $route instanceof Route ? config('hub_company_rights.doors', [])[$route->getName() ?? request()->getMethod() . ' ' . $route->uri()] ?? null : null;
        if ($says === null) return $this->door = ['kind' => null, 'module' => null, 'company' => null];
        if (is_string($says)) return $this->door = ['kind' => $says, 'module' => hub_str($route->parameter('module')), 'company' => null];
        $module = $says[0] ?? hub_str($route->parameter('module'));

        return $this->door = ['kind' => 'record', 'module' => $module, 'company' => RecordCompany::of($module, hub_str($route->parameter($says[1])))];
    }

    /** @return array<string, list<array{ops: list<string>, company: string, ends: ?int}>> */
    private function held(User $user): array
    {
        $id = (string) $user->getKey();
        $t = now()->getTimestamp();
        if (isset($this->held[$id]) && $t >= $this->held[$id]['at'] && $t - $this->held[$id]['at'] < self::KEEP) return $this->held[$id]['rows'];
        $rows = [];
        foreach (UserCompanyPermission::query()->standing()->where('user_id', $id)->orderBy('id')->get(['module', 'ops', 'company_id', 'ends_at']) as $p) {
            $rows[$p->module][] = ['ops' => $p->ops, 'company' => (string) $p->company_id, 'ends' => $p->ends_at?->getTimestamp()];
        }
        $this->held[$id] = ['at' => $t, 'rows' => $rows];

        return $rows;
    }
}
