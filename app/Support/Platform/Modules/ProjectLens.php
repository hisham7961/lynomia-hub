<?php

namespace App\Support\Platform\Modules;

use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\Schema;

/**
 * عدسةُ المشروع (`?p=`): كيف تُوصَل الوحدةُ بمشروعها، ومن يُضيَّق له بها.
 *
 * القائمةُ المضيَّقةُ تقول أيُّ السجلّات لهذا المشروع ولو لم تطبع الربط. فمن حُجب عنه الحقلُ الذي يصل
 * الوحدةَ بمشروعها تبقى له كما هي بلا عدسة، وتسمّي له الشاشةُ الوحدة.
 */
final class ProjectLens
{
    /** وحداتٌ تصل إلى مشروعها بأكثرَ من طريق، والعدسةُ تأخذ بها كلِّها */
    private const ALSO = [
        'obligations' => ['obligations' => ['contractId'], 'contracts' => ['projectId']],
        'ideas' => ['ideas' => ['serviceId'], 'services' => ['projectId']],
        'deps' => ['deps' => ['appId', 'serverId'], 'apps' => ['projectId'], 'servers' => ['projectId']],
        // والموظفُ في المشروع بمهامّه فيه: من المكلَّف بها إلى حسابه
        'tasks' => ['tasks' => ['assigneeId'], 'hr' => ['userId']],
    ];

    /**
     * مباشرةً بعمود، أو بقفزةٍ واحدة، أو لا طريق. ٦٤ وحدة من ٧٣ مباشرة، واثنتان بقفزة، وسبعٌ لا علاقة
     * لها بمشروع أصلاً — وهذه الأخيرة **تُقال صراحةً** بدل أن تعرض كل شيء وكأن المُرشِّح طُبّق.
     *
     * @return array{mode: string, col?: string, table?: string}
     */
    public static function path(string $module): array
    {
        static $memo = [];
        if (isset($memo[$module])) return $memo[$module];

        $def = hub_mod($module);
        $t = $def['table'] ?? null;
        if (! $t || ! Schema::hasTable($t)) return $memo[$module] = ['mode' => 'none'];
        if (SchemaCache::hasColumn($t, 'project_id')) return $memo[$module] = ['mode' => 'direct', 'col' => 'project_id'];

        // قفزةٌ واحدة عبر مرجعٍ يحمل المشروع
        foreach (['app_id' => 'applications', 'emp_id' => 'employees', 'client_id' => 'clients',
                  'contract_id' => 'contracts', 'asset_id' => 'assets', 'objective_id' => 'objectives',
                  'social_id' => 'social_accounts', 'policy_id' => 'policies'] as $c => $tt) {
            if (SchemaCache::hasColumn($t, $c) && SchemaCache::hasColumn($tt, 'project_id')) {
                return $memo[$module] = ['mode' => 'via', 'col' => $c, 'table' => $tt];
            }
        }

        return $memo[$module] = ['mode' => 'none'];
    }

    /** أرَبطُ هذه الوحدة بمشروعها محجوبٌ عن القارئ؟ */
    public static function blind(string $module, $user = null): bool
    {
        foreach (self::ALSO[$module] ?? [] as $m => $keys) if (FieldMask::hidden($m, $keys, $user)) return true;
        $path = self::path($module);
        if ($path['mode'] === 'none') return false;
        if (FieldMask::column($module, $path['col'], $user)) return true;
        if ($path['mode'] === 'via') {
            foreach (hub_modules() as $m => $def) if ($def['table'] === $path['table']) return FieldMask::column((string) $m, 'project_id', $user);
        }

        return false;
    }

    /** يضيّق الاستعلامَ بالمشروع. وبلا عدسةٍ، أو بلا طريقٍ إليه، أو والربطُ محجوبٌ عن القارئ: يعود كما هو، والشاشةُ تقول ذلك */
    public static function apply($q, string $module, ?string $projectId)
    {
        if (! $projectId || self::blind($module)) return $q;
        $path = self::path($module);

        return match ($path['mode']) {
            'direct' => $q->where($path['col'], $projectId),
            'via' => $q->whereIn($path['col'], fn ($sub) => $sub->select('id')->from($path['table'])->where('project_id', $projectId)),
            default => $q,
        };
    }
}
