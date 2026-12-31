<?php

namespace App\Support\Platform;

use App\Models\Company;
use App\Models\CompanyFeature;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * **القدرةُ لكلِّ شركة** — التفعيلُ التدريجيّ لما يُدمج من Premier.
 *
 * السقفُ العامّ في `config/hub_features.php` (`FeatureRegistry`)، وفوقه صفٌّ لكلِّ شركة.
 * والشركةُ المحذوفةُ مغلقةٌ مهما قال صفُّها، وتعود كما كانت حين تُستعاد.
 * **غيابُ الصفّ = مغلق**، والمفتاحُ غيرُ المسجَّل مغلقٌ أيضاً (بخلاف `hub_capability` التي
 * تعيد `true` له كي لا تكسر القديم). والإطفاءُ يوقف القراءةَ والعملَ ولا يمحو سجلّاً.
 * وبين نشر الشيفرة وترحيل القاعدة لا جدولَ بعد: القدراتُ كلُّها مغلقة، والشاشاتُ القائمةُ تفتح كما كانت.
 */
final class CompanyFeatures
{
    public const AUDIT_ACTION = 'تفعيل قدرة لشركة';

    public static function on(string $key, ?string $companyId): bool
    {
        return $companyId !== null && self::onlyEnabled($key, [$companyId]) !== [];
    }

    /** الشركاتُ المفعَّلةُ من القائمة — وnull = كلُّ المفعَّل @param list<string>|null $companyIds @return list<string> */
    public static function onlyEnabled(string $key, ?array $companyIds = null): array
    {
        if ($companyIds === []) return [];   // لا شركةَ له: لا يُسأل عنها
        if (! in_array($key, FeatureRegistry::keys(), true) || ! FeatureRegistry::available($key) || ! SchemaCache::hasTable('company_features')) return [];

        return self::standing()->where('feature_key', $key)
            ->when($companyIds !== null, fn ($q) => $q->whereIn('company_id', $companyIds))
            ->orderBy('company_id')->pluck('company_id')->map('strval')->all();
    }

    /**
     * ما فُعِّل في شركاتٍ قائمة. وما في السلة لا يُقرأ له ولا يُعمل: لوحُ القدرات لا يعرضه فلا يُطفئه أحد
     *
     * @return Builder<CompanyFeature>
     */
    public static function standing(): Builder
    {
        return CompanyFeature::where('enabled', true)->whereIn('company_id', Company::query()->select('id'));
    }

    /** حالةُ القدرة في كلِّ شركةٍ قائمة وآخرُ قرارٍ فيها — لشاشة المالك @return list<array{id:string,name:string,enabled:bool,reason:?string,by:?string,at:mixed}> */
    public static function board(string $key): array
    {
        $rows = SchemaCache::hasTable('company_features') ? CompanyFeature::query()->where('feature_key', $key)->orderBy('id')->get()->keyBy('company_id') : collect();
        $names = User::withTrashed()->whereIn('id', $rows->pluck('decided_by')->filter()->unique())->pluck('name', 'id');

        return Company::all()->sortBy('name_ar')->map(fn (Company $c) => [
            'id' => (string) $c->id, 'name' => (string) ($c->name_ar ?: $c->name_en),
            'enabled' => (bool) ($rows[$c->id]->enabled ?? false), 'reason' => $rows[$c->id]->reason ?? null,
            'by' => $names[$rows[$c->id]->decided_by ?? ''] ?? null, 'at' => $rows[$c->id]->decided_at ?? null,
        ])->values()->all();
    }

    /** للمالك وحده، بسببٍ مكتوبٍ وأثرِ تدقيق */
    public static function set(User $by, string $key, string $companyId, bool $enabled, string $reason): CompanyFeature
    {
        abort_unless((bool) $by->role?->is_owner, 403);
        abort_unless(in_array($key, FeatureRegistry::keys(), true), 404);
        abort_if(trim($reason) === '', 422, 'السببُ مطلوب');

        $row = CompanyFeature::updateOrCreate(['company_id' => $companyId, 'feature_key' => $key],
            ['enabled' => $enabled, 'reason' => mb_substr(trim($reason), 0, 300), 'decided_by' => $by->id, 'decided_at' => now()]);
        hub_audit(self::AUDIT_ACTION, 'companies', $companyId, $key, ['after' => ['enabled' => $enabled, 'reason' => $row->reason]]);

        return $row;
    }
}
