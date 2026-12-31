<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Platform\Modules\ModuleTenancy;
use App\Support\Platform\RecordCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * **ما يحدّ شخصاً: شركاتُه ومشاريعُه وعملاؤه، والسؤالُ عن سجلٍّ واحد.**
 *
 * الحدودُ الثلاثةُ هي حدودُ القائمة (`hub_scope`)، فما تعرضه يُحفظ وما هو لغيره لا يُحفظ. وما ليس لأحدٍ (لا شركةَ ولا مشروعَ ولا
 * عميل) قد لا تعرضه القائمةُ، ولا يضيع به حقُّ أحد: يبقى أثراً لعمله على سجلّه، كالصنف والأصل المشتركين.
 */
final class RecordLimits
{
    /**
     * @param  list<string>|null  $companies  كلُّها لا المختارةُ وحدَها: من له الشركتان يُتمّ ما بدأه غيرُه
     * @param  bool  $projects  مشاريعُه وحدَها؟ وتُقرأ حين يُسأل عنها: قد يُضاف إليها في الطلب نفسِه
     * @param  list<string>|null  $clients
     */
    private function __construct(private readonly User $u, private readonly ?array $companies, private readonly bool $projects, private readonly ?array $clients) {}

    /**
     * null لمن لا يحدّه شيء. والعميلُ حدُّه عميلُه لا شركةٌ تخدمه.
     *
     * @param  \Closure(User): ?list<string>  $kids  عملاؤه: تُقرأ من القاعدة، فمرّةً في الطلب
     */
    public static function of(User $u, \Closure $kids): ?self
    {
        if (hub_is_owner($u)) return null;
        $client = hub_is_client($u);
        $companies = $client ? null : OneCompany::reach($u);
        $clients = $client || filled($u->clients) ? $kids($u) : null;      // الموظّفُ لا يُسأل عن عضويّاته ما لم يُحصر في عملاء

        return $companies === null && ! hub_scoped($u) && $clients === null ? null : new self($u, $companies, hub_scoped($u), $clients);
    }

    /**
     * لمن هذا السجلُّ إن لم يكن ممّا فُتح له؟ `null`: له أو ليس لأحد.
     *
     * @param  bool  $offered  عرضه عليه منتقي نموذجه، وهو لا يُضيَّق بالمشروع: فلا يُردّ لأجله
     */
    public function outside(string $module, object $row, bool $offered = false): ?string
    {
        if ($module === 'users') return null;
        $what = match (true) {
            $this->companies !== null && ! ModuleTenancy::holds($module, $row, $this->companies)
                && ($of = ModuleTenancy::company($module, $row) ?? RecordCompany::of($module, $row)) !== null && ! in_array($of, $this->companies, true) => 'الشركات',
            ! $offered && $this->elsewhere($module, $row) && ! (hub_has_assignee_col($module) && (string) ($row->assignee_id ?? '') === (string) $this->u->id) => 'المشاريع',
            $this->clients !== null && self::apart($row, hub_client_col($module), $this->clients) => 'العملاء',
            default => null,
        };

        return $what === null || $this->theirs($module, $row) ? null
            : 'لم يُحفظ شيء: هذا الفعلُ يغيّر سجلّاً في «' . (hub_mod($module)['label'] ?? $module) . '» خارج ' . $what . ' المفتوحة لك. يُتمّه زميلٌ ' . ($what === 'الشركات' ? 'له الشركتان.' : 'يصل إليه.');
    }

    /** أيُنقل السجلُّ بهذه الكتابة إلى ما ليس له: شركةٍ أو أبٍ يحملها أو مشروعٍ أو عميل؟ من أيِّ بابٍ جاءت، واستعادةُ نسخةٍ منها */
    public function moved(string $module, Model $m, bool $adding): ?string
    {
        $row = (object) $m->getAttributes();
        [$col, $via] = ModuleTenancy::owner($module) ?? [null, false];
        $moves = fn (?string $c) => $c !== null && ! $adding && $m->isDirty($c);
        $out = ($this->companies !== null && $col !== null && ($moves($col) || ($adding && $via))
                && ($of = ModuleTenancy::company($module, $row)) !== null && ! in_array($of, $this->companies, true))
            || ($module !== 'projects' && $moves(hub_project_col($module)) && $this->elsewhere($module, $row))
            || ($this->clients !== null && $moves(hub_client_col($module)) && self::apart($row, hub_client_col($module), $this->clients));

        return $out ? 'لم يُحفظ شيء: هذا يضع السجلَّ في «' . (hub_mod($module)['label'] ?? $module) . '» خارج ما فُتح لك من الشركات والمشاريع والعملاء.' : null;
    }

    /** سجلٌّ يسمّيه بمعرّفه في حقلٍ وهو محجوبٌ عنه: يُردّ كما يُردّ ما لا وجودَ له. وغيرُ الموجود يردّه `exists` */
    public function hides(string $ref, string $id): bool
    {
        if ($ref === 'users' || ($table = hub_ref_table($ref)) === null || ($row = DB::table($table)->where('id', $id)->first()) === null) return false;
        if (! empty(config("hub_tenancy.ref_scope.{$ref}.narrow"))) return ! hub_scope(DB::table($table)->where('id', $id), $ref, $this->u)->exists();

        return $this->outside($ref, $row, $ref !== 'projects') !== null;
    }

    private function elsewhere(string $module, object $row): bool
    {
        if (! $this->projects) return false;
        $me = (string) $this->u->id;
        // مشروعٌ يديره أو هو من أعضائه له، ولو لم تبلغ قائمتَه المحفوظةَ إضافتُه بعد
        if ($module === 'projects' && ((string) ($row->manager_id ?? '') === $me || str_contains(is_string($in = $row->members ?? '') ? $in : (string) json_encode($in), $me))) return false;

        return self::apart($row, $module === 'projects' ? 'id' : hub_project_col($module), array_map('strval', $this->u->visibleProjectIds()));
    }

    /** @param list<string> $mine */
    private static function apart(object $row, ?string $col, array $mine): bool
    {
        return $col !== null && filled($row->{$col} ?? null) && ! in_array((string) $row->{$col}, $mine, true);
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
