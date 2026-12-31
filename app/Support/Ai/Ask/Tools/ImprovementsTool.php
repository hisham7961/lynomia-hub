<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Insights\Strategy\Worth\Gauge;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\WorthBook;
use App\Support\Money\CurrencyCode;

/** **«ماذا أفادتنا التحسينات؟»** — ما ننتظره وما قيس وما صُدِّق، ثلاثةٌ لا تُجمع */
final class ImprovementsTool extends SectionTool
{
    protected const SECTION = SectionAccess::VALUE;

    protected const ABOUT = 'أثرُ ما نفّذناه من أفكارٍ وتغييراتٍ ومهام: ما كنا ننتظره، وما قيس بعد التنفيذ، وما صدّقه من لم يعمل فيه. **استعملها لكلِّ سؤالٍ عن قيمة التحسينات أو ما تحقّق منها.**';

    protected const NOTE = '`expected` ما ننتظره، و`measured` ما قيس، و`attested` ما صدّقه غيرُ من نفّذ: لا تجمع واحداً إلى آخر، ولا تجمع تحسينين، ولا تقل إن المتوقَّعَ تحقّق. و`null` غيرُ معلوم لا صفر. والمقيسُ فرقٌ بين ما قبل التنفيذ وما بعده، ولا يثبت وحدَه أن التحسينَ سببُه. وموجبُ الرقم تحسّن.';

    private const KINDS = ['expected' => ['المتوقَّع', 'كتبه من علّق التحسينَ قبل التنفيذ'], 'measured' => ['المقيس', 'فرقُ المقياس بين أيامٍ قبل التنفيذ ومثلِها بعده'], 'attested' => ['المصدَّق', 'ما صدّقه من لم يعمل فيه، ولا يزيد على المقيس']];

    /** السؤالُ عمّا أفاد: ما له قيمةٌ قبل ما ينتظر */
    private const FIRST = ['attested', 'moved', 'measured'];

    /** تحسيناتٌ تُذكر أرقامُها مقيسةً */
    private const FIGURES = 10;

    public function key(): string
    {
        return 'hub_improvements';
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        $all = WorthBook::all($u, $c->id);
        $link = route('value.index', ['company' => $c->id]);
        $measured = $rows = $refs = [];
        foreach ($all['counts'] as $stage => $n) $measured[] = self::count('تحسيناتٌ حالُها: ' . Stage::NAMES[$stage], $n, $link, 'من تحسينات الشركة التي يقرأ السائلُ سجلاتِها');
        $sorted = array_merge(...array_values(array_replace(array_intersect_key(array_flip(self::FIRST), $all['groups']), $all['groups'])));
        foreach ($sorted as $at => $i) {
            if ($i['record_url'] !== null) $refs[] = "{$i['module']}:{$i['record_id']}";
            $rows[] = ['improvement' => $i['name'], 'stage' => $i['stage_label'], 'about' => $i['record'] === null ? $i['kind'] : "{$i['kind']}: {$i['record']}", 'gauge' => $i['gauge'], 'expected' => $i['expected'], 'measured' => $i['measured'], 'attested' => $i['attested'],
                'done_on' => $i['done_on'], 'measured_over' => $i['from'] === null ? null : "من {$i['from']} إلى {$i['to']}", 'said' => $i['said'], 'why_no_numbers' => $i['numbers'] ? null : 'مقياسُه لا يظهر لحساب السائل'];
            if ($at >= self::FIGURES) continue;
            $iso = CurrencyCode::iso($i['unit']);
            $unit = $iso !== null ? 'currency' : (in_array(trim((string) $i['unit']), ['%', '٪'], true) ? 'percent' : 'quantity');
            foreach ($i['amounts'] as $kind => $amount) {
                $days = $kind === 'expected' || $i['from'] === null || $i['to'] === null ? null : ['from' => $i['from'], 'to' => $i['to']];
                $measured[] = new MeasuredValue(self::KINDS[$kind][0] . ' من «' . $i['name'] . '»', $amount, $unit, $iso, route('value.show', $i['id']), self::KINDS[$kind][1], $days, $days['to'] ?? null, $kind === 'expected');
            }
        }

        $gauges = array_values(array_unique(array_filter(array_column($sorted, 'gauge_key'))));

        return self::told($u, $c, $rows, $measured, $refs, array_values(array_unique(array_column($sorted, 'module'))), [$rows === [] ? 'لا تحسينَ مسجَّلاً لها فيما يقرؤه السائل.' : null, $all['more'] > 0 ? "ولم يُقرأ {$all['more']} مما انتهى أمرُه." : null], ['gauges' => $gauges]);
    }

    /** والأرقامُ لمن يقرأ مقاييسَها الآن: مقياسٌ حُذف لا يُعرف من كان يقرؤه */
    public function stillVisible(User $u, array $seen): bool
    {
        if (! parent::stillVisible($u, $seen)) return false;
        $keys = array_map('strval', (array) ($seen['gauges'] ?? []));
        $now = $keys === [] ? [] : array_filter(Gauge::seen($u, Gauge::many($keys, (string) ((array) $seen['companies'])[0])));

        return hub_is_owner($u) || array_diff($keys, array_keys($now)) === [];
    }
}
