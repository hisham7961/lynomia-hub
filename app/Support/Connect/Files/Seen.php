<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectSource;
use App\Support\Connect\Files\Bank\Steps;
use App\Support\Connect\Files\Shapes\MadeKey;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\Intake\Broken;
use App\Support\Fabric\Intake\Reads;
use App\Support\Fabric\Intake\Told;
use App\Support\Fabric\Keep\Retention;
use App\Support\Platform\BusinessDate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * يعدّ ما في ملفٍّ وصفوفُه تمرّ: كم هي، وفي أيِّ أيّامٍ وعملات، وكم منها قائم، وأيُّ أسطرٍ لا تُقرأ، وهل الرصيدُ المكتوبُ بجانب كلِّ
 * سطرٍ يوافق المبالغ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Seen.php
 */
final class Seen
{
    private const PAGE = 500;

    /** كذا سطراً تُسمّى واحداً واحداً، والباقي يُعدّ بسببه */
    private const NAMED = 50;

    /** @var array<string, array{rows: int, there: int}> */
    private array $datasets = [];

    /** @var array<string, true> */
    private array $days = [];

    /** @var array<string, int> */
    private array $currencies = [];

    /** @var array<string, int> */
    private array $reasons = [];

    /** @var list<array{line: int, why: string, field: ?string}> */
    private array $lines = [];

    /** @var array<string, array<array-key, array<string, mixed>>> ما قيل، بالرقم */
    private array $page = [];

    /** @var array<string, array<array-key, array{int, Told}>> أقدمُ ممّا تحفظه الشركة: يدخل منه ما هو قائمٌ وحدَه */
    private array $past = [];

    /** @var array<string, ?string> أوّلُ يومٍ ما زال يُحفظ، بالنوع */
    private array $keptFrom = [];

    private ?string $from = null;

    private ?string $to = null;

    /** @var array{amount: BigDecimal, balance: BigDecimal, currency: ?string}|null السطرُ الذي قبله */
    private ?array $before = null;

    /** @var array{down: int, up: int, down_at: ?int, up_at: ?int} أسطرٌ لا يوافق رصيدُها ما قبلها، مقروءةً نزولاً وصعوداً */
    private array $breaks = ['down' => 0, 'up' => 0, 'down_at' => null, 'up_at' => null];

    private int $read = 0;

    /** @var array<string, array{fresh: int, there: int}> الحركاتُ باليوم والمبلغ والعملة */
    private array $alike = [];

    /** أسطرُ حوالةٍ لا يبلغ مبلغُها بعد رسمه ما تقول إنه جاء منه */
    private int $offs = 0;

    /** أشياءُ يقوم عنها غيرُ ما يقوله الملفّ */
    private int $changes = 0;

    /** ما لا يكون في تحويلٍ إلا خصماً، إلا أن يُردّ */
    private const COSTS = ['refund', 'fee', 'commission', 'fulfilment'];

    /** @var array<string, array{plain: int, less: int}> أجزاءُ التحويلات التي هي خصم، بإشارتها */
    private array $costs = [];

    /** @var array{rows: int, joined: int, from: ?int, to: ?int} حركاتٌ بجانبها رصيد، وكم منها يُقاس على ما قبله، وأوّلُ أسطرها وآخرُها */
    private array $chain = ['rows' => 0, 'joined' => 0, 'from' => null, 'to' => null];

    private int $movements = 0;

    /** @var array<array-key, string> حركاتٌ قامت بلا رقمٍ من البنك: `apart` حيث هي غيرُ ما يشبهها، و`made` حيث لا يقول شيءٌ أهي هو */
    private array $made = [];

    /** @var array<string, int> ما يقوم منها الآن، بيومه */
    private array $madeThere = [];

    /** @var array<string, array{rows: int, at: int}> وما يقوم منها برقم البنك، بيومه */
    private array $numberedThere = [];

    private int $apart = 0;

    /** @var array<string, array{fresh: bool, proven: int, down: int, up: int}> بيومها: حركاتٌ يقول رصيدُها إنها دخلت، وقبلها في يومها ما لم يدخل، نزولاً وصعوداً */
    private array $behind = [];

    /** @var array{currency: ?string, first: array{string, BigDecimal, BigDecimal}, last: array{string, BigDecimal, BigDecimal}, moved: array<string, BigDecimal>|null, steps: array{list<string>, list<string>}}|null ما تقوله الأرصدةُ بجانب الأسطر: يومُ كلٍّ من طرفيها ومبلغُه ورصيدُه */
    private ?array $stretch = null;

    /** أيّامٌ يُحفظ ما تحرّك في كلٍّ منها. وما زاد لا يُقاس به */
    private const MOST_DAYS = 400;

    private int $pending = 0;

    /** رسومٌ كُتبت بسالبها ولا صافيَ يقول أخُصمت أم رُدّت */
    private int $lessFees = 0;

    /** @var array<string, array{fresh: int, there: int}> كما في `alike`، بيوم القيمة حيث هو غيرُ يوم القيد */
    private array $byValue = [];

    /** @var array{?string, ?string} */
    private array $valued = [null, null];

    private readonly SourceScope $scope;

    private readonly CarbonImmutable $now;

    public function __construct(private readonly ConnectSource $source, private readonly Stands $stands, private readonly Reads $reads, private readonly Retention $retention)
    {
        [$this->scope, $this->now] = [SourceScope::of($source), CarbonImmutable::now('UTC')];
    }

    public function hear(Found $found): void
    {
        $this->read++;
        if ($found->row === null) {
            $this->refuse($found->line, (string) $found->why, $found->field);

            return;
        }
        if ($found->row->isGone) return;

        $dataset = Datasets::get($found->dataset);
        try {
            // نصُّ البنك كان سيُختم هنا بلا فائدة
            $open = array_filter($dataset->fields, static fn (Field $field): bool => $field->type !== 'private');
            $told = $this->reads->row($dataset, new Row($found->row->key, $found->row->seenAt, array_intersect_key($found->row->values, $open), $found->row->children), $this->scope, $this->now);
        } catch (Broken $broken) {
            $this->refuse($found->line, $broken->why, $broken->field);

            return;
        }

        if ($dataset->key === 'movements') {
            $this->movements++;
            $this->pending += ($told->body['state'] ?? null) === 'pending' ? 1 : 0;
            if (isset($told->body['balance_after'])) $this->goesOn($found->line, $told->body, MadeKey::isMade($told->key) ? Steps::wordsOf($found->row->values['reference'] ?? null, $found->row->values['about'] ?? null) : null);
            if ($found->isApart || (MadeKey::isMade($told->key) && ! $found->isProven)) $this->made[$told->key] = $found->isApart ? 'apart' : 'made';
            if ($found->stands !== null && ! $found->stands['gone'] && $found->stands['state'] !== 'pending' && ! $found->isApart && ! $found->isReversal && ! MadeKey::isMade($told->key)) {
                $day = substr((string) ($told->body['booked_on'] ?? ''), 0, 10);
                $this->numberedThere[$day] = ['rows' => ($this->numberedThere[$day]['rows'] ?? 0) + 1, 'at' => $this->numberedThere[$day]['at'] ?? $found->line];
            }
            if (isset($told->body['balance_after']) && MadeKey::isMade($told->key)) $this->standsBehind((string) ($told->body['booked_on'] ?? ''), $found);
        }

        if (! $this->isPast($dataset, $told)) {
            $this->count($dataset, $told);

            return;
        }
        $this->past[$dataset->key][$told->key] = [$found->line, $told];
        if (count($this->past[$dataset->key]) >= self::PAGE) $this->settlePast($dataset->key);
    }

    /** @return array<string, mixed> */
    public function told(): array
    {
        foreach (array_keys($this->past) as $dataset) $this->settlePast($dataset);
        foreach (array_keys($this->page) as $dataset) $this->ask($dataset);
        ksort($this->currencies);
        arsort($this->reasons);
        usort($this->lines, static fn (array $one, array $other): int => $one['line'] <=> $other['line']);

        return ['read' => $this->read, 'datasets' => $this->datasets, 'currencies' => $this->currencies, 'refused' => array_sum($this->reasons), 'reasons' => $this->reasons, 'lines' => $this->lines, 'from' => $this->from, 'to' => $this->to];
    }

    /** @return list<string> */
    public function days(): array
    {
        return array_map(strval(...), array_keys($this->days));
    }

    /** كم من أشياء الملفّ قائمٌ الآن */
    public function there(string $dataset): int
    {
        return $this->datasets[$dataset]['there'] ?? 0;
    }

    /** كم شيئاً يُقال عنه الآن غيرُ ما يقوله الملفّ. والحركاتُ يُسأل عمّا يهمّ فيها في مكانٍ آخر */
    public function changes(): int
    {
        return $this->changes;
    }

    /** كم حركةً جديدةً تشبه أخرى دخلت من قبل، والأرصدةُ تقول إنها غيرُها */
    public function apart(): int
    {
        return $this->apart;
    }

    /** @return array<string, int> حركاتٌ بلا رقمٍ من البنك يقوم مثلُها الآن فلا تُعدّ ثانية، بيومها */
    public function madeThere(): array
    {
        return $this->madeThere;
    }

    /**
     * ما تقوله الأرصدةُ المكتوبةُ بجانب الأسطر عن أيّام الجدول، كما يقوله كشفٌ عن نفسه ({@see Bank\Section::told()}). وnull حيث لا تتّصل،
     * أو لا يُعرف أيُّ طرفيه أوّلُه.
     *
     * @return array<string, mixed>|null
     */
    public function stretch(): ?array
    {
        if ($this->stretch === null || $this->pending > 0 || $this->chain['rows'] !== $this->movements || $this->chain['joined'] !== $this->chain['rows'] - 1) return null;
        ['first' => $first, 'last' => $last, 'moved' => $moved, 'currency' => $currency] = $this->stretch;
        $steps = array_map(static fn (array $its): ?array => count($its) > Steps::MOST ? null : $its, $this->stretch['steps']);
        [$isDown, $isUp] = [$this->breaks['down'] === 0 && $first[0] <= $last[0], $this->breaks['up'] === 0 && $first[0] >= $last[0]];
        if ($isDown === $isUp && ($this->chain['rows'] > 1 || ! $isDown)) return null;
        if (! $isDown) [$first, $last, $steps] = [$last, $first, array_reverse($steps)];

        return [
            'currency' => $currency, 'statement' => null, 'from' => $first[0], 'to' => $last[0], 'opening' => ['amount' => (string) $first[2]->minus($first[1]), 'on' => $first[0]], 'closing' => ['amount' => (string) $last[2], 'on' => $last[0]],
            'moved' => $moved === null ? null : array_map(strval(...), $moved), 'steps' => ['from' => $steps[0], 'to' => $steps[1]],
        ];
    }

    /** @return array<string, int> حركاتٌ يقول رصيدُها إنها دخلت، وفي الملفّ قبلها في يومها ما لم يدخل: عاد الرصيدُ إلى ما كان، فقد تكون غيرَها */
    public function behind(): array
    {
        $way = $this->breaks['down'] === $this->breaks['up'] ? null : ($this->breaks['down'] < $this->breaks['up'] ? 'down' : 'up');

        return array_filter(array_map(static fn (array $one): int => $way === null ? max($one['down'], $one['up']) : $one[$way], $this->behind));
    }

    /** @return array<string, array{rows: int, at: int}> حركاتٌ يقوم مثلُها برقم البنك نفسِه فلا تُعدّ ثانية، بيومها */
    public function numberedThere(): array
    {
        return $this->numberedThere;
    }

    public function lessFees(): int
    {
        return $this->lessFees;
    }

    /** أسطرُ خصمٍ كُتبت كلُّها بلا سالب، فتزيد التحويلَ بدل أن تنقصه */
    public function costsWithoutTheirSign(): int
    {
        return array_sum(array_map(static fn (array $one): int => $one['less'] === 0 ? $one['plain'] : 0, $this->costs));
    }

    /** أتقول الأرصدةُ المكتوبةُ بجانب الأسطر كلِّها إنّ ما بين هذين السطرين قُرئ بإشارته؟ */
    public function balancesProve(?int $from, ?int $to): bool
    {
        if ($from === null || $to === null || $this->chain['rows'] < 2 || $this->chain['rows'] !== $this->movements || $this->chain['joined'] !== $this->chain['rows'] - 1) return false;

        // السطرُ الأوّلُ لا رصيدَ قبله، نزولاً كان الجدولُ أو صعوداً
        return ($this->breaks['down'] === 0 && $from > $this->chain['from']) || ($this->breaks['up'] === 0 && $to < $this->chain['to']);
    }

    /** أتوافق الأرصدةُ المبالغَ كلَّها بلا خلل؟ */
    public function allBalancesProve(): bool
    {
        return $this->chain['rows'] >= 2 && $this->chain['rows'] === $this->movements && $this->chain['joined'] === $this->chain['rows'] - 1 && min($this->breaks['down'], $this->breaks['up']) === 0;
    }

    /** كم حركةً جديدةً دخلت من قبل بمبلغها ويومِها، قيداً أو قيمة، بأرقامٍ ليست في هذا الملفّ */
    public function underOtherNumbers(): int
    {
        if ($this->from === null || $this->to === null || array_sum(array_column($this->alike, 'fresh')) === 0) return 0;

        $found = 0;
        foreach ($this->stands->movementsByDay($this->source, $this->from, $this->to) as $one) {
            $its = $this->alike[self::alike($one['day'], $one['amount'], $one['currency'])] ?? null;
            if ($its !== null) $found += max(0, min($its['fresh'], $one['rows'] - $its['there']));
        }
        // صيغةٌ تكتب يومَ القيمة وحدَه وأخرى تكتب يومَ القيد: الحركةُ نفسُها بيومين
        [$from, $to] = $this->valued;
        foreach ($from === null || $to === null ? [] : $this->stands->movementsByDay($this->source, $from, $to) as $one) {
            [$its, $here] = [$this->byValue[$alike = self::alike($one['day'], $one['amount'], $one['currency'])] ?? null, $this->alike[$alike] ?? ['fresh' => 0, 'there' => 0]];
            if ($its !== null) $found += max(0, min($its['fresh'], $one['rows'] - $here['there'] - $here['fresh']));
        }
        foreach ($this->stands->movementsByDay($this->source, $this->from, $this->to, 'value_on') as $one) {
            [$its, $here] = [$this->alike[$alike = self::alike($one['day'], $one['amount'], $one['currency'])] ?? null, $this->byValue[$alike] ?? ['fresh' => 0, 'there' => 0]];
            if ($its !== null) $found += max(0, min($its['fresh'], $one['rows'] - $here['there']));
        }

        return $found;
    }

    /** @return array{lines: int, at: ?int}|null حيث لا توافق الأرصدةُ المكتوبةُ في الجدول مبالغَه، في أيِّ اتّجاهٍ سار */
    public function balancesBreak(): ?array
    {
        [$way, $at] = $this->breaks['down'] <= $this->breaks['up'] ? ['down', 'down_at'] : ['up', 'up_at'];

        return $this->breaks[$way] === 0 ? null : ['lines' => $this->breaks[$way], 'at' => $this->breaks[$at]];
    }

    public function linesOff(): int
    {
        return $this->offs;
    }

    private function count(Dataset $dataset, Told $told): void
    {
        $this->datasets[$dataset->key] ??= ['rows' => 0, 'there' => 0];
        $this->datasets[$dataset->key]['rows']++;
        if (isset($told->body['currency'])) $this->currencies[$told->body['currency']] = ($this->currencies[$told->body['currency']] ?? 0) + 1;
        $this->offs += count(array_filter($told->body['payout_items'] ?? [], self::isOff(...)));
        $this->lessFees += count(array_filter($told->body['payout_items'] ?? [], static fn (array $one): bool => isset($one['fee']) && BigDecimal::of($one['fee'])->isNegative() && (! isset($one['amount'], $one['net']) || self::isOff($one))));
        foreach ($told->body['payout_items'] ?? [] as $one) {
            if (! in_array($one['kind'] ?? null, self::COSTS, true) || BigDecimal::of($one['amount'])->isZero()) continue;
            $this->costs[$one['kind']] ??= ['plain' => 0, 'less' => 0];
            $this->costs[$one['kind']][BigDecimal::of($one['amount'])->isNegative() ? 'less' : 'plain']++;
        }

        $day = substr((string) ($told->body[$dataset->moment] ?? ''), 0, 10);
        if ($day !== '') {
            $this->days[$day] = true;
            $this->from = $this->from === null || $day < $this->from ? $day : $this->from;
            $this->to = $this->to === null || $day > $this->to ? $day : $this->to;
        }

        $this->page[$dataset->key][$told->key] = [...$told->body, ...array_map(static fn (): null => null, array_diff_key($told->emptied, $dataset->children))];
        if (count($this->page[$dataset->key]) >= self::PAGE) $this->ask($dataset->key);
    }

    /**
     * أأقدمُ ممّا تحفظه الشركة؟ كما يسأل بابُ الإدخال، فيُقال قبل القبول ما كان ليُردّ بعده.
     *
     * @see \App\Support\Fabric\Intake\Intake
     */
    private function isPast(Dataset $dataset, Told $told): bool
    {
        if (! array_key_exists($dataset->key, $this->keptFrom)) $this->keptFrom[$dataset->key] = $this->retention->keptFrom((string) $this->source->company_id, $dataset->key);
        $from = $this->keptFrom[$dataset->key];
        if ($from === null || $dataset->goesOn?->isOn($told->body) === true) return false;

        $dayOf = static fn (string $moment): string => strlen($moment) === 10 ? $moment : CarbonImmutable::parse($moment, 'UTC')->setTimezone(BusinessDate::tz())->toDateString();
        $ended = $dataset->goesOn === null ? null : $dataset->goesOn->endOf($told->body) ?? $told->at;

        return $dayOf($told->body['on_day'] ?? $told->body[$dataset->moment] ?? $told->at ?? $this->now->format(Reads::MOMENT)) < $from && ($ended === null || $dayOf($ended) < $from);
    }

    /** ما يقوم هنا يُسمع خبرُه إلى آخره مهما قدُم، والباقي لا يدخل */
    private function settlePast(string $dataset): void
    {
        $past = $this->past[$dataset];
        $this->past[$dataset] = [];
        $there = $this->stands->among($this->source, $dataset, array_map(strval(...), array_keys($past)));
        foreach ($past as $key => [$line, $told]) {
            if (isset($there[$key])) $this->count(Datasets::get($dataset), $told);
            else $this->refuse($line, 'past_keeping', Datasets::get($dataset)->moment);
        }
    }

    /** @param  array<string, mixed>  $line */
    private static function isOff(array $line): bool
    {
        return isset($line['amount'], $line['fee'], $line['net']) && ! BigDecimal::of($line['amount'])->minus($line['fee'])->isEqualTo($line['net']);
    }

    private function refuse(int $line, string $why, ?string $field): void
    {
        $this->reasons[$why] = ($this->reasons[$why] ?? 0) + 1;
        if (count($this->lines) < self::NAMED) $this->lines[] = ['line' => $line, 'why' => $why, 'field' => $field];
    }

    private function standsBehind(string $day, Found $found): void
    {
        $its = $this->behind[$day] ?? ['fresh' => false, 'proven' => 0, 'down' => 0, 'up' => 0];
        if ($found->isProven) {
            $its['proven']++;
            if ($its['fresh']) $its['down']++;
        } elseif ($found->stands === null || $found->stands['gone']) {
            [$its['fresh'], $its['up']] = [true, $its['proven']];
        }
        $this->behind[$day] = $its;
    }

    /** @param  array<string, mixed>  $body */
    private function goesOn(int $line, array $body, ?string $words): void
    {
        $day = substr((string) ($body['booked_on'] ?? ''), 0, 10);
        $edge = [$day, BigDecimal::of($body['amount']), BigDecimal::of($body['balance_after'])];
        $this->stretch ??= ['currency' => $body['currency'] ?? null, 'first' => $edge, 'last' => $edge, 'moved' => [], 'steps' => [[], []]];
        // خطواتُ أوّل يومٍ كُتب وآخرِه
        if ($day !== $this->stretch['last'][0]) $this->stretch['steps'][1] = [];
        foreach ([0 => $day === $this->stretch['first'][0], 1 => true] as $end => $isIts) if ($isIts && count($this->stretch['steps'][$end]) <= Steps::MOST) $this->stretch['steps'][$end][] = Steps::one($edge[1], $edge[2], $words);
        $this->stretch['last'] = $edge;
        if ($this->stretch['moved'] !== null) $this->stretch['moved'][$day] = ($this->stretch['moved'][$day] ?? BigDecimal::zero())->plus($edge[1]);
        if (count($this->stretch['moved'] ?? []) > self::MOST_DAYS) $this->stretch['moved'] = null;

        $now = ['amount' => BigDecimal::of($body['amount']), 'balance' => BigDecimal::of($body['balance_after']), 'currency' => $body['currency'] ?? null];
        [$before, $this->before] = [$this->before, $now];
        $this->chain = ['rows' => $this->chain['rows'] + 1, 'joined' => $this->chain['joined'], 'from' => $this->chain['from'] ?? $line, 'to' => $line];
        if ($before === null || $before['currency'] !== $now['currency']) return;
        $this->chain['joined']++;

        foreach (['down' => $before['balance']->plus($now['amount'])->isEqualTo($now['balance']), 'up' => $now['balance']->plus($before['amount'])->isEqualTo($before['balance'])] as $way => $fits) {
            if ($fits) continue;
            $this->breaks[$way]++;
            $this->breaks[$way . '_at'] ??= $line;
        }
    }

    private static function alike(string $day, string $amount, string $currency): string
    {
        return hash('xxh128', $day . '|' . BigDecimal::of($amount)->strippedOfTrailingZeros() . '|' . $currency, true);
    }

    private function ask(string $dataset): void
    {
        $page = $this->page[$dataset];
        $this->page[$dataset] = [];
        $there = array_filter($this->stands->among($this->source, $dataset, array_map(strval(...), array_keys($page))), static fn (array $one): bool => ! $one['gone']);
        if ($page !== []) $this->datasets[$dataset]['there'] += count($there);

        if ($dataset === 'movements') {
            foreach ($page as $key => $body) {
                [$made, $its, $day, $value] = [$this->made[$key] ?? null, $there[$key] ?? null, substr((string) ($body['booked_on'] ?? ''), 0, 10), substr((string) ($body['value_on'] ?? ''), 0, 10)];
                unset($this->made[$key]);
                if ($its !== null && $made === 'made') $this->madeThere[$day] = ($this->madeThere[$day] ?? 0) + 1;
                if ($its === null && $made === 'apart') {
                    $this->apart++;

                    continue;
                }
                $how = $its === null ? 'fresh' : 'there';
                $alike = self::alike($day, (string) $body['amount'], (string) ($body['currency'] ?? ''));
                $this->alike[$alike] ??= ['fresh' => 0, 'there' => 0];
                $this->alike[$alike][$how]++;
                if ($value === '' || $value === $day) continue;
                $alike = self::alike($value, (string) $body['amount'], (string) ($body['currency'] ?? ''));
                $this->byValue[$alike] ??= ['fresh' => 0, 'there' => 0];
                $this->byValue[$alike][$how]++;
                $this->valued = [min($this->valued[0] ?? $value, $value), max($this->valued[1] ?? $value, $value)];
            }

            return;
        }

        foreach ($this->stands->said($this->source, $dataset, array_map(strval(...), array_keys($there))) as $key => $was) {
            foreach ($page[$key] as $field => $is) {
                if (self::isTheSame($was[$field] ?? null, $is)) continue;
                $this->changes++;
                break;
            }
        }
    }

    /** «0012» غيرُ «12»، وما لم يُقل غيرُ الصفر. والمحفوظُ تعيد MySQL ترتيبَ مفاتيحه، فلا يُسأل عن ترتيبها */
    private static function isTheSame(mixed $was, mixed $is): bool
    {
        if (! is_array($was) || ! is_array($is)) return $was === null || $is === null ? $was === $is : ! is_array($was) && ! is_array($is) && (string) $was === (string) $is;
        if (array_diff_key($was, $is) !== [] || array_diff_key($is, $was) !== []) return false;
        foreach ($was as $key => $one) if (! self::isTheSame($one, $is[$key])) return false;

        return true;
    }
}
