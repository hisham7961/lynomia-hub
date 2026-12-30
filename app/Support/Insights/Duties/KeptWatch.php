<?php

namespace App\Support\Insights\Duties;

use App\Models\User;
use App\Support\Insights\Commerce\CaseWatch;

/**
 * **راصدُ ما يكتبه أهلُ الشركة أنفسُهم** (التزامٌ وخطرٌ وخطّة)، على `CaseWatch` القائم بلا مرآةٍ خلفه.
 *
 * صاحبُ السجلّ يُبلَّغ، فإن لم يكن له صاحبٌ فمن يملك تعديلَه. وما زاد على العشرة سطرٌ واحدٌ بعدده لا جرسٌ لكلِّ حالة،
 * والمفتوحُ من أمس يبقى مكانُه فلا يُغلق ويُفتح بتبدّل الترتيب.
 */
abstract class KeptWatch extends CaseWatch
{
    public const MORE = 'more';

    /** @return array<string, array<string, mixed>> الأهمُّ أوّلاً */
    abstract protected function all(string $companyId): array;

    protected function linked(string $companyId): bool
    {
        return true;
    }

    protected function cases(string $companyId): ?array
    {
        $all = $this->all($companyId);
        $one = array_slice(array_intersect_key($all, $this->open($companyId)) + $all, 0, self::MAX_OPEN - 1, true);
        if (count($all) === count($one) + 1) $one = array_slice($all, 0, self::MAX_OPEN, true);
        elseif (($rest = count($all) - count($one)) > 0) {
            $one[self::MORE] = ['title' => 'و' . \App\Support\Platform\Counted::of($rest, 'case') . ' أخرى تحتاج عملاً', 'subject' => null, 'body' => 'القائمةُ كاملةً في الشاشة.', 'severity' => 'medium',
                'link' => route('compliance.board', ['company' => $companyId], false)];
        }

        return ['raise' => $one, 'hold' => array_keys($one), 'still' => array_keys($all)];
    }

    protected function readers(string $companyId): array
    {
        return self::keepers($this->module(), $companyId);
    }

    /** صاحبُ السجلّ إن كان حسابُه نشطاً، وإلا من يملك تعديلَه في هذه الشركة @return list<string> */
    protected static function told(string $module, string $companyId, ?string $owner): array
    {
        return $owner !== null && User::query()->whereKey($owner)->where('status', User::STATUS_ACTIVE)->exists() ? [$owner] : self::keepers($module, $companyId);
    }

    /** @return list<string> */
    private static function keepers(string $module, string $companyId): array
    {
        $ids = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if (hub_is_client($u) || ! hub_can($u, $module, 'e')) continue;
            if (($c = hub_company_ids($u)) === null || in_array($companyId, $c, true)) $ids[] = (string) $u->id;
        }

        return $ids;
    }
}
