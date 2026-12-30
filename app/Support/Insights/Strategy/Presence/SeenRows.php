<?php

namespace App\Support\Insights\Strategy\Presence;

use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\Modules\ModuleTenancy;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * سجلاتُ وحدةٍ لشركةٍ كما يراها هذا القارئ. ما حُجب عن دوره من الحقول يصل فارغاً، فلا يُعرض ولا يُبنى عليه خبرٌ من
 * حيث لا ننتبه.
 */
final class SeenRows
{
    /** أقصى ما يُعرض من سجلات وحدةٍ في الصفحة */
    public const MOST = 200;

    /** سجلاتُ هذه الشركة، أو null لوحدةٍ لا يقرؤها */
    public static function in(User $u, string $module, string $companyId): ?Builder
    {
        $q = SectionAccess::mayRead(SectionAccess::PRESENCE, $u, $companyId) ? hub_read($module, $u) : null;

        return $q === null ? null : ModuleTenancy::within($q, $module, [$companyId]);
    }

    /**
     * @param  list<string>  $fields  مفاتيحُ حقولٍ في سجل الوحدات
     * @param  list<string>  $also  أعمدةٌ ليست حقولاً
     * @return Collection<int, \stdClass>
     */
    public static function get(User $u, string $module, Builder $q, array $fields, array $also = [], int $most = self::MOST): Collection
    {
        $cols = array_column(hub_mod($module)['fields'], 'col', 'key');
        $rows = $q->orderBy('id')->limit($most)->get(['id', ...array_map(fn (string $f) => $cols[$f], $fields), ...$also]);
        foreach ($fields as $f) if (! self::sees($u, $module, $f)) foreach ($rows as $r) $r->{$cols[$f]} = null;

        return $rows;
    }

    public static function sees(User $u, string $module, string ...$fields): bool
    {
        foreach ($fields as $f) if (hub_field_mode($u, $module, $f) === 'hide') return false;

        return true;
    }
}
