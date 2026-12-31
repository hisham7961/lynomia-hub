<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Changes\ChangeScreen;
use App\Support\Insights\Changes\PlanDrift;
use App\Support\Money\CurrencyCode;

/** **«ما الذي تغيّر ولم ننتبه له؟»** — ملاحظاتُ «ما تغيّر» كما تُحسب الآن، برقمها وفترتها ومصدرها. لا تقول السببَ ولا تقترح قراراً */
final class CompanyChangesTool implements AskTool
{
    public function key(): string
    {
        return 'hub_company_changes';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (ChangeScreen::companies($u) === []) return null;
        $all = array_map(fn (array $d) => $d['title'], ChangeCatalogue::ALL);

        return ['description' => 'ما تغيّر في أرقام الشركة ولم ينتبه له أحد: هامشٌ نزل، ومصروفٌ غيرُ معتاد، ودفعةٌ كبيرةٌ وصلت، ونصيبُ عميلٍ أو صنفٍ أو مورّدٍ كبير، وسعرُ شراءٍ ارتفع، وخطةٌ أو موازنةٌ دون المكتوب. **استعملها لأسئلة «ما الجديد في الأرقام» و«على من نعتمد» و«ما الذي ارتفع سعرُه»**.',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
                'about' => ['type' => 'string', 'enum' => array_keys($all), 'description' => implode(' · ', array_map(fn ($k, $n) => "{$k}: {$n}", array_keys($all), $all))]]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(array_map('strval', array_keys(ChangeScreen::companies($u))), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $about = isset($args['about']) ? (string) $args['about'] : null;
        $mine = ChangeCatalogue::readable($u, $c->id);
        if ($about !== null && ! in_array($about, $mine, true)) return AskToolResult::unavailable('مصدرُ هذا الرقم محجوبٌ عن هذا القارئ');

        $s = ChangeScreen::read($u, $c->id);
        $rows = $measured = $quiet = $unread = [];
        foreach ($s['groups'] as $g) foreach ($g['items'] as $i) {
            if ($about !== null && $i['what'] !== $about) continue;
            if (in_array($i['state'], ['unknown', 'idle'], true)) $unread[] = "{$i['title']} ({$i['reason']})";
            elseif ($i['changes'] === []) $quiet[] = $i['title'];
            foreach ($i['changes'] as $x) {
                $rows[] = ['about' => $i['title'], 'what' => $x['title'], 'more' => $x['body'], 'source' => $x['source'], 'from' => $x['period']['from'], 'to' => $x['period']['to'], 'certain' => $i['judged'], 'in_hub' => $x['link']];
                foreach ($x['facts'] as $f) if (($m = self::measured($i['title'] . ' — ' . $f['label'], $f, $x['link'], $x['source'], $x['period'])) !== null) $measured[] = $m;
            }
        }
        if ($about === null) foreach ($s['plan'] as $p) {
            $rows[] = ['about' => 'الخطة والموازنة', 'what' => $p['title'], 'more' => $p['body'], 'source' => $p['source'], 'in_hub' => $p['open']];
            foreach ($p['facts'] as $f) if (($m = self::measured($p['title'] . ' — ' . $f['label'], $f, $p['open'], $p['source'], null)) !== null) $measured[] = $m;
        }

        return AskToolResult::ok($rows, $measured, [], implode(' ', array_filter(["الشركة: {$c->name}.", $quiet === [] ? null : 'نُظر فيه ولا شيءَ يُلاحظ: ' . implode('، ', $quiet) . '.', $unread === [] ? null : 'لم يُعرف: ' . implode('، ', $unread) . '.',
            $s['hidden'] === [] || $about !== null ? null : 'محجوبٌ عن هذا القارئ: ' . implode('، ', $s['hidden']) . '.', 'لا تقل لماذا تغيّر الرقم: القائمةُ تقول ما تغيّر لا سببَه. وما `certain` فيه false مصدرُه لم يكتمل.'])),
            false, ['companies' => [$c->id], 'about' => array_values(array_unique($about === null ? $mine : [$about])), 'plan' => $about === null ? array_values(array_unique(array_merge([], ...array_column($s['plan'], 'needs')))) : []]);
    }

    /** الشركاتُ نفسُها، وكلُّ كاشفٍ في الجواب ما زال مصدرُه يُقرأ له */
    public function stillVisible(User $u, array $seen): bool
    {
        $id = (string) (((array) ($seen['companies'] ?? []))[0] ?? '');
        if ($id === '' || ! isset(ChangeScreen::companies($u, $id)[$id]) || array_diff(array_map('strval', (array) ($seen['about'] ?? [])), ChangeCatalogue::readable($u, $id)) !== []) return false;

        return PlanDrift::still($u, $id, array_map('strval', (array) ($seen['plan'] ?? [])));
    }

    /** @param array{label: string, type: string, value: ?string, currency?: ?string} $f @param array{from: string, to: string}|null $period */
    private static function measured(string $label, array $f, string $source, string $means, ?array $period): ?MeasuredValue
    {
        if ($f['value'] === null) return null;

        return match (true) {
            $f['type'] === 'money' && CurrencyCode::iso((string) ($f['currency'] ?? '')) !== null => new MeasuredValue($label, $f['value'], 'currency', (string) $f['currency'], $source, $means, $period, null),
            $f['type'] === 'percent' => new MeasuredValue($label, $f['value'], 'percent', null, $source, $means, $period, null),
            $f['type'] === 'number' => new MeasuredValue($label, $f['value'], 'quantity', null, $source, $means, $period, null),
            default => null,
        };
    }
}
