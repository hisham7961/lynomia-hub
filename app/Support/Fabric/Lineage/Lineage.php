<?php

namespace App\Support\Fabric\Lineage;

use App\Models\User;
use App\Support\Fabric\Contracts\KnowsFigures;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * كيف جاء الرقم: قاعدتُه، ومن قاله وإلى أين قُرئ، وسجلّاً سجلّاً ما قيل ومتى وقع ومتى عرفناه ومن قرأه. ولا يحفظ شيئاً
 * من عنده، ولا يرى قارئُه منه إلا ما يراه في موضعه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Lineage/Lineage.php
 */
final class Lineage
{
    public const MOST = 100;

    public function __construct(private readonly KnowsFigures $figures) {}

    /** null = لا رقمَ بهذا الاسم لهذا القارئ */
    public function of(FigureReference $of, User $reader, int $page = 1, int $size = 25): ?Trace
    {
        if (($figure = $this->figures->told($of, $reader)) === null) return null;

        [$page, $size] = [max(1, $page), max(1, min(self::MOST, $size))];
        ['all' => $all, 'rows' => $rows] = ($figure->facts)($page, $size);

        return new Trace($of, $figure, $this->records($of->company, $rows), $page, max(1, (int) ceil($all / $size)), $all);
    }

    /**
     * حالاتُ شيءٍ واحدٍ، آخرُ ما عُرف أوّلاً. ومن لا يقرأ مجالَه في شركته لا يعرف أنه هناك.
     */
    public function story(Reference $thing, ?User $reader, int $page = 1, int $size = 25): ?Story
    {
        $set = Datasets::get($thing->kind);
        if (($source = $thing->source()) === null) return null;
        [$page, $size] = [max(1, $page), max(1, min(self::MOST, $size))];
        $states = DB::table('fabric_records')->whereIn('company_id', FactScope::companies($set->area, $reader))->where('connect_source_id', $source)->where('dataset', $set->key)->where('key', $thing->key);
        if (($all = (clone $states)->count()) === 0) return null;

        // التي قبل آخرِ الصفحة تلزم ليُعرف ما تغيّر فيها
        $rows = $states->orderByDesc('revision')->offset(($page - 1) * $size)->limit($size + 1)->get(['company_id', 'revision', 'seen_at', 'taken_at', 'is_gone', 'is_ours', 'live_key', 'read_by', 'version', 'mode', 'run', 'body'])->all();
        $told = [];
        foreach (array_slice($rows, 0, $size) as $nth => $row) {
            $before = $rows[$nth + 1] ?? null;
            $told[] = new State((int) $row->revision, self::moment($row->seen_at), self::moment($row->taken_at), (bool) $row->is_ours, (bool) $row->is_gone, $row->live_key !== null, (string) $row->read_by, (int) $row->version, (string) $row->mode, $row->run,
                $row->is_gone ? [] : Differences::between($set, $before === null || $before->is_gone ? null : json_decode($before->body, true), json_decode($row->body, true)));
        }

        return new Story($thing, (string) $rows[0]->company_id, $told, $page, max(1, (int) ceil($all / $size)), $all);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function records(string $company, array $rows): array
    {
        if ($rows === []) return [];

        $of = static fn (string $column): array => array_values(array_unique(array_column($rows, $column)));
        $standing = DB::table('fabric_records')->where('company_id', $company)->whereIn('id', $of('record'))->get(['id', 'seen_at', 'taken_at', 'read_by', 'version', 'mode', 'run'])->keyBy('id');
        $states = [];
        foreach (DB::table('fabric_records')->where('company_id', $company)->whereIn('connect_source_id', $of('source'))->whereIn('dataset', $of('dataset'))->whereIn('key', array_map('strval', $of('key')))
            ->groupBy('connect_source_id', 'dataset', 'key')->selectRaw('connect_source_id, dataset, ' . DB::getQueryGrammar()->wrap('key') . ' as its_key, count(*) as states')->get() as $one) {
            $states["{$one->dataset}|{$one->connect_source_id}|{$one->its_key}"] = (int) $one->states;
        }

        return array_map(static function (array $row) use ($standing, $states): array {
            $its = $standing->get($row['record']);

            return $row + [
                'states' => $states["{$row['dataset']}|{$row['source']}|{$row['key']}"] ?? 0, 'seen_at' => self::moment($its?->seen_at), 'taken_at' => self::moment($its?->taken_at),
                'read_by' => $its?->read_by, 'version' => $its === null ? null : (int) $its->version, 'mode' => $its?->mode, 'run' => $its?->run,
            ];
        }, $rows);
    }

    private static function moment(?string $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::parse($at, 'UTC');
    }
}
