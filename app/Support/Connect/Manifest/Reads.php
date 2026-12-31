<?php

namespace App\Support\Connect\Manifest;

use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;

/**
 * كيف يُقرأ نوعٌ واحد: ما يُسأل، وكيف تُقلَّب الصفحات، وإلى أيِّ زمن، وأيُّ موضعٍ يدخل أيَّ حقل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/Reads.php
 */
final readonly class Reads
{
    public const HISTORY = 365;

    /**
     * @param  array<string, mixed>  $pages
     * @param  array<string, mixed>  $by
     * @param  array<string, mixed>  $map
     * @param  array<string, list<mixed>|array{not: list<mixed>}>  $keepIf
     * @param  array<string, array<string, mixed>>  $with  التوابع، ولكلٍّ `rows` و`map` و`keep_if`
     * @param  array<string, array{ask: Asked, only_if: ?string, pages: ?array<string, mixed>, size: ?int}>  $then
     * @param  array<string, string>  $gaps
     * @param  array<string, array{ask: Asked, only_if: null, pages: ?array<string, mixed>, size: ?int, on: array<string, string>}>  $beside  ما يقوله سؤالٌ آخرُ عن الصفوف نفسِها
     * @param  list<self>  $parts  أسئلةٌ أخرى تتبع صفوفُها القائمةَ نفسَها
     * @param  bool  $isCut  حقُّ هذا الحساب لا يبلغ كلَّ ما يعود به النوع ({@see self::within()})
     */
    private function __construct(
        public string $dataset,
        public Asked $ask,
        public array $pages,
        public array $by,
        public int $daysBack,
        public ?int $daysAtOnce,
        public int $size,
        public int $everyLeast,
        public int $everyUsual,
        public bool $isWhole,
        public bool $keeps,
        public string $zone,
        public array $map,
        public array $keepIf,
        public array $with,
        public array $then,
        public ?Asked $one,
        public ?string $shape,
        public ?string $report,
        public ?Made $made,
        public array $gaps,
        public string $decimal,
        public string $thousands,
        public array $beside,
        public array $parts,
        public bool $isCut = false,
    ) {}

    /**
     * كم يوماً يعود هذا النوعُ بحقٍّ لا يبلغ كلَّ شيء. مزوّدٌ يجيب بما يسمح به الحقُّ ولا يقول إنّ أقدمَ منه موجود: «مكتمل»
     * عن عشر سنينَ لم يُعطَ منها إلا شهران كذبة. وحقٌّ لا يقول أحدٌ إلى أين يبلغ لا يُظنّ به أكثر.
     *
     * @param  array<string, mixed>  $told  النوعُ كما في البيان
     * @param  list<string>  $rights
     */
    public static function within(array $told, array $rights): ?int
    {
        $without = $told['days']['without'] ?? null;

        return $without === null || in_array($without['right'], $rights, true) ? null : (int) $without['back'];
    }

    /** سؤالٌ لكلِّ شهرٍ في التقويم، لمزوّدٍ يحفظ ملفّاً لكلِّ شهر. */
    public const A_MONTH = 0;

    /** @param  array<string, mixed>  $told */
    public static function read(string $dataset, array $told, ?string $part = null): self
    {
        $of = $part === null ? $dataset : "{$dataset}.{$part}";
        $ask = (array) ($told['ask'] ?? []);
        $then = [];

        foreach ((array) ($told['then'] ?? []) as $name => $one) {
            $then[$name] = ['ask' => Asked::read("{$dataset}.{$name}", (array) $one, (array) $one + ['rows' => '']), 'only_if' => $one['only_if'] ?? null, 'pages' => isset($one['pages']) ? (array) $one['pages'] : null, 'size' => isset($one['size']) ? (int) $one['size'] : null];
        }

        [$beside, $parts] = [[], []];

        foreach ((array) ($told['beside'] ?? []) as $name => $one) {
            $beside[$name] = ['ask' => Asked::read("{$dataset}.{$name}", (array) $one, (array) $one), 'only_if' => null, 'pages' => isset($one['pages']) ? (array) $one['pages'] : null, 'size' => isset($one['size']) ? (int) $one['size'] : null, 'on' => (array) $one['on']];
        }

        // ما لا يقوله الجزءُ عن نفسه هو كما في السؤال الأوّل.
        foreach ((array) ($told['parts'] ?? []) as $name => $one) {
            $parts[] = self::read($dataset, (array) $one + array_diff_key($told, ['parts' => 1, 'keep_if' => 1, 'with' => 1, 'shape' => 1, 'one' => 1, 'then' => 1, 'beside' => 1, 'gaps' => 1]), (string) $name);
        }

        return new self(
            $dataset,
            Asked::read($of, $ask, $told),
            (array) ($told['pages'] ?? ['kind' => 'none']),
            (array) ($told['by'] ?? ['kind' => 'none']),
            (int) ($told['days']['back'] ?? self::HISTORY),
            ($told['days']['at_once'] ?? null) === 'month' ? self::A_MONTH : (isset($told['days']['at_once']) ? (int) $told['days']['at_once'] : (($told['pages']['kind'] ?? null) === 'days' ? 1 : null)),
            (int) ($ask['size'] ?? 100),
            (int) ($told['every_minutes']['least'] ?? 60),
            (int) ($told['every_minutes']['usual'] ?? 1_440),
            (bool) ($told['whole'] ?? false),
            (bool) ($told['keeps'] ?? false),
            (string) ($told['zone'] ?? 'source'),
            (array) ($told['map'] ?? []),
            (array) ($told['keep_if'] ?? []),
            (array) ($told['with'] ?? []),
            $then,
            isset($told['one']) ? Asked::read("{$dataset}.one", (array) $told['one'], (array) $told['one']) : null,
            isset($told['shape']) ? (string) $told['shape'] : null,
            isset($told['report']) ? (string) $told['report']['kind'] : null,
            isset($told['made']) ? Made::read($dataset, (array) $told['made']) : null,
            array_map(strval(...), (array) ($told['gaps'] ?? [])),
            (string) ($ask['table']['decimal'] ?? '.'),
            (string) ($ask['table']['thousands'] ?? ''),
            $beside,
            $parts,
            ($told['days']['is_cut'] ?? false) === true,
        );
    }

    /** منذ متى يخصّ هذا السؤالُ المطلوب: صفوفُه الأقدمُ بهذا الحقل لا يلزم أن تكون في الجواب. null حيث هو وقتُ التغيّر. */
    public function askedOn(): ?string
    {
        return isset($this->by['on']) ? (string) $this->by['on'] : null;
    }

    /**
     * ما هو واحدٌ في كلِّ صفٍّ من قائمة.
     *
     * @param  array<string, mixed>  $map
     * @return array<string, scalar>
     */
    public static function constants(array $map): array
    {
        return array_map(static fn (array $one): mixed => $one['is'], array_filter($map, static fn (mixed $one): bool => is_array($one) && isset($one['is'])));
    }

    public function dataset(): Dataset
    {
        return Datasets::get($this->dataset);
    }

    /** @return list<string> حقولُ النوع التي لا يقول هذا المصدرُ عنها شيئاً */
    public function untold(): array
    {
        return array_values(array_diff(array_keys($this->dataset()->fields), array_keys($this->map), ...array_map(static fn (self $part): array => array_keys($part->map), $this->parts)));
    }
}
