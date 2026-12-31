<?php

namespace App\Support\Ai\Ask\Tools;

use App\Http\Middleware\MobileContext;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Collaboration\Inbox;
use App\Support\Platform\Counted;

/**
 * **«ماذا ينتظرني؟»** — «صندوقي» نفسُه (`Inbox`)، مرتّباً بالإلحاح. وبالقراءة نفسِها يُجاب والذكاءُ مطفأ (`WithoutAModel`).
 *
 * يُسمّى من العناصر ما يفتحه صاحبُه ويرى عنوانَه الآن؛ وما سواه يُعدّ بنوعه بلا اسم. والمبالغُ وأسماءُ العملاء
 * في سبب العنصر لا تُنقل: حقولٌ لم تُفحص هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Talk/WithTheirAssistant.php (`waits`)
 */
final class WaitingTool implements AskTool
{
    /** ما يُطلب وحدَه من الصندوق: اسمُه، وأنواعُ عناصره */
    public const WHAT = [
        'tasks' => ['المهام', ['task']],
        'approvals' => ['الموافقات والطلبات', ['approval', 'request', 'leave']],
        'meetings' => ['الاجتماعات', ['meeting']],
    ];

    /** وإلى متى: آخرُ حاويةٍ من حاويات الصندوق */
    public const WHEN = ['overdue' => 0, 'today' => 1, 'week' => 2];

    /** مصدرُ كلِّ نوعٍ في الصندوق، لمن قُصر سؤالُه عليه */
    private const SOURCE = ['task' => 'tasks', 'approval' => 'approvals', 'request' => 'requests', 'leave' => 'leaves', 'meeting' => 'meetings'];

    /** حقلُ الموعد لكلِّ نوعٍ له موعد */
    public const DUE = ['approval' => ['approvals', 'due'], 'policy' => ['policies', 'effDate'], 'request' => ['requests', 'needBy'], 'leave' => ['leaves', 'from'], 'task' => ['tasks', 'due'],
        'decision' => ['decisions', 'due'], 'meeting' => ['meetings', 'dt'], 'obligation' => ['obligations', 'due'], 'compliance' => ['compliance', 'due']];

    /** بعد حاويات الصندوق: ما حُجب حقلُ موعده عن دور صاحبه */
    public const HIDDEN = 5;

    private const MEANS = ['فات موعدُه أو طال انتظارُه', 'موعدُه اليوم، أو إقرارٌ معلّق', 'موعدُه خلال سبعة أيام', 'موعدُه بعد سبعة أيام', 'لا موعدَ له', 'حقلُ الموعد محجوبٌ عن دوره'];

    public function key(): string
    {
        return 'hub_waiting';
    }

    public function modules(): array
    {
        return [];
    }

    public function schema(User $u, array $catalog): array
    {
        return ['description' => 'ما ينتظر **صاحبَ الجلسة نفسَه** الآن من «صندوقه»: موافقاتٌ ينتظرها قرارُه، ومهامُّه المفتوحة، وإقراراتٌ واجتماعاتٌ والتزامات، مرتّبةً بالإلحاح. استعملها لكلِّ سؤالٍ عمّا عليه هو أو ينتظره، لا عن غيره.',
            'properties' => ['what' => ['type' => 'string', 'enum' => array_keys(self::WHAT), 'description' => 'نوعٌ واحد؛ وبلا نوعٍ يعود الصندوقُ كلُّه'],
                'when' => ['type' => 'string', 'enum' => array_keys(self::WHEN), 'description' => 'overdue المتأخّرُ وحدَه · today معه ما موعدُه اليوم · week معهما ما خلال سبعة أيام']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        return self::told(self::of($u, $args));
    }

    public static function state(int $bucket): string
    {
        return $bucket === self::HIDDEN ? 'موعدُه محجوبٌ عن دورك' : Inbox::BUCKETS[$bucket]['label'];
    }

    /** @param array{items: list<array<string, mixed>>, by: array<int, int>, refs: list<string>, later: int, undated: int, outside: int, failed: list<string>, full: array<string, int>} $w */
    public static function told(array $w): AskToolResult
    {
        $rows = array_map(fn (array $i) => array_filter(['what' => $i['label'], 'title' => $i['title'], 'state' => self::state($i['bucket']), 'due' => $i['due'], 'days_left' => $i['days'],
            'module' => $i['module'], 'id' => $i['id']], fn ($v) => $v !== null), array_slice($w['items'], 0, AskPolicy::MAX_ROWS_PER_TOOL));
        $measured = [new MeasuredValue('ما ينتظرني', (string) count($w['items']), 'count', null, route('portal.me'), 'من «صندوقي»: موافقاتٌ ومهامُّ وإقراراتٌ واجتماعاتٌ والتزاماتٌ تنتظر صاحبَها', null, null)];
        foreach ($w['by'] as $bucket => $n) {
            $measured[] = new MeasuredValue('ينتظرني: ' . ($bucket === self::HIDDEN ? 'موعدُه محجوب' : self::state($bucket)), (string) $n, 'count', null, route('portal.me'), 'من «صندوقي»: ' . self::MEANS[$bucket], null, null);
        }
        $more = count($w['items']) - count($rows);
        $note = implode(' ', array_filter([$w['items'] === [] ? 'لا شيءَ من المطلوب في صندوقه الآن.' : null, $w['later'] > 0 ? "وفي صندوقه {$w['later']} ممّا لم يُطلب (بعد هذا الموعد أو بلا موعد): اذكر ذلك." : null,
            $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, ...self::gaps($w), 'وما جاء بلا `title` لا يُسمّى له: قل نوعَه وحدَه.']));

        return AskToolResult::ok($rows, $measured, $w['refs'], $note, $more > 0 || $w['failed'] !== [] || $w['full'] !== []);
    }

    /** سجلّاتُها يُعاد فحصُها واحداً واحداً (`refs`)؛ وما عُدّ بلا اسمٍ لا يكشف شيئاً */
    public function stillVisible(User $u, array $seen): bool
    {
        return true;
    }

    /**
     * الصندوقُ كما طُلب، بعناوينَ يراها صاحبُه الآن.
     *
     * @param  array{what?: string, when?: string}  $args
     * @return array{items: list<array{kind: string, label: string, title: ?string, due: ?string, days: ?int, bucket: int, module: ?string, id: ?string, url: string}>, by: array<int, int>, refs: list<string>, later: int, undated: int, outside: int, failed: list<string>, full: array<string, int>}
     */
    public static function of(User $u, array $args): array
    {
        $kinds = self::WHAT[$args['what'] ?? ''][1] ?? null;
        $until = self::WHEN[$args['when'] ?? ''] ?? null;
        $box = Inbox::read($u);
        $hit = $kinds === null ? $box['items'] : array_values(array_filter($box['items'], fn (array $i) => in_array($i['kind'], $kinds, true)));
        $hit = self::undated($u, $hit);
        $all = count($hit);
        $undated = $until === null ? 0 : count(array_filter($hit, fn (array $i) => $i['bucket'] === self::HIDDEN));
        if ($until !== null) $hit = array_values(array_filter($hit, fn (array $i) => $i['bucket'] <= $until));

        $ids = $titles = [];
        foreach ($hit as $i) if ($t = Inbox::target($i['url'])) $ids[$t['module']][] = $t['id'];
        $catalog = $ids === [] ? [] : AskTools::catalog($u);
        foreach ($ids as $module => $list) $titles[$module] = isset($catalog[$module]) ? AskTools::titles($u, $module, $list) : [];

        $items = $refs = [];
        // عدسةُ الجوال تضيّق ما يُعرض: ما خرج منها يُعدّ ويُقال، ولا يُسرد بلا اسم
        $lens = MobileContext::company(request()) !== null || MobileContext::client(request()) !== null;
        $outside = 0;
        foreach ($hit as $i) {
            $t = Inbox::target($i['url']);
            $title = $t === null ? null : ($titles[$t['module']][$t['id']] ?? null);
            if ($lens && $t !== null && $title === null) {
                $outside++;
                continue;
            }
            if ($title !== null) $refs[] = $t['module'] . ':' . $t['id'];
            $items[] = ['kind' => (string) $i['kind'], 'label' => (string) $i['label'], 'title' => $title, 'due' => $i['due'] === null ? null : (string) $i['due'], 'days' => $i['days'], 'bucket' => (int) $i['bucket'],
                'module' => $t['module'] ?? self::DUE[$i['kind']][0] ?? null, 'id' => $title === null ? null : $t['id'],
                // ما له سجلٌّ ولا يفتحه الآن يُحال إلى الصندوق لا إلى بابٍ مغلق
                'url' => $t !== null && $title === null ? route('portal.me') : (string) $i['url']];
        }
        $asked = fn (string $source) => $kinds === null || in_array($source, array_intersect_key(self::SOURCE, array_flip($kinds)), true);
        $by = array_count_values(array_column($items, 'bucket'));
        ksort($by);
        $full = [];
        foreach ($box['full'] as $source => $read) if ($asked($source)) $full[Inbox::SOURCES[$source][0]] = $read;

        return ['items' => $items, 'by' => $by, 'refs' => array_values(array_unique($refs)), 'later' => $all - count($hit) - $undated, 'undated' => $undated, 'outside' => $outside,
            'failed' => array_map(fn (string $s) => Inbox::SOURCES[$s][0], array_values(array_filter($box['failed'], $asked))), 'full' => $full];
    }

    /**
     * حقلُ الموعد المحجوبُ عن دوره لا يصله: يُعدّ العنصرُ ويُقال إن موعدَه محجوب، بلا حاويةٍ ولا موضعٍ في القائمة يدلّان عليه.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function undated(User $u, array $items): array
    {
        $hidden = array_filter(self::DUE, fn (array $f) => hub_field_mode($u, ...$f) === 'hide');
        $blind = array_map(fn (array $i) => ['due' => null, 'days' => null, 'bucket' => self::HIDDEN] + $i, array_values(array_filter($items, fn (array $i) => isset($hidden[$i['kind']]))));
        usort($blind, fn (array $a, array $b) => [$a['label'], $a['url']] <=> [$b['label'], $b['url']]);

        return [...array_values(array_filter($items, fn (array $i) => ! isset($hidden[$i['kind']]))), ...$blind];
    }

    /**
     * ما لم يُقرأ أو لم يُسرد، بأسمائه
     *
     * @param  array{undated: int, outside: int, failed: list<string>, full: array<string, int>, ...}  $w
     * @return list<string>
     */
    public static function gaps(array $w): array
    {
        return array_values(array_filter([
            $w['failed'] === [] ? null : 'وتعذّرت الآن قراءةُ: ' . implode('، ', $w['failed']) . '.',
            $w['full'] === [] ? null : 'و' . implode('، و', array_map(fn (string $s, int $n) => "قُرئ من {$s} {$n} وقد يكون غيرُها", array_keys($w['full']), $w['full'])) . '.',
            $w['undated'] === 0 ? null : 'وما حُجب عن دورك موعدُه: ' . Counted::of($w['undated'], 'matter') . '.',
            $w['outside'] === 0 ? null : 'وغيرُه ' . Counted::of($w['outside'], 'matter') . ' خارجَ الشركة أو العميل المختار.',
        ]));
    }
}
