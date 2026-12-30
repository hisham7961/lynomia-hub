<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Sources\MirrorScope;

/** **«من توقّف عن الشراء؟»** — أرقامُ شاشة العملاء نفسُها (`CustomerBook::lapsed`)، لمن يرى أسماءَ العملاء وحدَه. */
final class CustomersStoppedTool implements AskTool
{
    private const NOTE = 'التوقّفُ مقيسٌ بإيقاع كلِّ عميلٍ نفسِه: `silent_days` ما مضى على آخر أمرٍ مؤكّد، و`usual_gap_days` فجوتُه المعتادة. '
        . 'لم يُقَس السبب، ولا يعني التوقّفُ أن العميل رحل: إن ذكرت سبباً فتحت عنوان «فرضيّاتٌ لم تُثبَت» وبلا أرقام. و`sales` مبيعاتُ سنتين قبل الضريبة لا «إيراد». ' . Coverage::RETURNS;

    public function key(): string
    {
        return 'hub_customers_stopped';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (! MirrorScope::seesCustomers($u) || MirrorScope::hubCompanies($u) === []) return null;

        return [
            'description' => 'العملاءُ الذين كانوا يشترون بانتظامٍ ثم توقّفوا، الأكبرُ شراءً أوّلاً: آخرُ أمرٍ وأيّامُ الصمت وفجوتُهم المعتادة ومبيعاتُهم. '
                . '**استعملها لكلِّ سؤالٍ عمّن توقّف عن الشراء أو من نخسره من العملاء.**',
            'properties' => [
                'company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
                'important_only' => ['type' => 'boolean', 'description' => 'الفئةُ أ وحدَها: أكبرُ العملاء شراءً'],
            ],
        ];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(MirrorScope::seesCustomers($u) ? MirrorScope::hubCompanies($u) : [], $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $book = CustomerBook::forReader($u, $c->id);
        $l = $book->lapsed();
        if ($l['state'] !== 'ok') return AskToolResult::unavailable((string) $l['reason']);
        $important = array_filter($l['rows'], fn (array $r) => $r['important']);
        $all = empty($args['important_only']) ? $l['rows'] : $important;
        $some = array_slice($all, 0, AskPolicy::MAX_ROWS_PER_TOOL, true);
        $names = $book->labels(array_keys($some));
        $rows = array_map(fn (string $k, array $r) => ['customer' => $names[$k], 'last_order' => $r['last'], 'silent_days' => $r['silent'], 'usual_gap_days' => (int) $r['every'], 'longest_gap_before_days' => $r['longest'],
            'orders' => $r['orders'], 'sales' => $r['amount'], 'currency' => $l['currency'], 'important' => $r['important']], array_keys($some), array_values($some));

        $link = route('companycustomers.index', ['company' => $c->id]);
        $asOf = (string) $book->coverage->through?->toIso8601String();
        $period = $l['window'] === null ? null : ['from' => (string) $l['window']['from'], 'to' => (string) $l['window']['to']];
        $n = fn (string $label, int $v, string $means) => new MeasuredValue($label, (string) $v, 'count', null, $link, $means, $period, $asOf);
        $more = count($all) - count($some);
        $note = implode(' ', array_filter(['الشركة: ' . $c->name . '.', $rows === [] ? 'لم يتوقّف أحدٌ بهذا التعريف.' : null, $more > 0 ? "وبقي {$more} غيرُ معروضين: قل إن القائمةَ جزءٌ." : null,
            $l['subscribed'] > 0 ? "ومن طال صمتُه وله اشتراكٌ جارٍ في أودو ({$l['subscribed']}) خارجَ القائمة." : null, ...$book->coverage->toArray()['notes'], self::NOTE]));

        return AskToolResult::ok($rows, [
            $n('عملاءُ توقّفوا عن الشراء', count($l['rows']), 'مضى على آخر أمرٍ ثلاثةُ أضعاف فجوته المعتادة وأسبوعان على الأقلّ، وأكثرُ من أطول انقطاعٍ سابق'),
            $n('منهم من الأكبر شراءً', count($important), 'من الفئة أ في مبيعات المدّة'),
            $n('عملاءُ يشترون بانتظام', $l['regular'], 'لهم ' . CustomerBook::RHYTHM_MIN . ' أيّامِ شراءٍ فأكثر في المدّة، ومنهم من توقّف'),
        ], [], $note, $more > 0, ['companies' => [$c->id]]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && MirrorScope::seesCustomers($u) && array_diff($ids, MirrorScope::hubCompanies($u)) === [];
    }
}
