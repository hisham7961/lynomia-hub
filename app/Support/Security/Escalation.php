<?php

// الأصل: premier-dash bcbd06372 backend/app/Domain/Access/Escalation.php (المنطقُ لا الحرف)

namespace App\Support\Security;

use App\Http\Controllers\Web\PasswordResetController;
use App\Http\Controllers\Web\RoleController;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use Illuminate\Support\Collection;

/**
 * **لا أحدَ يمنح سلطةً لا يملكها — ولا يغيّر سلطةَ حسابه هو.**
 *
 * حاملُ «إدارة المستخدمين» كان يمنح أيَّ دورٍ عدا دورَ المالك: دوراً يكشف الأسرارَ أو يعتمد
 * الرواتبَ وهو لا يملكهما، لغيره أو لنفسه. فالدورُ لا يُسنَد إلا ممّن يملك كلَّ ما فيه
 * (الرايات، وخانات المصفوفة، والنطاق، والحقول المحجوبة)، ودورُ المرء نفسه يغيّره غيرُه.
 * والمالكُ خارج القاعدة: سلطتُه هي ما يُقاس عليه.
 *
 * **ولا يأخذ حساباً أقوى منه** (`beyondAccount`): من يضع كلمةَ مرور حسابٍ أو بريدَه أو يطفئ خطوتيه يملك
 * كلَّ ما فيه.
 *
 * كلُّ مسارٍ يكتب الدورَ أو كلمةَ المرور أو البريد أو الشركاتِ أو حدودَ الدخول يمرّ من هنا: شاشةُ المستخدمين،
 * وفتحُ حساب الموظف من ملفّه وتوحيدُه معه، والتعيينُ من مسار التوظيف. والاستيرادُ وواجهاتُ API والجوال تردّ
 * وحدةَ `users` أصلاً (٤٠٤)، وما بقي يكتبه صاحبُ الحساب لنفسه.
 */
final class Escalation
{
    /**
     * صلاحياتٌ دقيقةٌ يملك حاملُ مفتاحها الرئيس أثرَها فعلاً في الكود — فهو يملك منحَها.
     * `flag:x` رايةُ دور، وغيرُها عمليةٌ على الوحدة نفسِها. ما لم يُذكر يلزم حملُه بعينه.
     */
    private const IMPLIED_BY = [
        'approve' => 'flag:approve', 'export' => 'flag:exp', 'staffAccounts' => 'flag:users',
        'command' => 'flag:monitor', 'enroll' => 'flag:monitor',
        'bankPost' => 'e', 'custodyAssign' => 'e', 'assetStatus' => 'e', 'assetStation' => 'e',
        'assetInventory' => 'e', 'membersManage' => 'e', 'attach' => 'e',
    ];

    /** راياتٌ يشملها غيرُها (`hub_monitor_group`، وغرفةُ البيانات خلف `secrets`) */
    private const FLAG_IMPLIED_BY = [
        'opsAnalytics' => 'monitor', 'finAnalytics' => 'monitor', 'secOps' => 'monitor',
        'dataroomShare' => 'secrets',
    ];

    private const WRITES = ['a', 'e', 'd'];

    /**
     * **خاناتٌ من حملها لا يأخذ حسابَه من لا يحملها** (`true` كلُّ أفعال الوحدة، و`*` أيُّ وحدة)، ومعها حقولُ
     * الراتب والهويّة في ملفّات الموظفين من سجلِّها (`hub_field_sec.hr`). وما عداها (مهامّ، عملاء، مخزون، وقراءةُ
     * المالية) لا يُقاس، فإعادةُ كلمة موظفٍ عاديّ تبقى عملَ إدارة المستخدمين. ولذلك أيضاً لا تُحسب «عرض» وحدَها على
     * حسابٍ محصورٍ بمشاريعه ولا يقرأ بها سجلاً: دورُ «عضو فريق» المُسلَّم يحملها على كلّ وحدة (`idle`).
     */
    private const GUARDED = [
        'payroll' => true, 'vault' => true,
        'endpoints' => ['command', 'enroll'], 'files' => ['docsec'],
        'fin' => self::WRITES, 'entries' => self::WRITES, 'banks' => [...self::WRITES, 'bankPost'],
        '*' => ['approve', 'staffAccounts'],
    ];

    /** راياتٌ تُقاس عند أخذ الحساب، ومعها الحسّاسةُ التي يُؤكَّد لها (`RoleController::RISKY_FLAGS`) */
    private const GUARDED_FLAGS = ['approve', 'monitor', 'secOps'];

    /** ما يُري السجلَّ أو يكشف حقولَه ولا يكتب شيئاً: لا أثرَ له حيث لا سجلَّ يُرى */
    private const SEES = ['v', 'fieldsec', 'docsec'];

    /**
     * أوّلُ ما في هذا الدور ولا يملكه المانح — باسمه العربيّ — أو null إن جاز المنح.
     *
     * @param ?User $target من يُسند إليه: دورٌ محصورٌ بمشاريعه يقرأ به ما في مشاريعه هو، والحسابُ الجديد لا مشروعَ له
     */
    public static function beyondRole(User $actor, Role $role, ?User $target = null): ?string
    {
        if (hub_is_owner($actor)) return null;
        if ($role->is_owner) return 'ملكية النظام';
        if (hub_scoped($actor) && ($role->scope ?? 'all') !== 'proj') return 'نطاق كل المشاريع';

        $holder = ($target ? clone $target : new User)->setRelation('role', $role);
        $idle = fn (string $module): bool => self::idle($actor, $holder, $module, $target !== null);

        return self::beyondFlags($actor, $role, null) ?? self::beyondCells($actor, $role, null, $idle)
            ?? self::beyondFields($actor, $role, $idle);
    }

    /**
     * **حسابٌ لا يأخذه هذا الفاعل:** أوّلُ ما فيه ولا يملكه، أو null. كلمةُ المرور والبريدُ وإطفاءُ الخطوتين وفكُّ
     * القفل تُسأل عنه، ومعها الدورُ وحدودُ الدخول وإلا أُضعف الحسابُ أوّلاً ثم أُخذ. أمّا الإيقافُ وإنهاءُ
     * الجلسات والحذفُ الناعم فلا تعطي الفاعلَ شيئاً، وهي ما يُفعل حين يُسرق حساب.
     */
    public static function beyondAccount(User $actor, User $target): ?string
    {
        return self::beyondRights($actor, $target) ?? self::beyondReach($actor, $target);
    }

    /**
     * الشقُّ الأوّل: ما في دور الحساب — الملكية، والنطاق، والرايات والخانات والحقول الحسّاسة.
     *
     * @param bool $look أيُسأل الجدولُ عمّا يقرؤه حسابٌ محصورٌ بمشاريعه؟ القوائمُ تمرّر false فلا استعلامَ لكلّ صفّ،
     *                   ويبقى الحكمُ الجازم عند الفعل
     */
    public static function beyondRights(User $actor, User $target, bool $look = true): ?string
    {
        if (hub_is_owner($actor) || $target->is($actor) || ! ($role = $target->role)) return null;
        if ($role->is_owner) return 'ملكية النظام';
        if (hub_scoped($actor) && ($role->scope ?? 'all') !== 'proj') return 'نطاق كل المشاريع';

        $idle = fn (string $module): bool => self::idle($actor, $target, $module, $look, $look);

        return self::beyondFlags($actor, $role, [...RoleController::RISKY_FLAGS, ...self::GUARDED_FLAGS])
            ?? self::beyondCells($actor, $role, self::GUARDED, $idle)
            ?? ($idle('hr') ? null : self::beyondPay($actor, $target))
            ?? self::beyondActs($actor, $target);
    }

    /** أتجمعهما شركة؟ حسابٌ لا يجمعه شيءٌ بالمدير المحصور لا يعدّله ولا يحذفه */
    public static function shares(User $actor, User $target): bool
    {
        return self::strangers($actor, collect([$target])) === [];
    }

    /**
     * من هذه الحسابات ما لا تجمعه بالفاعل شركة — صفحةٌ كاملةٌ باستعلامٍ واحد. وحسابُ العميل شركتُه شركةُ عملائه.
     *
     * @param Collection<int,User> $targets
     * @return list<string>
     */
    public static function strangers(User $actor, Collection $targets): array
    {
        if (($mine = hub_company_ids($actor)) === null) return [];
        [$clients, $staff] = $targets->reject(fn (User $u) => $u->is($actor))->partition(fn (User $u) => hub_is_client($u));
        // والمدعوُّ والمعلَّقُ حسابُ عميله كذلك: يديره من يرى العميل
        $near = $clients->isEmpty() ? [] : ClientMembership::whereIn('user_id', $clients->pluck('id')->all())
            ->whereIn('client_id', hub_scope(Client::query(), 'clients', $actor)->select('id'))->pluck('user_id')->all();

        return $staff->filter(fn (User $u) => ($theirs = hub_company_ids($u)) !== null && ! array_intersect($theirs, $mine))
            ->concat($clients->reject(fn (User $u) => in_array($u->id, $near, true)))->pluck('id')->values()->all();
    }

    /** نصُّ الرفض: ما الذي ينقص، ومن أين المخرج. و«نسيت كلمة المرور» تُذكر حين تعمل لهذا الحساب فعلاً */
    public static function refusal(string $lack, User $target): string
    {
        return 'في هذا الحساب ما لا تملكه: ' . $lack . '. بريدُه وكلمةُ مروره وخطوتاه ودورُه وحدودُ دخوله يغيّرها مالكُ النظام.'
            . (PasswordResetController::worksFor($target)
                ? ' ومن نسي كلمتَه يبدّلها بنفسه من «نسيت كلمة المرور؟» في شاشة الدخول.' : '');
    }

    /**
     * الأدوارُ التي يملك هذا المستخدمُ منحَها — للقوائم، فلا يُعرض خيارٌ يُردّ عند الحفظ.
     *
     * @param ?User $target من يُسند إليه إن كان حساباً قائماً
     */
    public static function assignable(?User $actor, ?User $target = null): Collection
    {
        return Role::orderByDesc('is_owner')->orderBy('name')->orderBy('id')->get()
            ->filter(fn (Role $r) => $actor !== null && self::beyondRole($actor, $r, $target) === null)->values();
    }

    /** الحارسُ الجازم قبل كتابة الدور: ٤٠٣ يقول ما الذي ينقص ومن يمنحه */
    public static function guardAssign(User $actor, Role $role, ?User $target = null): void
    {
        if ($target && $target->is($actor) && ! hub_is_owner($actor)
            && (string) $target->role_id !== (string) $role->id) {
            abort(403, 'لا يغيّر أحدٌ دورَ حسابه — يغيّره مالكُ النظام');
        }
        if ($lack = self::beyondRole($actor, $role, $target)) {
            abort(403, 'لا تمنح دوراً فيه ما لا تملكه: ' . $lack . ' — يمنحه مالكُ النظام');
        }
    }

    /** أيلزم تأكيدُ الهويّة لمنح هذا الدور؟ — ما يحمل رايةً حسّاسةً أو ملكيّة */
    public static function sensitive(Role $role): bool
    {
        return (bool) $role->is_owner
            || (bool) array_intersect(self::flags($role), [...RoleController::RISKY_FLAGS, 'approve']);
    }

    /** **الحسابُ الجديد يرث حصرَ فاتحه بالعملاء** كما يرث شركاتِه: فاتحُه يعرف كلمتَه، وبلا الحصر يقرأ به كلَّ عميل */
    public static function inheritClients(User $actor, User $made): void
    {
        foreach (hub_client_ids($actor) ?? [] as $id) {
            ClientMembership::firstOrCreate(['client_id' => $id, 'user_id' => $made->id], ['role' => 'viewer', 'status' => 'active', 'activated_at' => now()]);
        }
    }

    // ── داخليّ ──

    /** @param list<string>|null $only */
    private static function beyondFlags(User $actor, Role $role, ?array $only): ?string
    {
        foreach (self::flags($role) as $f) {
            if ($only !== null && ! in_array($f, $only, true)) continue;
            if (hub_flag($actor, $f) || hub_flag($actor, self::FLAG_IMPLIED_BY[$f] ?? $f)) continue;

            return 'راية «' . (RoleController::FLAGS[$f] ?? $f) . '»';
        }

        return null;
    }

    /**
     * أ«عرض» هذه الوحدة لا يُري صاحبَه شيئاً؟ حسابٌ محصورٌ بمشاريعه في وحدةٍ تتبع المشاريع، ولا يقرأ فيها سجلاً.
     *
     * **ومن يضع الناسَ في المشاريع يصنع ما يقرؤه الحساب:** يُخرجه من مشروعه ثم يأخذه ثم يعيده. فلا يُقال له «لا يقرأ
     * شيئاً» وفي الوحدة سجلٌّ في مشروع. والخزنةُ مستثناةٌ من هذا وحدَه: أسرارُها خلف راية «كشف الأسرار» المقيسةِ قبلها،
     * ولولا ذلك لما فتح مديرٌ بالدور المُسلَّم حسابَ «عضو فريق».
     *
     * @param bool $look أيُسأل عمّا يقرؤه صاحبُ الحساب؟
     * @param bool $wide أيُسأل عمّا يضعه الفاعلُ أمامه؟
     */
    private static function idle(User $actor, User $holder, string $module, bool $look, bool $wide = true): bool
    {
        if (! hub_scoped($holder) || ! ($col = $module === 'projects' ? 'id' : hub_project_col($module))) return false;
        if ($look && self::reads($holder, $module)) return false;

        return ! $wide || $module === 'vault' || ! hub_can($actor, 'projects', 'e')
            || ! self::model($module)::query()->whereNotNull($col)->exists();
    }

    private static function model(string $module): string
    {
        return 'App\\Models\\' . hub_mod($module)['model'];
    }

    /** أيقرأ هذا الحسابُ سجلاً واحداً في الوحدة؟ بنطاقه هو، لا بخانة دوره */
    private static function reads(User $u, string $module): bool
    {
        return hub_scope(self::model($module)::query(), $module, $u)->exists();
    }

    /**
     * @param array<string,true|list<string>>|null $only خاناتٌ بعينها، أو null لكلّ المصفوفة
     * @param callable(string): bool $idle «عرض» هذه الوحدة لا تُري صاحبَها شيئاً، فلا تُحسب
     */
    private static function beyondCells(User $actor, Role $role, ?array $only, callable $idle): ?string
    {
        foreach (self::arr($role->matrix) as $module => $ops) {
            // خاناتُ `users` عقيمة: إدارةُ المستخدمين رايةٌ لا خانة (RoleController::groupedModules)
            if ($module === 'users') continue;
            // ووحدةٌ خاصّةٌ بلا مفتاحها في الدور نفسِه لا تُفتح لحامله، ولا ما هو على مستوى الشركة لدورٍ محصورٍ بمشاريعه: خانةٌ لا تعطي شيئاً
            $def = hub_mod((string) $module) ?? [];
            if ((isset($def['also']) && empty(self::arr($role->matrix)[$def['also'][0]][$def['also'][1]])) || (! empty($def['whole']) && ($role->scope ?? 'all') === 'proj')) continue;
            $asked = $only === null || ($only[$module] ?? null) === true ? true : [...($only[$module] ?? []), ...$only['*']];
            foreach (array_keys(array_filter((array) $ops)) as $op) {
                if ($asked !== true && ! in_array((string) $op, $asked, true)) continue;
                if (self::holds($actor, (string) $module, (string) $op)) continue;
                if (in_array((string) $op, self::SEES, true) && $idle((string) $module)) continue;

                return '«' . self::opLabel((string) $op) . '» في ' . (hub_mod((string) $module)['label'] ?? $module);
            }
        }

        return null;
    }

    /** ما زِيد للحساب في شركةٍ بعينها (`CompanyAuthority`) من الأفعال المقيسة نفسِها، والفاعلُ لا يملكه هناك. بلا استعلامٍ لمن لا منحةَ له */
    private static function beyondActs(User $actor, User $target): ?string
    {
        foreach (CompanyAuthority::added($target) as $module => $ops) {
            $asked = [...is_array(self::GUARDED[$module] ?? []) ? self::GUARDED[$module] ?? [] : array_keys($ops), ...self::GUARDED['*']];
            foreach (array_intersect_key($ops, array_flip($asked)) as $op => $companies) {
                if (self::holds($actor, $module, $op) || array_diff($companies, CompanyAuthority::companies($actor, $module, $op)) === []) continue;

                return '«' . self::opLabel($op) . '» في ' . (hub_mod($module)['label'] ?? $module);
            }
        }

        return null;
    }

    /** حقولُ الراتب والهويّة في ملفّات الموظفين: يراها الحسابُ أو يكتبها، والفاعلُ لا */
    private static function beyondPay(User $actor, User $target): ?string
    {
        $may = fn (User $u, string $f, string $op): bool => hub_can($u, 'hr', $op)
            && in_array(hub_field_mode($u, 'hr', $f), $op === 'e' ? [''] : ['', 'ro'], true);
        $hr = (array) hub_mod('hr');
        foreach ((array) config('hub_field_sec.hr') as $f) {
            foreach (['v', 'e'] as $op) {
                if (! $may($target, $f, $op) || $may($actor, $f, $op)) continue;

                return '«' . self::opLabel($op) . '» لحقل «' . (collect($hr['fields'] ?? [])->firstWhere('key', $f)['label'] ?? $f)
                    . '» في ' . ($hr['label'] ?? 'hr');
            }
        }

        return null;
    }

    /** الشقُّ الثاني: ما يبلغه الحسابُ من شركاتٍ وعملاءَ لا يراهم الفاعلُ المحصور. ومن يرى الكلَّ أقوى ممّن حُصر */
    private static function beyondReach(User $actor, User $target): ?string
    {
        $mine = hub_company_ids($actor);
        $clients = hub_client_ids($actor);
        if (($mine === null && $clients === null) || $target->is($actor)) return null;

        $kept = hub_client_ids($target);
        if (hub_is_client($target)) {                      // حسابُ العميل يحدّه عملاؤه لا قائمةُ شركاته
            return hub_scope(Client::query(), 'clients', $actor)->whereIn('id', $kept)->count() < count($kept) ? 'عميلٌ لا تراه' : null;
        }
        if ($clients !== null && ($kept === null || array_diff($kept, $clients))) return 'عملاءُ لا تراهم';
        if ($mine === null) return null;
        if (($theirs = hub_company_ids($target)) === null) return 'كل الشركات';

        return array_diff($theirs, $mine) ? 'شركاتٌ لا تراها' : null;
    }

    /** أله هذا الفعلُ في كلِّ ما يراه: بخانته أو بما يشملها؟ وما زِيد له في شركةٍ بعينها ليس منه (`CompanyAuthority`) */
    public static function holds(User $actor, string $module, string $op): bool
    {
        if (CompanyAuthority::byRole($actor, $module, $op)) return true;
        // خانتُه في دوره وحُجبت عنه لأن حسابَه مقيَّدٌ بعملاء: حدُّ الحساب يُقاس وحدَه (`beyondReach`)، لا في الدور
        $cells = self::arr($actor->role?->matrix);
        if (! empty(hub_mod($module)['whole']) && ! empty($cells[$module][$op]) && (($also = hub_mod($module)['also'] ?? null) === null || ! empty($cells[$also[0]][$also[1]]))) return true;
        $by = self::IMPLIED_BY[$op] ?? null;
        if ($by === null) return false;

        return str_starts_with($by, 'flag:') ? hub_flag($actor, substr($by, 5)) : CompanyAuthority::byRole($actor, $module, $by);
    }

    /** الفعلُ على الوحدة نفسِها الذي يشمل هذا، إن وُجد: من يعدّل الأصلَ يُسند عهدتَه */
    public static function master(string $op): ?string
    {
        $by = self::IMPLIED_BY[$op] ?? 'flag:';

        return str_starts_with($by, 'flag:') ? null : $by;
    }

    /**
     * حقلٌ محجوبٌ عن المانح (أو للقراءة) لا يفتحه لغيره.
     *
     * @param callable(string): bool $idle
     */
    private static function beyondFields(User $actor, Role $role, callable $idle): ?string
    {
        $holder = (new User)->setRelation('role', $role);
        foreach (self::arr($role->matrix) as $module => $ops) {
            if (empty(((array) $ops)['v']) || ! ($def = hub_mod((string) $module))) continue;
            foreach ($def['fields'] as $f) {
                $mine = hub_field_mode($actor, (string) $module, (string) $f['key']);
                if ($mine === '') continue;
                $theirs = hub_field_mode($holder, (string) $module, (string) $f['key']);
                $opens = $mine === 'hide' ? $theirs !== 'hide' : ($theirs === '' && ! empty(((array) $ops)['e']));
                if ($opens && ! (empty(((array) $ops)['a']) && empty(((array) $ops)['e']) && $idle((string) $module))) return 'حقل «' . ($f['label'] ?? $f['key']) . '» في ' . ($def['label'] ?? $module);
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function flags(Role $role): array
    {
        return array_map('strval', array_keys(array_filter(self::arr($role->flags))));
    }

    private static function arr(mixed $v): array
    {
        return is_array($v) ? $v : (json_decode((string) ($v ?? '[]'), true) ?: []);
    }

    public static function opLabel(string $op): string
    {
        return config('hub_roles.ops')[$op] ?? (string) (hub_fine_perms()[$op]['label'] ?? $op);
    }
}
