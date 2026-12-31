<?php

namespace App\Support\Fabric\Figures;

use App\Models\User;
use App\Support\Connect\Said;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\Identity\Desk;
use App\Support\Fabric\Identity\Transfers;
use App\Support\Fabric\Intake\Conflicts;
use App\Support\Fabric\Lineage\Lineage;
use App\Support\Fabric\Lineage\State;
use App\Support\Fabric\Reconcile\CaseDesk;
use App\Support\Fabric\Reconcile\OneSale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * سجلٌّ واحدٌ كما قاله مصدرُه: كيف كان في كلِّ وقت، ومن قرأه ومتى. وللطلب معه بيعُه كاملاً، ولما له حالةُ مطابقةٍ حالاتُه.
 * للويب والجوال سواءً.
 */
final class OneRecord
{
    public const PAGE = 25;

    /** عمودُ الرقم الذي يعرفه الناس، حيث يختلف عن مفتاح المصدر */
    private const NUMBERS = ['orders' => 'number', 'payouts' => 'reference', 'movements' => 'reference'];

    /** ما يُربط بغيره: نوعُ الشيء، وما قبل مفتاحه */
    private const THINGS = ['orders' => ['order', ''], 'payouts' => ['transfer', Transfers::PAYOUT], 'movements' => ['transfer', Transfers::MOVEMENT]];

    /** ما تُقال عنه حالاتُ مطابقة */
    private const JUDGED = ['orders', 'payouts', 'movements'];

    public function __construct(private readonly Lineage $lineage, private readonly OneSale $sale, private readonly CaseDesk $cases) {}

    /**
     * null = لا سجلَّ بهذا المفتاح لهذا القارئ.
     *
     * @return ?array{company: string, source: string, source_name: string, dataset: string, dataset_label: string, key: string, number: string, asked: int, asked_kind: ?string, sale: ?array<string, mixed>, cases: list<array<string, mixed>>, conflicts: list<array{at: CarbonImmutable, fields: list<string>}>, states: list<array<string, mixed>>, page: int, pages: int, all: int}
     */
    public function of(User $reader, string $dataset, string $source, string $key, int $page = 1, int $size = self::PAGE): ?array
    {
        if (! isset(Datasets::all()[$dataset]) || ! Str::isUuid($source) || $key === '') return null;
        $its = Reference::toSource($source = strtolower($source), $dataset, $key);
        if (($story = $this->lineage->story($its, $reader, $page, $size)) === null) return null;
        $company = $story->company;
        [$kind, $before] = self::THINGS[$dataset] ?? [null, ''];
        $number = isset(self::NUMBERS[$dataset]) ? DB::table("fabric_{$dataset}")->where('company_id', $company)->where('connect_source_id', $source)->where('key', $key)->value(self::NUMBERS[$dataset]) : null;

        return [
            'company' => $company, 'source' => $source, 'source_name' => (string) (DB::table('connect_sources')->where('id', $source)->value('name') ?? 'مصدر محذوف'), 'dataset' => $dataset, 'dataset_label' => Words::dataset($dataset), 'key' => $key,
            'number' => (string) ($number ?? $key), 'asked' => $kind === null ? 0 : Desk::asksAbout($reader, $company, $kind, "source:{$source}|{$before}{$key}"), 'asked_kind' => $kind, 'sale' => $dataset === 'orders' ? $this->sale->of($company, $its, $reader) : null, 'cases' => in_array($dataset, self::JUDGED, true) ? $this->cases->about($reader, $company, $dataset, $source, $key) : [],
            'conflicts' => Conflicts::about($company, $source, $dataset, $key),
            'states' => array_map(static fn (State $one): array => ['revision' => $one->revision, 'seen_at' => $one->seenAt, 'taken_at' => $one->takenAt, 'is_ours' => $one->isOurs, 'is_gone' => $one->isGone, 'holds' => $one->holds,
                'read_by' => $one->readBy, 'version' => $one->version, 'mode' => $one->mode, 'mode_label' => Said::of('mode', $one->mode), 'run' => $one->run, 'differences' => $one->differences], $story->states),
            'page' => $story->page, 'pages' => $story->pages, 'all' => $story->all,
        ];
    }
}
