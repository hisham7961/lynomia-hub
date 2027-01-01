<?php

namespace App\Support\Connect\Shown;

use App\Models\User;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Manifest\Reads;
use App\Support\Connect\Registry\Connector;
use App\Support\Connect\Registry\Connectors;
use App\Support\Connect\Runs\Rhythm;
use App\Support\Connect\Said;
use App\Support\Fabric\Datasets\Words;
use App\Support\Platform\Counted;

/**
 * دليلُ المزوّدين: ما يقوله كلٌّ منهم، وما يطلبه ليُربط، وإلى أين ثبت موصلُه وبماذا. والدرجةُ محسوبةٌ ولا يكتبها أحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Resources/Enterprise/ConnectorResource.php
 */
final readonly class Catalogue
{
    public function __construct(private Connectors $connectors) {}

    /** @return array<string, list<array<string, mixed>>> بالمجال، وما يُربط في كلٍّ أوّلاً */
    public function of(User $reader): array
    {
        $areas = array_fill_keys(ManifestCheck::AREAS, []);
        foreach ($this->connectors->all(Keepers::readers($reader)) as $one) $areas[$one->area][] = self::short($one);

        return array_filter(array_map(static function (array $its): array {
            usort($its, static fn (array $one, array $other): int => [! $one['can_be_connected'], $one['name']] <=> [! $other['can_be_connected'], $other['name']]);

            return $its;
        }, $areas));
    }

    /** @return array<string, mixed>|null كلُّ ما يحتاجه من سيربطه، أو null لمن لا يُعرف */
    public function one(string $key, User $reader): ?array
    {
        $one = $this->connectors->all(Keepers::readers($reader))[$key] ?? null;
        if ($one === null) return null;
        $manifest = $one->manifest;

        return self::short($one) + ($manifest === null ? ['connect' => null] : [
            'connect' => self::connect($manifest), 'version' => $manifest->version, 'evidence' => $one->evidence, 'gaps' => array_values((array) ($manifest->told['gaps']['ar'] ?? [])), 'a_day' => $manifest->limits['a_day'] ?? null,
            'costs' => $manifest->costs(), 'documents' => self::documents((array) ($manifest->told['api']['documents'] ?? [])), 'read_on' => $manifest->told['api']['read_on'] ?? null,
        ]);
    }

    /** @param array<array-key, mixed> $told @return list<array{name: string, at: string}> */
    private static function documents(array $told): array
    {
        $out = [];
        foreach ($told as $of => $at) if (is_string($at) && str_starts_with($at, 'https://')) $out[] = ['name' => Said::of('documents', (string) $of), 'at' => $at];

        return $out;
    }

    /** @return array<string, list<string>> أسماءُ الحقول التي لا يقولها المزوّد، باسم نوعها. تبقى مجهولةً ولا تُحسب صفراً */
    public static function untold(Manifest $manifest): array
    {
        $told = [];
        foreach ($manifest->datasets as $reads) $told[Words::dataset($reads->dataset)] = array_map(Words::field(...), $reads->untold());

        return array_filter($told);
    }

    /** @return array<string, mixed> */
    private static function short(Connector $one): array
    {
        return [
            'key' => $one->key, 'name' => $one->names['ar'], 'name_en' => $one->names['en'], 'area' => $one->area, 'area_said' => Said::of('area', $one->area), 'state' => $one->state, 'said' => Said::of('proof', $one->state), 'tone' => Tone::ofProof($one->state),
            'why' => $one->why['ar'] ?? null, 'can_be_connected' => $one->manifest !== null && $one->manifest->whyRetired() === null,
            'by_file' => array_map(Words::dataset(...), $one->byFile), 'datasets' => $one->manifest === null ? [] : array_values(array_map(self::dataset(...), $one->manifest->datasets)),
        ];
    }

    /** @return array<string, mixed> */
    private static function dataset(Reads $reads): array
    {
        return [
            'key' => $reads->dataset, 'name' => Words::dataset($reads->dataset), 'new_by' => Said::of('new_by', (string) ($reads->by['kind'] ?? 'none')), 'goes_back' => Rhythm::goesByTime($reads) && $reads->daysBack ? self::far($reads->daysBack) : 'ما عنده الآن',
            'every' => Rhythm::told($reads->everyUsual), 'untold' => array_map(Words::field(...), $reads->untold()),
        ];
    }

    /** كم يعود إلى الوراء: بالسنين حيث هي سنون كاملة */
    private static function far(int $days): string
    {
        return $days % 365 === 0 ? Counted::of(intdiv($days, 365), 'year') : Counted::of($days, 'day');
    }

    /** @return array<string, mixed> ما يُكتب ليُربط، ومن أين يأتي، وإلى أين يبلغ الحقُّ المطلوب */
    public static function connect(Manifest $manifest): array
    {
        $auth = $manifest->auth;
        $typed = static fn (array $one): array => ['key' => $one['key'], 'name' => $one['names']['ar'], 'says' => $one['says']['ar'] ?? null, 'is_optional' => (bool) ($one['optional'] ?? false)];

        return [
            'settings' => array_values(array_map(static fn (array $one): array => [...$typed($one), 'example' => $one['example'] ?? null, 'one_of' => $one['one_of'] ?? null, 'is' => $one['is'] ?? null], $manifest->settings)),
            // وما تعطيه صفحةُ المزوّد بعد الموافقة يأتي وحدَه ولا يُكتب
            'secrets' => array_values(array_map(static fn (array $one): array => [...$typed($one), 'by_itself' => isset($auth['consent']['gives'][$one['key']])], (array) ($auth['secrets'] ?? []))),
            // يُكتب عند المزوّد قبل أن تعود صفحتُه إلى هنا
            'way_back' => isset($auth['consent']) ? AccountDesk::wayBack() : null,
            'reads' => array_values((array) ($auth['reads'] ?? [])), 'wide' => $auth['wide']['ar'] ?? null, 'how' => $auth['how']['ar'] ?? null,
            // من دونه لا يقول أحدٌ من هنا إلى أين يبلغ الحقّ
            'reach_can_be_told' => isset($auth['granted']) || isset($auth['gives']['scopes']),
        ];
    }
}
