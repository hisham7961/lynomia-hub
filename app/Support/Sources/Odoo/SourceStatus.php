<?php

namespace App\Support\Sources\Odoo;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Mirror\OdooSyncReject;
use App\Models\Mirror\OdooSyncRun;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** حالُ الاستيراد لكلِّ حسابٍ وكيان — لشاشة المالك. ولا يحمل رقمَ مبيعات */
final class SourceStatus
{
    /**
     * @param  Collection<int, \App\Models\OdooConnection>  $conns
     * @return array{on: list<string>, extra: array<string, list<string>>, rows: array<string, array{companies: array<int, OdooCompany>, ready: bool, entities: list<array{label: string, tone: string, state: string, error: ?string, held: int, through: ?CarbonImmutable}>}>}
     */
    public static function forConnections(Collection $conns): array
    {
        $ids = $conns->pluck('id')->all();
        $on = CompanyFeatures::onlyEnabled(MirrorScope::FEATURE);
        $extra = array_map(fn (string $f) => CompanyFeatures::onlyEnabled($f), array_combine(array_column(MirrorScope::AREAS, 'feature'), array_column(MirrorScope::AREAS, 'feature')));
        // نُشرت الشيفرةُ ولم تُرحَّل القاعدة: الاتصالاتُ تُعرض، ولا استيرادَ بعد
        if (! SchemaCache::hasTable('odoo_companies')) return ['on' => [], 'extra' => $extra, 'rows' => array_fill_keys($ids, ['companies' => [], 'ready' => false, 'entities' => []])];
        $companies = OdooCompany::query()->where('removed_at', null)->get()->sortBy('odoo_id');
        $cursors = OdooSyncCursor::query()->whereIn('connection_id', $ids)->get()->keyBy(fn ($c) => $c->connection_id . '|' . $c->entity);
        $held = OdooSyncReject::query()->whereIn('connection_id', $ids)->selectRaw('connection_id, entity, count(*) as n')->groupBy('connection_id', 'entity')
            ->get()->mapWithKeys(fn ($r) => [$r->connection_id . '|' . $r->entity => (int) $r->n]);
        $running = OdooSyncRun::query()->whereIn('connection_id', $ids)->where('status', 'running')->where('started_at', '>=', now()->subMinutes(15))
            ->get(['connection_id', 'entity'])->mapWithKeys(fn ($r) => [$r->connection_id . '|' . $r->entity => true]);

        $rows = [];
        foreach ($ids as $id) {
            $mine = $companies->where('connection_id', $id)->values();
            $entities = [];
            $lanes = array_map(fn (string $e) => [$e, ReadModels::spec($e)['label']], MirrorSync::shared($id));
            foreach (['books', 'stock', 'purchases'] as $area) {
                foreach (MirrorSync::companiesOf($id, $area) as $co) foreach (ReadModels::ofAreas($area) as $e) $lanes[] = [$e . '@' . $co->odoo_id, ReadModels::spec($e)['label'] . ' — ' . $co->name];
            }
            foreach ($lanes as [$e, $label]) {
                $c = $cursors->get("{$id}|{$e}");
                $sweep = $cursors->get("{$id}|{$e}#ids");
                $error = ($c->failures ?? 0) > 0 ? $c->last_error : (($sweep->failures ?? 0) > 0 ? $sweep->last_error : null);
                [$tone, $state] = match (true) {
                    isset($running["{$id}|{$e}"]) => ['wn', 'جارٍ الآن'],
                    $error !== null => ['bad', 'تعثّر'],
                    $c === null => ['wn', 'لم يبدأ'],
                    $c->absent_at !== null => ['', 'غيرُ مثبّتٍ في المصدر'],
                    $c->first_completed_at === null => ['wn', 'أوّلُ استيرادٍ لم يكتمل'],
                    default => ['ok', 'مكتمل'],
                };
                $entities[] = ['label' => $label, 'tone' => $tone, 'state' => $state, 'error' => $error, 'held' => $held["{$id}|{$e}"] ?? 0,
                    'through' => $c?->complete_through_utc ? CarbonImmutable::parse($c->complete_through_utc, 'UTC')->setTimezone((string) config('app.timezone')) : null];
            }
            $rows[$id] = ['companies' => $mine->all(), 'ready' => $mine->whereIn('company_id', $on)->isNotEmpty(), 'entities' => $entities];
        }

        return ['on' => $on, 'extra' => $extra, 'rows' => $rows];
    }
}
