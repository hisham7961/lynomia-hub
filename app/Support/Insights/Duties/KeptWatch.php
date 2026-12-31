<?php

namespace App\Support\Insights\Duties;

use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Insights\Commerce\CaseWatch;
use Illuminate\Support\Facades\DB;

/**
 * **راصدُ ما يكتبه أهلُ الشركة أنفسُهم** (التزامٌ وخطرٌ وخطّة)، على `CaseWatch` القائم بلا مرآةٍ خلفه.
 *
 * صاحبُ السجلّ يُبلَّغ إن كان يراه، وإلا فمن يملك تعديلَه: لا يُسكت صاحبٌ لا يرى السجلَّ الخبرَ عن الجميع. وما زاد على
 * العشرة سطرٌ واحدٌ بعدده. والأهمُّ (`rank`) يسبق المفتوحَ من أمس، والمفتوحُ يسبق ما هو من رتبته فلا يُغلق ويُفتح بتبدّل
 * الترتيب.
 */
abstract class KeptWatch extends CaseWatch
{
    public const MORE = 'more';

    /** @var array<string, list<string>> */
    private array $keep = [];

    /** @return array<string, array<string, mixed>> بمفاتيحها، ومع كلٍّ `rank` (الأصغرُ أهمّ) و`owner_id` */
    abstract protected function all(string $companyId): array;

    /** كلُّ ما يحتاج عملاً الآن، نُبِّه عليه أو طُوي في سطر العدد @return list<string> */
    public function every(string $companyId): array
    {
        return array_map('strval', array_keys($this->all($companyId)));
    }

    protected function linked(string $companyId): bool
    {
        return true;
    }

    protected function cases(string $companyId): ?array
    {
        $all = $this->all($companyId);
        $open = $this->open($companyId);
        $at = [];
        foreach ($all as $k => $c) $at[$k] = [$c['rank'], isset($open[$k]) ? 0 : 1, count($at)];
        uksort($all, fn ($a, $b) => $at[$a] <=> $at[$b]);
        $one = array_slice($all, 0, self::MAX_OPEN - 1, true);
        if (count($all) === count($one) + 1) $one = $all;
        elseif (($rest = count($all) - count($one)) > 0) {
            $one[self::MORE] = ['title' => 'و' . \App\Support\Platform\Counted::of($rest, 'case') . ' أخرى تحتاج عملاً', 'subject' => null, 'body' => 'القائمةُ كاملةً في الشاشة.', 'severity' => 'medium',
                'link' => $this->list($companyId)];
        }

        $one = array_map(fn (array $c) => array_diff_key($c, ['rank' => 1, 'owner_id' => 1]) + (isset($c['record_id']) ? ['recipients' => $this->told($c, $companyId)] : []), $one);

        return ['raise' => $one, 'hold' => array_keys($one), 'still' => array_keys($all)];
    }

    /** الشاشةُ التي فيها البقيّة */
    protected function list(string $companyId): string
    {
        return route('compliance.board', ['company' => $companyId], false);
    }

    protected function readers(string $companyId): array
    {
        return self::keepers($this->module(), $companyId);
    }

    /** صاحبُ السجلّ إن كان حسابُه نشطاً ويرى ما في التنبيه، وإلا من يملك تعديلَه في هذه الشركة @param array<string, mixed> $c @return list<string> */
    private function told(array $c, string $companyId): array
    {
        $o = $c['owner_id'] === null ? null : User::with('role')->where('status', User::STATUS_ACTIVE)->find($c['owner_id']);
        $sees = $o !== null && ! hub_is_client($o) && hub_can($o, $c['module'], 'v') && array_filter($c['fields'], fn (string $f) => hub_field_mode($o, $c['module'], $f) === 'hide') === []
            && hub_scope(DB::table((string) hub_mod($c['module'])['table']), $c['module'], $o)->where('id', $c['record_id'])->exists();

        return $sees ? [(string) $o->id] : ($this->keep[$c['module'] . $companyId] ??= self::keepers($c['module'], $companyId));
    }

    /** @return list<string> */
    private static function keepers(string $module, string $companyId): array
    {
        $ids = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if (hub_is_client($u)) continue;
            // من يعدّلها بدوره في شركاته، أو بمنحةٍ في هذه الشركة وحدَها
            if (! hub_can($u, $module, 'e') ? in_array($companyId, CompanyAuthority::companies($u, $module, 'e'), true)
                : (($c = hub_company_ids($u)) === null || in_array($companyId, $c, true))) $ids[] = (string) $u->id;
        }

        return $ids;
    }
}
