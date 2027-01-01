<?php

namespace App\Support\Group;

use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\Group\GroupEntry;

/**
 * عضويّاتُ كلِّ شركةٍ في المجموعة. **القيدُ لعضويّةٍ بعينها**: شركةٌ خرجت ثم اشتُريت ثانيةً لا يعود معها قيدُ شرائها الأوّل،
 * ولا ربحُ بضاعةٍ لم يتحقّق قبل خروجها.
 */
final class Spells
{
    /** @var array<string, list<array{from: string, to: ?string}>> بترتيب أيّامها */
    private array $of = [];

    public function __construct(CompanyGroup $g)
    {
        /** @var CompanyGroupMember $m */
        foreach (CompanyGroupMember::query()->where('group_id', $g->id)->whereNull('withdrawn_at')->orderBy('from_day')->orderBy('id')->get() as $m) $this->of[(string) $m->company_id][] = ['from' => $m->from(), 'to' => $m->to()];
    }

    /**
     * شركاتُ القيد التي هي في هذه الفترة بعضويّتها نفسِها يومَ القيد، بترتيبها فيه.
     *
     * @return list<string>
     */
    public function still(GroupEntry $e, string $from, string $to): array
    {
        return array_values(array_filter(Entries::about($e), function (string $c) use ($e, $from, $to) {
            // أوّلُ عضويّةٍ تشترك مع أيّامه. والقائمُ منذ أوّل شهرٍ دخلت في وسطه قيدُ دخولها ذاك
            $its = $this->first($c, $e->from(), $e->to());

            return $its !== null && $its === $this->last($c, $from, $to);
        }));
    }

    private function first(string $c, string $from, ?string $to): ?int
    {
        foreach ($this->of[$c] ?? [] as $n => $x) if (($x['to'] === null || $x['to'] >= $from) && ($to === null || $x['from'] <= $to)) return $n;

        return null;
    }

    private function last(string $c, string $from, string $to): ?int
    {
        $out = null;
        foreach ($this->of[$c] ?? [] as $n => $x) if (($x['to'] === null || $x['to'] >= $from) && $x['from'] <= $to) $out = $n;

        return $out;
    }
}
