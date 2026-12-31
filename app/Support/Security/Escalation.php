<?php

// الأصل: premier-dash bcbd06372 backend/app/Domain/Access/Escalation.php (المنطقُ لا الحرف)

namespace App\Support\Security;

use App\Http\Controllers\Web\RoleController;
use App\Models\Role;
use App\Models\User;
use App\Support\Access\CompanyAuthority;

/**
 * **لا أحدَ يمنح سلطةً لا يملكها — ولا يغيّر سلطةَ حسابه هو.**
 *
 * حاملُ «إدارة المستخدمين» كان يمنح أيَّ دورٍ عدا دورَ المالك: دوراً يكشف الأسرارَ أو يعتمد
 * الرواتبَ وهو لا يملكهما، لغيره أو لنفسه. فالدورُ لا يُسنَد إلا ممّن يملك كلَّ ما فيه
 * (الرايات، وخانات المصفوفة، والنطاق، والحقول المحجوبة)، ودورُ المرء نفسه يغيّره غيرُه.
 * والمالكُ خارج القاعدة: سلطتُه هي ما يُقاس عليه.
 *
 * كلُّ مسارٍ يكتب `users.role_id` يمرّ من هنا: شاشةُ المستخدمين، وفتحُ حساب الموظف من ملفّه،
 * والتعيينُ من مسار التوظيف. والاستيرادُ وواجهاتُ API والجوال تردّ وحدةَ `users` أصلاً (٤٠٤).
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

    /** أوّلُ ما في هذا الدور ولا يملكه المانح — باسمه العربيّ — أو null إن جاز المنح */
    public static function beyondRole(User $actor, Role $role): ?string
    {
        if (hub_is_owner($actor)) return null;
        if ($role->is_owner) return 'ملكية النظام';
        if (hub_scoped($actor) && ($role->scope ?? 'all') !== 'proj') return 'نطاق كل المشاريع';

        if ($flag = self::beyondFlags($actor, $role, null)) return $flag;

        foreach (self::arr($role->matrix) as $module => $ops) {
            // خاناتُ `users` عقيمة: إدارةُ المستخدمين رايةٌ لا خانة (RoleController::groupedModules)
            if ($module === 'users') continue;
            foreach (array_keys(array_filter((array) $ops)) as $op) {
                if (! self::holds($actor, (string) $module, (string) $op)) {
                    return '«' . self::opLabel((string) $op) . '» في ' . (hub_mod((string) $module)['label'] ?? $module);
                }
            }
        }

        return self::beyondFields($actor, $role);
    }

    /**
     * **حسابٌ لا يستولي عليه هذا الفاعل:** تبديلُ كلمة مرور حسابٍ أو بريدِه يعطي صاحبَ التبديل كلَّ
     * ما في الحساب. فإن حمل رايةً حسّاسةً لا يملكها الفاعل رُدّ. (الراياتُ وحدَها، فإعادةُ كلمة
     * مرورِ موظفٍ عاديّ تبقى عملَ إدارةِ المستخدمين.)
     */
    public static function beyondAccount(User $actor, User $target): ?string
    {
        if (hub_is_owner($actor) || $target->is($actor)) return null;
        if (! ($role = $target->role)) return null;
        if ($role->is_owner) return 'ملكية النظام';

        return self::beyondFlags($actor, $role, [...RoleController::RISKY_FLAGS, 'approve']);
    }

    /** الأدوارُ التي يملك هذا المستخدمُ منحَها — للقوائم، فلا يُعرض خيارٌ يُردّ عند الحفظ */
    public static function assignable(?User $actor): \Illuminate\Support\Collection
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

    /** أله هذا الفعلُ في كلِّ ما يراه: بخانته أو بما يشملها؟ وما زِيد له في شركةٍ بعينها ليس منه (`CompanyAuthority`) */
    public static function holds(User $actor, string $module, string $op): bool
    {
        if (CompanyAuthority::byRole($actor, $module, $op)) return true;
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

    public static function opLabel(string $op): string
    {
        return config('hub_roles.ops')[$op] ?? (string) (hub_fine_perms()[$op]['label'] ?? $op);
    }
}
