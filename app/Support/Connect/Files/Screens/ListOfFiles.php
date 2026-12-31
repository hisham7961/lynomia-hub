<?php

namespace App\Support\Connect\Files\Screens;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Files\FileSources;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Reach;
use App\Support\Connect\Files\Sentences;
use App\Support\Connect\Files\ShapeDesk;
use App\Support\Connect\Said;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use Carbon\CarbonImmutable;

/**
 * ملفّاتُ شركةٍ كما تُعرض: ما أُحضر منها، وما تخصّه، والجداولُ التي عُرف معناها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Controllers/Api/V1/Enterprise/Files/FileController.php (index, shapes)
 *
 * @phpstan-import-type Row from Brief
 */
final readonly class ListOfFiles
{
    private const PAGE = 25;

    public function __construct(private FileSources $sources, private ShapeDesk $shapes, private Reach $reach) {}

    /** مصدرٌ للملفّات من هذه الشركة، ولو أُنهي: ما جاء منه يبقى ويُقرأ */
    public static function source(string $company, string $id): ?ConnectSource
    {
        return ConnectSource::where('company_id', $company)->whereIn('connect_account_id', ConnectAccount::query()->select('id')->where('origin', ConnectAccount::FILE))->find($id);
    }

    /**
     * @param  ?string  $source  مصدرٌ واحدٌ منها
     * @param  int  $before  ما هو أقدمُ من هذا، و0 للأحدث
     * @return array{files: list<Row>, next: ?int, sources: list<array{id: string, name: string, kind: string, currency: ?string, zone: string, covered_to: ?string, has_files: bool, missing: list<array{from: string, to: string}>}>, shapes: list<array{id: int, name: string, kind: string, version: int, columns: int, by: ?string, at: \Illuminate\Support\Carbon}>}
     */
    public function of(string $company, User $reader, ?string $source = null, int $before = 0): array
    {
        $its = ConnectImport::where('company_id', $company);
        if ($source !== null) $its->where('connect_source_id', $source);
        if ($before > 0) $its->where('id', '<', $before);
        $page = $its->with(['source', 'broughtBy', 'lookedBy', 'takenBy', 'undoneBy'])->orderByDesc('id')->limit(self::PAGE + 1)->get();

        // يُسأل عن كلِّ مجالٍ مرّةً، لا عن كلِّ ملفّ
        $known = [];
        $reads = static function (?string $dataset) use (&$known, $reader, $company): bool {
            $area = $dataset === null ? null : Datasets::get($dataset)->area;

            return $area === null || ($known[$area] ??= FactScope::companies($area, $reader, [$company]) !== []);
        };

        [$hasFiles, $until] = [[], []];
        foreach (ConnectImport::query()->toBase()->where('company_id', $company)->where('state', ConnectImport::TAKEN)->whereNotNull('dataset')->groupBy('connect_source_id', 'dataset')
            ->orderBy('connect_source_id')->orderBy('dataset')->selectRaw('connect_source_id, dataset, max(covers_to) as covers_to')->get() as $one) {
            $hasFiles[(string) $one->connect_source_id] = true;
            // إلى متى وصلت كشوفُ البنك يُقال لمن يرى ما فيها
            if ($one->covers_to !== null && $reads((string) $one->dataset)) $until[(string) $one->connect_source_id] = max($until[(string) $one->connect_source_id] ?? '', substr((string) $one->covers_to, 0, 10));
        }

        // ما بين كشفين ولم يأتِ به ملفّ: أحدثُه أوّلاً، بساعة مصدره
        [$sources, $missing] = [$this->sources->of($company)->keyBy('id'), []];
        foreach ($reads('movements') ? $this->reach->of($company, array_values(array_map(strval(...), $sources->keys()->all())), 'movements') : [] as $id => $its) {
            $day = static fn (CarbonImmutable $at): string => $at->setTimezone($sources[$id]->zone ?? 'UTC')->toDateString();
            $missing[$id] = array_map(static fn (array $one): array => ['from' => $day($one['from']), 'to' => $day($one['to'])], array_reverse($its->holes));
        }

        $shapes = [];
        foreach ($this->shapes->of($company)->load('confirmedBy') as $one) {
            $shapes[] = ['id' => (int) $one->id, 'name' => $one->name, 'kind' => Sentences::kind($one->kind), 'version' => $one->version, 'columns' => count($one->body['headings'] ?? []), 'by' => $one->confirmedBy?->name, 'at' => $one->confirmed_at];
        }

        return [
            'files' => $page->take(self::PAGE)->map(static fn (ConnectImport $one): array => Brief::of($one, $reads($one->dataset)))->values()->all(),
            'next' => $page->count() > self::PAGE ? (int) $page[self::PAGE - 1]->id : null,
            'sources' => $sources->map(static fn (ConnectSource $one): array => [
                'id' => (string) $one->id, 'name' => $one->name, 'kind' => Said::of('kind', $one->kind), 'currency' => $one->currency, 'zone' => $one->zone,
                'covered_to' => $until[(string) $one->id] ?? null, 'has_files' => isset($hasFiles[(string) $one->id]), 'missing' => $missing[(string) $one->id] ?? [],
            ])->values()->all(),
            'shapes' => $shapes,
        ];
    }

    /** @return array<string, array<string, string>> أنواعُ الجداول كما تُختار: ما جُهّز منها أوّلاً */
    public static function kinds(): array
    {
        $groups = ['جداول جاهزة' => [], 'أنواع أخرى' => []];
        foreach (Kinds::all() as $key => $kind) $groups[$kind->isPrepared ? 'جداول جاهزة' : 'أنواع أخرى'][$key] = Sentences::kind($key);

        return $groups;
    }

    /** @return array<string, string> ما قد يكون عنه ملفّ */
    public static function sourceKinds(): array
    {
        return array_combine(FileSources::KINDS, array_map(static fn (string $one): string => Said::of('kind', $one), FileSources::KINDS));
    }
}
