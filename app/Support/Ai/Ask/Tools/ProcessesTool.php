<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Strategy\Flow\FlowBook;
use App\Support\Insights\Strategy\Flow\Stages;
use App\Support\Insights\Strategy\Flow\Stays;
use App\Support\Insights\Strategy\SectionAccess;

/** **«أين يقف العمل؟»** — مراحلُ العمليات من أوقات سجلاتها، كما في صفحتها. بلا سببٍ ولا أسماءِ أشخاص */
final class ProcessesTool extends SectionTool
{
    protected const SECTION = SectionAccess::VALUE;

    protected const ABOUT = 'كم يقف العملُ في كلِّ مرحلةٍ من تذاكر العملاء والطلبات والمشتريات والموافقات والمهام: ما يقف الآن ومنذ متى، وما جاوز مهلتَه، والوسيطُ في ثلاثة أشهر. **استعملها لسؤال «أين يتأخر العمل؟» وعن طول الدورات.**';

    protected const NOTE = '`usual` نصفُ ما خرج من المرحلة بقي فيها هذا أو أكثر، من `left` سجلاً؛ و`null` تعني أنه أقلُّ من أن يُقال عنه شيء. و`late` لما له مهلةٌ كتبها إنسانٌ وحدَه: ما لا مهلةَ له لا يُقال إنه متأخر. المددُ أيامُ تقويمٍ فيها العطل. لا يعرف هذا الحسابُ لماذا يقف العمل: لا تذكر سبباً. ولا تسمِّ أشخاصاً ولا ترتّبهم.';

    /** المدةُ التي تفتح بها الصفحة */
    private const DAYS = 90;

    public function key(): string
    {
        return 'hub_processes';
    }

    protected function args(): array
    {
        $all = array_keys(Stages::ALL);

        return ['process' => ['type' => 'string', 'enum' => $all, 'description' => implode(' · ', array_map(fn (string $m) => "{$m}: " . Stages::name($m), $all)) . '؛ وبلا اختيارٍ تعود كلُّها']];
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        $open = FlowBook::open($u, $c->id);
        $ask = (string) ($args['process'] ?? '');
        if ($ask !== '' && ! in_array($ask, $open, true)) return AskToolResult::unavailable('السائلُ لا يقرأ سجلاتِ «' . Stages::name($ask) . '» أو حالَها');
        if ($open === []) return AskToolResult::unavailable('السائلُ لا يقرأ التذاكرَ ولا الطلباتِ ولا المشترياتِ ولا الموافقاتِ ولا المهام');

        $all = $ask === '' ? FlowBook::all($u, $c->id, self::DAYS) : [FlowBook::one($u, $c->id, $ask, self::DAYS)];
        $rows = $measured = $say = [];
        foreach ($all as $p) {
            $link = route('processes.show', [$p['module'], 'company' => $c->id]);
            $measured[] = self::count("{$p['name']}: يقف الآن", $p['standing'], $link, 'ما لم ينتهِ، في كلِّ مراحلها');
            $measured[] = self::count("{$p['name']}: جاوز مهلتَه", $p['late'], $link, 'مما له مهلةٌ متفقٌ عليها');
            if ($p['whole']['median'] !== null) $measured[] = self::span("{$p['name']}: من أولها إلى آخرها", $p['whole']['median'], $link, "وسيطُ {$p['whole']['count']} انتهت في المدة");
            foreach ($p['stages'] as $s) {
                if ($s['standing'] === 0 && $s['count'] === 0 && $s['limit'] === null) continue;
                $rows[] = ['process' => $p['name'], 'stage' => $s['name'], 'standing' => $s['standing'], 'oldest' => $s['oldest'] === null ? null : Stays::said($s['oldest']), 'limit_days' => $s['limit'], 'late' => $s['limit'] === null ? null : $s['late'],
                    'left' => $s['count'], 'usual' => $s['median'] === null ? null : Stays::said($s['median']), 'usual_before' => $s['was'] === null ? null : Stays::said($s['was']), 'share_of_time' => $s['share'] === null ? null : "{$s['share']}٪", 'waiting_for_others' => $s['others']];
            }
            $say[] = $p['unmeasured'] === [] ? null : "{$p['name']}: " . implode(' ', $p['unmeasured']);
        }
        $period = 'المدةُ ' . FlowBook::DAYS[self::DAYS] . '، و`usual_before` لما قبلها بمثلها.';

        return self::told($u, $c, $rows, $measured, [], array_column($all, 'module'), [$rows === [] ? 'لا عملَ يقف ولا عملَ تحرّك فيما يقرؤه السائل.' : $period, ...$say]);
    }

    /** المدةُ بالوحدة التي تُقال بها في الصفحة: ساعاتٌ دون يومين، ثم أيام */
    private static function span(string $label, int $seconds, string $link, string $means): MeasuredValue
    {
        [$n, $unit] = $seconds < 172800 ? [intdiv($seconds + 1800, 3600), 'hours'] : [intdiv($seconds + 43200, 86400), 'days'];

        return new MeasuredValue($label, (string) $n, $unit, null, $link, $means, ['from' => today()->subDays(self::DAYS)->toDateString(), 'to' => today()->toDateString()], null);
    }
}
