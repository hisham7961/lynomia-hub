<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Company;
use App\Models\User;
use App\Support\Metrics\SalesQuestion;
use App\Support\Platform\BusinessDate;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Carbon;

/**
 * **«ليش انخفضت المبيعات؟»** — التغيّرُ عن فترةٍ مماثلة، ومساهمةُ كلِّ منتجٍ وقناةٍ فيه، وحداثةُ البيانات وتعريفُ الرقم.
 *
 * لا حسابَ هنا: كلُّ رقمٍ من `SalesComparison` (الحسابُ الواحد للشاشة والتنبيه). والشركاتُ من `MirrorScope` وحدَه.
 * والأداةُ تسلّم **ما قيس**؛ والسببُ خارجَ البيانات (سعرٌ · منافس · موسم) فرضيّةٌ يُلزَم النموذجُ بتسميتها كذلك.
 */
final class SalesChangeTool implements AskTool
{
    public const METRICS = ['sales.confirmed', 'sales.invoiced'];

    /** آخرُ اكتمالِها أمس — إلّا الشهرَ الجاري فإلى اليوم */
    public const PERIODS = ['last_7_days', 'last_30_days', 'this_month', 'last_month'];

    /** مجموعاتٌ لكلِّ بُعد: بُعدان وصفّا «غير ذلك» والفرق تحت سقفِ صفوفِ الأداة */
    private const GROUPS = 10;

    private const NOTE = 'المُثبَتُ هو ما في `measured` والصفوف وحدَه: كم تغيّر الرقم، وأيُّ منتجٍ أو قناةٍ أو عميلٍ حمل التغيّر. '
        . 'قل ذلك أوّلاً بأرقامِه وفترتَيه وحداثتِه. وما عداه من أسبابٍ (سعرٌ · منافسة · موسم · توقّفُ عميل) لم يُقَس: '
        . 'إن ذكرتَه فتحت عنوان «فرضيّاتٌ لم تُثبَت»، بلا أرقام، ومع كلٍّ ما يُفحص لإثباتِه. '
        . 'ومساهمةُ بندٍ في الفرق تقول أين وقع التغيّرُ لا لماذا. ولا تُسمِّ الرقمَ «إيراداً».';

    public function key(): string
    {
        return 'hub_sales_change';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (! app()->bound(SalesComparison::class) || MirrorScope::hubCompanies($u) === []) return null;

        return [
            'description' => 'لماذا تغيّرت مبيعاتُ شركةٍ: الرقمُ مقابلَ فترةٍ مماثلة، ومساهمةُ المنتجاتِ والقنواتِ في الفرق، وحداثةُ البيانات وتعريفُ الرقم. '
                . '**استعملها لكلِّ سؤالٍ عن ارتفاعِ المبيعات أو انخفاضِها.** بلا فترةٍ تقرأ آخرَ ٣٠ يوماً مكتملة. '
                . '`sales.confirmed` أوامرُ البيع المؤكَّدة (ومعها القنوات)، و`sales.invoiced` الفواتيرُ المرحَّلة (بلا قنوات).',
            'properties' => [
                'metric'     => ['type' => 'string', 'enum' => self::METRICS],
                'period'     => ['type' => 'string', 'enum' => self::PERIODS],
                'from'       => ['type' => 'string', 'description' => 'YYYY-MM-DD — ومعه `to`، بدلَ `period`'],
                'to'         => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'comparison' => ['type' => 'string', 'enum' => ['previous', 'last_year']],
                'by'         => ['type' => 'string', 'enum' => MirrorScope::seesCustomers($u) ? ['product', 'channel', 'customer'] : ['product', 'channel'],
                    'description' => 'تفصيلٌ واحدٌ بعينه؛ وبلاه المنتجُ والقناة'],
                'company'    => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
            ],
        ];
    }

    public function check(array $args): ?string
    {
        if (isset($args['from']) !== isset($args['to'])) return '`from` و`to` معاً أو لا هذا ولا ذاك';
        if (! isset($args['from'])) return null;
        if (isset($args['period'])) return 'إمّا `period` وإمّا `from` و`to`';
        foreach (['from', 'to'] as $k) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $args[$k], $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return "تاريخٌ غيرُ صالحٍ في {$k} — YYYY-MM-DD";
        }
        if ($args['from'] > $args['to']) return '`from` بعد `to`';

        return $args['to'] > BusinessDate::today() ? '`to` في المستقبل' : null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $companies = Company::query()->whereIn('id', MirrorScope::hubCompanies($u))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')
            ->mapWithKeys(fn ($name, $id) => [(string) $id => trim((string) $name)])->all();
        $asked = trim((string) ($args['company'] ?? ''));
        $picked = $asked === '' ? $companies : array_filter($companies, fn (string $name, int|string $id) => $asked === (string) $id || mb_strtolower($asked) === mb_strtolower($name), ARRAY_FILTER_USE_BOTH);
        if (count($picked) !== 1) {
            return AskToolResult::ok(array_map(fn (string $name, int|string $id) => ['company' => $name, 'company_id' => (string) $id], $companies, array_keys($companies)), [], [],
                'لم تُقرأ أرقام: ' . ($asked === '' ? 'للقارئ أكثرُ من شركة' : 'لا شركةَ واحدةً بهذا الاسم في نطاقِه') . '. أعِد النداءَ بـ`company` من القائمة، أو اسأله أيَّها يريد.',
                false, ['companies' => array_map('strval', array_keys($companies))]);
        }
        $company = (string) array_key_first($picked);
        $metric = $args['metric'] ?? self::METRICS[0];
        [$from, $to] = isset($args['from']) ? [$args['from'], $args['to']] : self::period($args['period'] ?? 'last_30_days');
        $ask = fn (string $by) => app(SalesComparison::class)->compare($u, ['metric' => $metric, 'companyId' => $company, 'from' => $from, 'to' => $to,
            'comparison' => $args['comparison'] ?? 'previous', 'by' => $by, 'limit' => self::GROUPS]);

        $by = $args['by'] ?? null;
        $a = $ask($by ?? 'product');
        if (! isset($a['current'], $a['currency'])) return AskToolResult::unavailable((string) ($a['reason'] ?? 'الرقمُ غيرُ متاح'));
        $sides = [SalesQuestion::BY[$by ?? 'product'] => $a] + ($by === null && $metric === 'sales.confirmed' && ($a['state'] ?? '') === 'ok' ? ['القناة' => $ask('channel')] : []);

        $rows = $why = [];
        foreach ($sides as $dimension => $s) {
            foreach ((array) ($s['groups'] ?? []) as $g) {
                $rows[] = ['dimension' => $dimension, 'label' => (string) $g['label'], 'current' => $g['current'], 'previous' => $g['previous'],
                    'delta' => $g['delta'], 'share_of_change_percent' => $g['share'] ?? null, 'currency' => $a['currency']];
            }
            if (isset($s['groups_reason']['text'])) $why[] = "تفصيلُ {$dimension}: " . $s['groups_reason']['text'];
        }

        $note = implode(' ', array_filter([
            'الشركة: ' . $picked[$company] . '.',
            'التعريف: ' . $a['definition'] . '.',
            ($a['state'] ?? '') === 'ok' ? null : 'المقارنةُ غيرُ متاحة: ' . $a['reason'] . '. فلا تقل ارتفع ولا انخفض.',
            isset($a['pct_reason']['text']) ? 'لا نسبة: ' . $a['pct_reason']['text'] . '.' : null,
            $metric === 'sales.invoiced' ? 'القناةُ مسجَّلةٌ على الأوامر لا على الفواتير.' : null,
            ...$why, ...array_map('strval', (array) ($a['notes'] ?? [])),
            isset($args['metric']) ? null : 'لم يُحدَّد نوعُ الرقم فقُرئت أوامرُ البيع المؤكَّدة — قل ذلك.',
            self::NOTE,
        ]));

        return AskToolResult::ok($rows, self::measured($a), [], $note, false, ['companies' => [$company]] + ($by === 'customer' ? ['customers' => true] : []));
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, MirrorScope::hubCompanies($u)) === [] && (empty($seen['customers']) || MirrorScope::seesCustomers($u));
    }

    /** @return list<MeasuredValue> */
    private static function measured(array $a): array
    {
        $now = ['from' => (string) $a['period']['from'], 'to' => (string) $a['period']['to']];
        $before = ['from' => (string) $a['comparison']['from'], 'to' => (string) $a['comparison']['to']];
        $definition = (string) $a['definition'];
        $source = (string) $a['source_link'];
        $asOf = (string) ($a['complete_through'] ?? 'غيرُ معلوم');
        $out = [];
        foreach ([
            ['الفترةُ المسؤولُ عنها', 'current', $now, $definition],
            ['الفترةُ المقابلة', 'previous', $before, $definition],
            ['الفرق', 'delta', $now, 'الفترةُ المسؤولُ عنها ناقص المقابلة'],
        ] as [$label, $key, $period, $means]) {
            if (isset($a[$key])) $out[] = new MeasuredValue($a['label'] . ' — ' . $label, (string) $a[$key], 'currency', (string) $a['currency'], $source, $means, $period, $asOf);
        }
        if (isset($a['pct'])) $out[] = new MeasuredValue($a['label'] . ' — نسبةُ التغيّر', (string) $a['pct'], 'percent', null, $source, 'الفرقُ على الفترة المقابلة', $now, $asOf);

        return $out;
    }

    /** @return array{0:string, 1:string} */
    private static function period(string $key): array
    {
        $today = Carbon::parse(BusinessDate::today());

        return match ($key) {
            'last_7_days' => [$today->copy()->subDays(7)->toDateString(), $today->copy()->subDay()->toDateString()],
            'this_month'  => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            'last_month'  => [$today->copy()->startOfMonth()->subMonth()->toDateString(), $today->copy()->startOfMonth()->subDay()->toDateString()],
            default       => [$today->copy()->subDays(30)->toDateString(), $today->copy()->subDay()->toDateString()],
        };
    }
}
