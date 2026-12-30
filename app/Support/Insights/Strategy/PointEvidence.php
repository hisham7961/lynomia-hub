<?php

namespace App\Support\Insights\Strategy;

use App\Models\EvidenceLink;
use App\Models\Strategy\Point;
use App\Models\User;
use App\Support\Insights\Decisions\Evidence;
use Illuminate\Support\Collection;

/**
 * دليلُ بند التحليل بمفتاحه الثابت، فيبقى له في كلِّ نسخة، ويُثبَّت مع ما يُرسل منها. وما لا دليلَ له يمكن فتحُه يُقال «رأي»، وما لا شيءَ
 * يسنده «بلا دليل»؛ ولا يُعدُّ أيُّهما ثابتاً.
 */
final class PointEvidence
{
    public const MODULE = 'strategic_points';

    public static function record(string $key): Point
    {
        return (new Point())->forceFill(['id' => $key]);
    }

    /** مقامُ كلِّ بندٍ الآن ومعرّفاتُ أدلّته، ليُحفظ مع النسخة @param Collection<int, Point> $points @return array<string, array{label: string, proven: bool, because: string, ids: list<string>}> بمفتاح البند */
    public static function pins(Collection $points): array
    {
        $links = self::links($points->pluck('key')->all());
        $strength = Evidence::strengths($links);
        $ids = $links->groupBy('record_id');
        $out = [];
        foreach ($points as $p) {
            $s = $strength[$p->key] ?? Evidence::strength(new Collection(), new Collection());
            $proven = in_array($s['level'], [Evidence::HIGH, Evidence::MEDIUM], true);
            $out[$p->key] = ['label' => $proven ? 'بدليل' : ($s['level'] === Evidence::LOW ? 'رأي' : 'بلا دليل'), 'proven' => $proven, 'because' => $s['because'], 'ids' => array_values(($ids[$p->key] ?? new Collection())->pluck('id')->map('strval')->all())];
        }

        return $out;
    }

    /**
     * البنودُ بمقامها وأدلّتها. المرسلةُ والمعتمدةُ بما ثُبِّت معها، والمسودةُ بما هو الآن
     *
     * @param  Collection<int, Point>  $points
     * @return array<string, array{label: string, proven: bool, because: string, evidence: array{rows: Collection<int, array>, withheld: bool}}> بمفتاح البند
     */
    public static function all(User $u, Collection $points): array
    {
        $at = $points->whereNotNull('pinned')->mapWithKeys(fn (Point $p) => [$p->key => $p->pinned])->all();
        $at += self::pins($points->whereNull('pinned'));
        $ids = array_merge([], ...array_values(array_column($at, 'ids')));
        $links = $ids === [] ? new Collection() : EvidenceLink::whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->get();
        $read = Evidence::readMany($u, $links);
        $none = ['rows' => new Collection(), 'withheld' => false];

        $out = [];
        foreach ($at as $key => $x) $out[$key] = array_diff_key($x, ['ids' => 1]) + ['evidence' => array_intersect_key($read[$key] ?? $none, $none)];

        return $out;
    }

    /** @return array{rows: Collection<int, array>, withheld: bool} ما عليه الآن */
    public static function read(User $u, string $key): array
    {
        return array_intersect_key(Evidence::read($u, self::MODULE, $key), ['rows' => 1, 'withheld' => 1]);
    }

    /** @param list<string> $keys @return Collection<int, EvidenceLink> */
    private static function links(array $keys): Collection
    {
        return $keys === [] ? new Collection() : EvidenceLink::where('module', self::MODULE)->whereIn('record_id', $keys)->whereNull('withdrawn_at')->orderBy('created_at')->orderBy('id')->get();
    }
}
