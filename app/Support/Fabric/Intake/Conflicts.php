<?php

namespace App\Support\Fabric\Intake;

use App\Models\User;
use App\Support\Fabric\Contracts\Contradiction;
use App\Support\Fabric\Contracts\NotesAConflict;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\FactScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** يكتب أنّ مصدراً ناقض نفسَه، ويقوله في صفحة السجلّ: ما اختلف باسمه، والقيمتان في حالتيه بحقِّ من يقرأ */
final class Conflicts implements NotesAConflict
{
    private const TABLE = 'fabric_conflicts';

    private bool $isThere = false;

    public function note(Contradiction $contradiction): void
    {
        // كودُ هذا الإصدار يعمل دقائقَ قبل هجرته: تدخل الحقيقةُ كما كانت تدخل
        if (! $this->isThere && ! ($this->isThere = Schema::hasTable(self::TABLE))) return;
        DB::table(self::TABLE)->insertOrIgnore([
            'company_id' => $contradiction->company, 'connect_source_id' => $contradiction->source, 'dataset' => $contradiction->dataset, 'key' => $contradiction->key, 'at' => $contradiction->at->utc()->format(Reads::MOMENT),
            'earlier_record' => $contradiction->earlierRecord, 'later_record' => $contradiction->laterRecord, 'fields' => Tables::json($contradiction->fields), 'noted_at' => CarbonImmutable::now('UTC')->format(Reads::MOMENT),
        ]);
    }

    /**
     * ما قيل عن هذا السجلّ مرّتين للحظةٍ واحدة، الأحدثُ أوّلاً.
     *
     * @return list<array{at: CarbonImmutable, fields: list<string>}>
     */
    public static function about(string $company, string $source, string $dataset, string $key): array
    {
        if (! Schema::hasTable(self::TABLE)) return [];
        $rows = DB::table(self::TABLE)->where('company_id', $company)->where('connect_source_id', $source)->where('dataset', $dataset)->where('key', $key)->orderByDesc('id')->limit(20)->get(['at', 'fields']);

        return array_values($rows->map(static fn (object $row): array => [
            'at' => CarbonImmutable::parse((string) $row->at, 'UTC'), 'fields' => array_map(static fn (string $field): string => self::label($field), array_values((array) json_decode((string) $row->fields, true))),
        ])->all());
    }

    /**
     * كم مرّةً ناقض مصدرٌ نفسَه في هذه الشركة، وآخرُها. من الأنواع التي يقرؤها هذا الحسابُ وحدَها.
     *
     * @return array{all: int, last: list<array{dataset: string, dataset_label: string, source: string, key: string, at: CarbonImmutable}>}
     */
    public static function in(string $company, User $reader, int $most = 5): array
    {
        $sets = array_keys(array_filter(Datasets::all(), static fn ($set): bool => FactScope::companies($set->area, $reader, [$company]) !== []));
        if ($sets === [] || ! Schema::hasTable(self::TABLE)) return ['all' => 0, 'last' => []];
        $its = DB::table(self::TABLE)->where('company_id', $company)->whereIn('dataset', $sets);

        return ['all' => (clone $its)->count(), 'last' => array_values($its->orderByDesc('id')->limit($most)->get(['connect_source_id', 'dataset', 'key', 'at'])->map(static fn (object $row): array => [
            'dataset' => (string) $row->dataset, 'dataset_label' => Words::dataset((string) $row->dataset), 'source' => (string) $row->connect_source_id, 'key' => (string) $row->key, 'at' => CarbonImmutable::parse((string) $row->at, 'UTC'),
        ])->all())];
    }

    private static function label(string $field): string
    {
        // تابعٌ كسطور الطلب نوعٌ لا حقل
        return array_filter(Datasets::all(), static fn ($set): bool => isset($set->children[$field])) !== [] ? Words::dataset($field) : Words::field($field);
    }

    /** سجلٌّ ذهب بحالاته كلِّها @param list<string> $keys */
    public static function dropOf(string $company, string $source, string $dataset, array $keys): void
    {
        if ($keys !== [] && Schema::hasTable(self::TABLE)) DB::table(self::TABLE)->where('company_id', $company)->where('connect_source_id', $source)->where('dataset', $dataset)->whereIn('key', $keys)->delete();
    }

    /** ما زالت حالتُه يزول معها @param list<int> $records */
    public static function drop(string $company, array $records): void
    {
        if ($records === [] || ! Schema::hasTable(self::TABLE)) return;
        DB::table(self::TABLE)->where('company_id', $company)->where(static fn ($w) => $w->whereIn('earlier_record', $records)->orWhereIn('later_record', $records))->delete();
    }
}
