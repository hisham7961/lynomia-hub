<?php

// الأصل: premier-dash bcbd06372 backend/app/Domain/Access/Escalation.php (المنطقُ لا الحرف)

namespace App\Support\Security;

use App\Http\Controllers\Web\PasswordResetController;
use App\Http\Controllers\Web\RoleController;
use App\Models\Client;
use App\Models\ClientMembership;
use App\Models\Role;
use App\Models\User;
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
     * حسابٍ محصورٍ بمشاريعه ولا يقرأ بها سجلاً: دورُ «عضو فريق» المُسلَّم يحملها على كلّ وحدة.
     */
    private const GUARDED = [
        'payroll' => true, 'vault' => true,
        'fin' => self::WRITES, 'entries' => self::WRITES, 'banks' => [...self::WRITES, 'bankPost'],
        '*' => ['approve', 'staffAccounts'],
    ];

    /** أوّلُ ما في هذا الدور ولا يملكه المانح — باسمه العربيّ — أو null إن جاز المنح */
    public static function beyondRole(User $actor, Role $role): ?string
    {
        if (hub_is_owner($actor)) return null;
        if ($role->is_owner) return 'ملكية النظام';
        if (hub_scoped($actor) && ($role->scope ?? 'all') !== 'proj') return 'نطاق كل المشاريع';

        return self::beyondFlags($actor, $role, null) ?? self::beyondCells($actor, $role, null)
            ?? self::beyondFields($actor, $role);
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

        return self::beyondFlags($actor, $role, [...RoleController::RISKY_FLAGS, 'approve'])
            ?? self::beyondCells($actor, $role, self::GUARDED,
                fn (string $module): bool => hub_scoped($target) && ! ($look && self::reads($target, $module)))
            ?? self::beyondPay($actor, $target);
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

    /** الأدوارُ التي يملك هذا المستخدمُ منحَها — للقوائم، فلا يُعرض خيارٌ يُردّ عند الحفظ */
    public static function assignable(?User $actor): Collection
    {
        return Role::orderByDesc('is_owner')->orderBy('name')->orderBy('id')->get()
            ->filter(fn (Role $r) => $actor !== null && self::beyondRole($actor, $r) === null)->values();
    }

    /** الحارسُ الجازم قبل كتابة الدور: ٤٠٣ يقول ما الذي ينقص ومن يمنحه */
    public static function guardAssign(User $actor, Role $role, ?User $target = null): void
    {
        if ($target && $target->is($actor) && ! hub_is_owner($actor)
            && (string) $target->role_id !== (string) $role->id) {
            abort(403, 'لا يغيّر أحدٌ دورَ حسابه — يغيّره مالكُ النظام');
        }
        if ($lack = self::beyondRole($actor, $role)) {
            abort(403, 'لا تمنح دوراً فيه ما لا تملكه: ' . $lack . ' — يمنحه مالكُ النظام');
        }
    }

    /** أيلزم تأكيدُ الهويّة لمنح هذا الدور؟ — ما يحمل رايةً حسّاسةً أو ملكيّة */
    public static function sensitive(Role $role): bool
    {
        return (bool) $role->is_owner
            || (bool) array_intersect(self::flags($role), [...RoleController::RISKY_FLAGS, 'approve']);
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

    /** أيقرأ هذا الحسابُ سجلاً واحداً في الوحدة؟ بنطاقه هو، لا بخانة دوره */
    private static function reads(User $u, string $module): bool
    {
        return hub_scope(('App\\Models\\' . hub_mod($module)['model'])::query(), $module, $u)->exists();
    }

    /**
     * @param array<string,true|list<string>>|null $only خاناتٌ بعينها، أو null لكلّ المصفوفة
     * @param (callable(string): bool)|null $idle «عرض» هذه الوحدة لا تُري صاحبَها شيئاً، فلا تُحسب
     */
    private static function beyondCells(User $actor, Role $role, ?array $only, ?callable $idle = null): ?string
    {
        foreach (self::arr($role->matrix) as $module => $ops) {
            // خاناتُ `users` عقيمة: إدارةُ المستخدمين رايةٌ لا خانة (RoleController::groupedModules)
            if ($module === 'users') continue;
            $asked = $only === null || ($only[$module] ?? null) === true ? true : [...($only[$module] ?? []), ...$only['*']];
            foreach (array_keys(array_filter((array) $ops)) as $op) {
                if ($asked !== true && ! in_array((string) $op, $asked, true)) continue;
                if (self::holds($actor, (string) $module, (string) $op)) continue;
                if ((string) $op === 'v' && $idle !== null && $idle((string) $module)) continue;

                return '«' . self::opLabel((string) $op) . '» في ' . (hub_mod((string) $module)['label'] ?? $module);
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

    private static function holds(User $actor, string $module, string $op): bool
    {
        if (hub_can($actor, $module, $op)) return true;
        $by = self::IMPLIED_BY[$op] ?? null;
        if ($by === null) return false;

        return str_starts_with($by, 'flag:') ? hub_flag($actor, substr($by, 5)) : hub_can($actor, $module, $by);
    }

    /** حقلٌ محجوبٌ عن المانح (أو للقراءة) لا يفتحه لغيره */
    private static function beyondFields(User $actor, Role $role): ?string
    {
        $holder = (new User)->setRelation('role', $role);
        foreach (self::arr($role->matrix) as $module => $ops) {
            if (empty(((array) $ops)['v']) || ! ($def = hub_mod((string) $module))) continue;
            foreach ($def['fields'] as $f) {
                $mine = hub_field_mode($actor, (string) $module, (string) $f['key']);
                if ($mine === '') continue;
                $theirs = hub_field_mode($holder, (string) $module, (string) $f['key']);
                $opens = $mine === 'hide' ? $theirs !== 'hide' : ($theirs === '' && ! empty(((array) $ops)['e']));
                if ($opens) return 'حقل «' . ($f['label'] ?? $f['key']) . '» في ' . ($def['label'] ?? $module);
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

    private static function opLabel(string $op): string
    {
        return config('hub_roles.ops')[$op] ?? (string) (hub_fine_perms()[$op]['label'] ?? $op);
    }
}
