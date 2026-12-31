<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\FabricEntityChange;
use App\Models\Fabric\FabricEntityLink;
use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Identity\Bound;
use App\Support\Fabric\Identity\Said;
use App\Support\Fabric\Identity\Transfers;
use Illuminate\Support\Facades\DB;

/**
 * ما قرّره شخصٌ في أشياءَ يغيّر ما يتّفق منها: يُعاد النظرُ في أيّامها وحدها، فيرى أثرَ قراره في صفحته. وإن تعذّر فالقرارُ
 * قائمٌ وتلحق به مطابقةُ الساعة.
 */
final class After
{
    private const KINDS = ['order' => [ReconciliationCase::ORDER_BOOKS, ReconciliationCase::ORDER_PAYMENT], 'transfer' => [ReconciliationCase::PAYOUT_BANK]];

    private const DATASETS = ['order' => ['orders'], 'transfer' => ['payouts', 'movements']];

    /** يومٌ أثقلُ من هذا يُترك لمطابقة الساعة: لا تنتظره صفحة */
    private const MOST = 3000;

    public function __construct(private readonly Reconciling $all) {}

    /** @param list<FabricEntityChange> $changes */
    public function deciding(string $company, array $changes): void
    {
        try {
            foreach (self::KINDS as $kind => $cases) {
                $its = array_filter($changes, static fn (FabricEntityChange $one): bool => $one->kind === $kind);
                $days = $its === [] ? [] : self::days($company, $kind, array_values($its));
                if ($days !== []) foreach ($cases as $case) $this->all->on($company, $days, $case);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  non-empty-list<FabricEntityChange>  $changes
     * @return list<string> أيّامُ كلِّ ما يقوم على هذه الأشياء
     */
    private static function days(string $company, string $kind, array $changes): array
    {
        $links = array_merge(...array_map(static fn (FabricEntityChange $one): array => [...$one->begun, ...$one->ended], $changes));
        $things = array_values(array_unique(array_filter(array_merge(...array_map(static fn (FabricEntityChange $one): array => [$one->fabric_entity_id, $one->other_entity_id], $changes)))));
        // ما غادر الشيءَ وما بقي عليه
        $refs = FabricEntityLink::query()->where('company_id', $company)->where(static fn ($w) => $w->whereIn('id', $links)->orWhere(static fn ($its) => $its->whereIn('fabric_entity_id', $things)->whereNotNull('live_key')))->get()->map(static fn (FabricEntityLink $one): string => $one->ref())->all();
        [, $on] = Bound::to($company, $kind, $refs);
        $by = $days = [];
        foreach (array_unique(array_merge($refs, ...array_values($on))) as $ref) {
            [$origin, $key] = Said::parts($ref);
            if (($source = Said::sourceOf($origin)) === null) continue;
            [$set, $its] = $kind === 'transfer' ? Transfers::factOf($key) : ['orders', $key];
            $by[$set][$source][] = $its;
        }
        foreach ($by as $set => $sources) foreach ($sources as $source => $keys) foreach (array_chunk($keys, 500) as $some) {
            array_push($days, ...DB::table("fabric_{$set}")->where('company_id', $company)->where('connect_source_id', $source)->whereIn('key', $some)->whereNotNull('on_day')->distinct()->pluck('on_day')->map(static fn (string $day): string => substr($day, 0, 10))->all());
        }
        $days = array_values(array_unique($days));

        return array_values(array_filter($days, static fn (string $day): bool => array_sum(array_map(static fn (string $set): int => DB::table("fabric_{$set}")->where('company_id', $company)->where('on_day', $day)->count(), self::DATASETS[$kind])) <= self::MOST));
    }
}
