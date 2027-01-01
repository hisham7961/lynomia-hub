<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Platform\Modules\ModuleTenancy;
use App\Support\Platform\RecordCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * **ما يحدّ شخصاً عند الكتابة: شركاتُه، والسؤالُ عن سجلٍّ واحد.**
 *
 * بقاعدة القائمة (`ModuleTenancy`). ومشاريعُ الشخص وعملاؤه لا يُسأل عنها هنا: يُسند إليه ما ليس في مشاريعه ويحسم طلباً عليه
 * ويرقّي فكرتَه مشروعاً، فأبوابُها (القائمةُ والصفحةُ والنموذج) هي التي تحدّه. وما ليس لشركةٍ يبقى أثراً لعمله على سجلّه.
 */
final class RecordLimits
{
    /** @param  list<string>  $companies  كلُّها لا المختارةُ وحدَها: من له الشركتان يُتمّ ما بدأه غيرُه */
    private function __construct(private readonly User $u, private readonly array $companies) {}

    /** null لمن لا تحدّه شركة. والعميلُ حدُّه عميلُه لا شركةٌ تخدمه */
    public static function of(User $u): ?self
    {
        return hub_is_client($u) || ($companies = OneCompany::reach($u)) === null ? null : new self($u, $companies);
    }

    /** لمن هذا السجلُّ إن لم يكن ممّا فُتح له؟ `null`: له أو ليس لأحد */
    public function outside(string $module, object $row): ?string
    {
        if ($module === 'users' || ModuleTenancy::holds($module, $row, $this->companies)) return null;
        $of = ModuleTenancy::company($module, $row) ?? RecordCompany::of($module, $row);

        return $of === null || in_array($of, $this->companies, true) || $this->theirs($module, $row) ? null
            : 'لم يُحفظ شيء: هذا الفعلُ يغيّر سجلّاً في «' . (hub_mod($module)['label'] ?? $module) . '» خارج الشركات المفتوحة لك. يُتمّه زميلٌ له الشركتان.';
    }

    /** أيُنقل السجلُّ بهذه الكتابة إلى شركةٍ ليست له، بعمودها أو بأبٍ يحملها؟ من أيِّ بابٍ جاءت، واستعادةُ نسخةٍ منها */
    public function moved(string $module, Model $m, bool $adding): ?string
    {
        [$col, $via] = ModuleTenancy::owner($module) ?? [null, false];
        if ($col === null || ! ($adding ? $via : $m->isDirty($col))) return null;
        $of = ModuleTenancy::company($module, (object) $m->getAttributes());

        return $of === null || in_array($of, $this->companies, true) ? null
            : 'لم يُحفظ شيء: هذا يضع السجلَّ في «' . (hub_mod($module)['label'] ?? $module) . '» خارج الشركات المفتوحة لك.';
    }

    /**
     * سجلٌّ يسمّيه بمعرّفه في حقلٍ وهو محجوبٌ عنه: يُردّ كما يُردّ ما لا وجودَ له. وغيرُ الموجود يردّه `exists`. وما يحجبه
     * مشروعٌ أو عميلٌ لا يُردّ هنا، فمن تحدّه هي أيضاً يُسأل عن الشركة وحدَها.
     */
    public function hides(string $ref, string $id): bool
    {
        if ($ref === 'users' || ($table = hub_ref_table($ref)) === null || ($row = DB::table($table)->where('id', $id)->first()) === null) return false;
        if (empty(config("hub_tenancy.ref_scope.{$ref}.narrow"))) return $this->outside($ref, $row) !== null;
        if (hub_scoped($this->u) || hub_client_ids($this->u) !== null) return ! ModuleTenancy::holds($ref, $row, $this->companies);

        return ! hub_scope(DB::table($table)->where('id', $id), $ref, $this->u)->exists();
    }

    /** ما هو له أينما كان: ملفُّه الوظيفيُّ وإجازتُه وحضورُه وتقريرُه وطلبُه */
    private function theirs(string $module, object $row): bool
    {
        $me = (string) $this->u->id;

        return match ($module) {
            'hr' => (string) ($row->user_id ?? '') === $me,
            'leaves', 'attend' => filled($row->emp_id ?? null) && (string) DB::table('employees')->where('id', $row->emp_id)->value('user_id') === $me,
            'updates' => (string) ($row->created_by ?? '') === $me,
            'approvals' => in_array($me, [(string) ($row->requested_by ?? ''), (string) ($row->created_by ?? '')], true),
            default => false,
        };
    }
}
