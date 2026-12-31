<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Finance\Currency;
use App\Support\Finance\Rates\RateBook;
use App\Support\Money\CurrencyConverter;

/** **«بأيِّ سعرٍ حُوّل هذا؟»** — السعرُ المسجَّلُ الذي يحكم يوماً، بيومه ومن نشره. لا يجلب سعراً ولا يقدّره */
final class ExchangeRateTool implements AskTool
{
    public function key(): string
    {
        return 'hub_exchange_rates';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return RateBook::denied($u) !== null || ! Currency::enabled() ? null : ['description' => 'سعرُ الصرف المسجَّلُ في Hub الذي يحكم يوماً، بيومه ومن نشره. بلا زوجٍ يعود بآخر سعرٍ لكلِّ زوج.',
            'properties' => ['from' => ['type' => 'string', 'description' => 'رمزُ العملة، مثل USD'], 'to' => ['type' => 'string', 'description' => 'رمزُ العملة الأخرى'], 'day' => ['type' => 'string', 'description' => 'YYYY-MM-DD، وبلاه اليوم']]];
    }

    public function check(array $args): ?string
    {
        if (isset($args['day']) && RateBook::day((string) $args['day']) === null) return 'اليومُ بصيغة YYYY-MM-DD ولا يتجاوز اليوم';

        return blank($args['from'] ?? null) === blank($args['to'] ?? null) ? null : 'اذكر العملتين معاً أو لا تذكر واحدة';
    }

    public function run(User $u, array $args): AskToolResult
    {
        if (($why = RateBook::denied($u)) !== null) return AskToolResult::unavailable($why);
        $day = (string) ($args['day'] ?? now()->toDateString());
        $one = filled($args['from'] ?? null) ? RateBook::used((string) $args['from'], (string) $args['to'], $day) : null;
        if (filled($args['from'] ?? null) && $one === null) return AskToolResult::unavailable("لا سعرَ مسجَّلٌ لهذا الزوج حتى {$day}");
        $rows = $one !== null ? [$one] : RateBook::latest($day);
        $cut = array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL);
        $source = route('currency.rates', [], false);

        return AskToolResult::ok($cut, array_map(fn (array $r) => new MeasuredValue("سعرُ {$r['from']} مقابل {$r['to']}", $r['rate'], 'quantity', null, $source, 'سعرٌ مسجَّلٌ ليوم ' . $r['day'] . '، المصدر: ' . ($r['source'] ?? 'لم يُسجَّل'), null, $r['day']), $cut),
            [], 'اذكر يومَ السعر ومصدرَه معه، و`source` فارغٌ يعني لم يُسجَّل مصدرُه. و`inverted` يعني أنّ المسجَّلَ عكسُ ما سُئل عنه فلا تقلبه بحسابك. و`old` سعرٌ عمرُه فوق ' . CurrencyConverter::TOLERANCE_DAYS . ' يوماً: لا تُحوَّل به مبيعاتُ أودو ودفاترُه. ومستنداتُ Hub تُحوَّل بآخر سعرٍ مباشرٍ ولو قدُم.', count($rows) > count($cut), ['rates' => true]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        return RateBook::denied($u) === null;
    }
}
