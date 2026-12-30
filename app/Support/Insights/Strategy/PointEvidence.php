<?php

namespace App\Support\Insights\Strategy;

use App\Models\EvidenceLink;
use App\Models\Strategy\Point;
use App\Models\User;
use App\Support\Insights\Decisions\Evidence;
use Illuminate\Database\Eloquent\Collection as Rows;
use Illuminate\Support\Collection;

/**
 * دليلُ بند التحليل بمفتاحه الثابت، فيبقى له في كلِّ نسخة. وما لا دليلَ له يمكن فتحُه يُقال «رأي»، وما لا شيءَ
 * يسنده «بلا دليل»؛ ولا يُعدُّ أيُّهما ثابتاً.
 */
final class PointEvidence
{
    public const MODULE = 'strategic_points';

    public static function record(string $key): Point
    {
        return (new Point())->forceFill(['id' => $key]);
    }

    /** @param Rows<int, Point> $points @return array<string, array{label: string, proven: bool, because: string}> بمفتاح البند */
    public static function standing(Rows $points): array
    {
        $links = EvidenceLink::where('module', self::MODULE)->whereIn('record_id', $points->pluck('key'))->whereNull('withdrawn_at')->orderBy('created_at')->orderBy('id')->get()->groupBy('record_id');
        $out = [];
        foreach ($points as $p) {
            $s = Evidence::strengthOf($links[$p->key] ?? new Collection());
            $proven = in_array($s['level'], [Evidence::HIGH, Evidence::MEDIUM], true);
            $out[$p->key] = ['label' => $proven ? 'بدليل' : ($s['level'] === Evidence::LOW ? 'رأي' : 'بلا دليل'), 'proven' => $proven, 'because' => $s['because']];
        }

        return $out;
    }

    /** @return array{rows: Collection<int, array>, withheld: bool} */
    public static function read(User $u, string $key): array
    {
        return array_intersect_key(Evidence::read($u, self::MODULE, $key), ['rows' => 1, 'withheld' => 1]);
    }
}
