<?php

namespace App\Support\Group;

use App\Models\Group\CompanyGroup;
use App\Models\Group\CompanyGroupMember;
use App\Models\Group\GroupEntry;
use App\Models\Group\GroupSetup;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Money\CurrencyCode;
use App\Support\Money\MissingExchangeRateException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/Working/{Consolidator,Prerequisites,Eliminations,Sheet,Reconciliation}.php
 *
 * **قوائمُ مجموعةٍ لفترة، من دفاتر أعضائها كما استُوردت.** كلُّ مبلغٍ مدينٌ ناقص دائن، بعملة المجموعة ومنازلها، نصّاً عشريّاً.
 * كلُّ عمودٍ (شركةٌ، ما استُبعد، القيود) مجموعُه صفر، والمجموعُ جمعُ أعمدته، فالجدولُ يجمع كما يُقرأ.
 *
 * ما يمنع اكتمالَها يُسمّى في `problems`، ومعه لا مجموعَ أصلاً: لا تخرج قوائمُ بعضِ المجموعة على أنها قوائمُها.
 * والناتجُ بيانٌ واحدٌ يُجمَّد كما هو، فلا اسمَ شركةٍ فيه (يُكتب عند العرض) ولا قارئ.
 */
final class Consolidator
{
    /** @var list<array{company: ?string, text: string, private: ?string}> */
    private array $problems = [];

    /** @var array<string, array<string, BigDecimal>> بندٌ ⇒ عمودٌ ⇒ مبلغ */
    private array $cells = [];

    /** @var list<array<string, mixed>> */
    private array $matches = [];

    /** @var list<array{0: string, 1: string}> دفترٌ ⇒ شركةٌ لا جهةَ اتصالٍ لها فيه */
    private array $quiet = [];

    /** @var array<string, mixed> */
    private array $inputs = [];

    /** @var list<array{company: ?string, text: string, private: ?string, owners: bool}> ما لا يمنع اكتمالَها ويُقرأ معها. و`owners` لمن يرى الملّاكَ وحدَه */
    private array $notes = [];

    /** @var array<string, list<array{from: string, to: string, percent: ?string, why: ?string}>> نصيبُ الأمِّ في كلِّ شركة، قطعةً قطعة */
    private array $shares = [];

    /** @var array<string, array<string, BigDecimal>> الشركةُ ⇒ الشهرُ ⇒ سعرُ ما تحرّك فيه */
    private array $flows = [];

    /** @var array<string, array<int, BigDecimal>> ربحُ الشركة في كلِّ قطعةٍ من `shares` */
    private array $earned = [];

    /** @var array<string, array<string, array{worth: BigDecimal, result: BigDecimal}>> القيدُ ⇒ الشركةُ ⇒ ما يقع عليها منه */
    private array $falls = [];

    private readonly GroupLines $lines;

    private readonly int $decimals;

    private function __construct(private readonly CompanyGroup $group, private readonly GroupSetup $setup, private readonly string $from, private readonly string $to, private readonly GroupRates $rates)
    {
        $this->lines = new GroupLines($setup->lines, $setup->accounts);
        $this->decimals = CurrencyCode::decimals($setup->currency);
    }

    /** @return array<string, mixed> */
    public static function build(CompanyGroup $g, GroupSetup $setup, string $from, string $to, ?GroupRates $rates = null): array
    {
        return (new self($g, $setup, $from, $to, $rates ?? new GroupRates()))->run();
    }

    /** @return array<string, mixed> */
    private function run(): array
    {
        $members = Groups::members($this->group, $this->from, $this->to);
        $ids = array_values(array_unique($members->pluck('company_id')->map('strval')->all()));
        $head = (string) $members->firstWhere('is_head', true)?->company_id;
        if ($head === '') $this->stop(null, 'لا أمَّ للمجموعة في هذه الفترة');
        if (count($ids) < 2) $this->stop(null, 'لا شركةَ مع الأمِّ في هذه الفترة');

        $books = $starts = $columns = [];
        foreach ($members as $m) {
            if ($m->to() !== null && $m->to() < $this->to) $this->stop((string) $m->company_id, $this->left($m->to()));
            $starts[(string) $m->company_id] ??= max($this->from, $m->from());   // خرجت وعادت: قيل فوقَه
        }
        $interests = $this->interests($head, $ids, $starts);
        foreach ($members as $m) {
            $c = (string) $m->company_id;
            if (isset($books[$c])) continue;
            $b = $books[$c] = new MemberBooks($c, $starts[$c], $this->to);
            foreach ($b->stops as $why) $this->stop($c, $why);
            $columns[$c] = $this->column($b, $m, $starts[$c]);
            $this->inputs['books'][$c] = $b->print();
            $this->inputs['rates'][$c] = $columns[$c]['rates'];
        }
        $this->intercompany($ids, $books, $starts, $columns);
        $entries = $this->entries($ids, $head);
        $minority = $this->problems === [] ? $this->minority($head, $ids, $entries) : null;
        if ($minority !== null && ! $this->isWhole($ids, $entries, $minority)) {
            $minority = null;
            $this->stop(null, 'أصولُ المجموعة ناقصَ التزاماتها لا تساوي نصيبَ ملّاك الأمِّ ونصيبَ غيرهم، فلا تخرج قوائمُها');
        }
        $lines = $this->lines();

        return [
            'period' => ['from' => $this->from, 'to' => $this->to], 'currency' => $this->setup->currency, 'decimals' => $this->decimals,
            'setup' => ['version' => $this->setup->version, 'flow_rate' => $this->setup->flow_rate, 'equity_rate' => $this->setup->equity_rate, 'basis' => $this->setup->basis],
            'members' => array_map(fn (string $c) => ['company' => $c, 'head' => $c === $head, 'from' => $starts[$c], 'currency' => $books[$c]->currency(), 'closed' => $books[$c]->closed, 'percent' => $interests[$c] ?? null, 'shares' => array_map(fn (array $x) => ['from' => $x['from'], 'to' => $x['to'], 'percent' => $x['percent']], $this->shares[$c] ?? [])] + $columns[$c], $ids),
            'lines' => $lines, 'minority' => $minority,
            'matches' => $this->matches, 'quiet' => $this->quiet, 'entries' => $entries, 'problems' => $this->problems, 'notes' => $this->notes,
            'inputs' => $this->inputs + ['members' => $members->map(fn (CompanyGroupMember $m) => [(string) $m->company_id, $m->is_head, $m->from(), $m->to()])->all(), 'setup' => $this->setup->version,
                'interests' => array_map(fn (array $of) => array_map(fn (array $x) => [$x['from'], $x['percent']], $of), $this->shares), 'entries' => array_column($entries, 'id')],
        ];
    }

    /** @param ?string $private ما يُزاد لمن يرى الملّاك */
    private function stop(?string $company, string $why, ?string $private = null): void
    {
        $this->problems[] = ['company' => $company, 'text' => $why, 'private' => $private];
    }

    private function note(?string $company, string $text, ?string $private = null, bool $owners = false): void
    {
        $this->notes[] = ['company' => $company, 'text' => $text, 'private' => $private, 'owners' => $owners];
    }

    /** لا يُفصل هنا شهرٌ عن بعضه: تُنصح بما تقبله الشاشة، أشهرٍ كاملةٍ قبل خروجها أو بعده */
    private function left(string $day): string
    {
        $end = CarbonImmutable::parse($day, 'UTC')->endOfMonth()->toDateString() === $day;
        $on = CarbonImmutable::parse($day, 'UTC')->startOfMonth();
        [$until, $since] = [($end ? $on : $on->subMonth())->format('Y-m'), $on->addMonth()->format('Y-m')];

        return "خرجت من المجموعة في {$day}، ولا يُفصل هنا ما قبل خروجها عمّا بعده" . ($end ? '' : '، فلا تُعدّ قوائمُ ذلك الشهر')
            . '. أعدّ القوائمَ ' . ($until >= substr($this->from, 0, 7) ? "حتى شهر {$until}، أو " : '') . "من شهر {$since}";
    }

    private function round(BigDecimal $v): BigDecimal
    {
        return $v->toScale($this->decimals, RoundingMode::HalfUp);
    }

    private function put(string $line, string $column, BigDecimal $v): void
    {
        $this->cells[$line][$column] = ($this->cells[$line][$column] ?? BigDecimal::zero())->plus($v);
    }

    /**
     * عمودُ شركة: حساباتُها في بنودها مترجمةً. الأصولُ والالتزامات بسعر آخر يوم، وكلُّ إيرادٍ ومصروفٍ بسعر شهره وحدَه
     * (الأصل: Working/Rates)، فما كُسب في يونيو يبقى في يوليو كما كان. وحقوقُ الملكيّة وما كُسب قبل دخولها بما اختارته المجموعة. وفرقُ الترجمة مجموعُ (الرصيد × فرق السعرين) حساباً حساباً.
     *
     * @return array{rates: ?array{closing: string, flow: ?string, equity: string, months: array<string, string>}, known: bool} و`flow` فراغٌ لفترةٍ من أشهر: لكلٍّ منها سعرُه
     */
    private function column(MemberBooks $b, CompanyGroupMember $m, string $start): array
    {
        $c = $b->companyId;
        $currency = $b->currency();
        if ($currency === null || $b->accounts === []) {
            if ($b->stops === []) $this->stop($c, 'لا شيءَ مرحَّلاً في دفترها حتى آخر الفترة');

            return ['rates' => null, 'known' => false];
        }
        try {
            $closing = $this->rates->on($currency, $this->setup->currency, $this->to);
            for ($d = CarbonImmutable::parse($start, 'UTC')->startOfMonth(); $d->toDateString() <= $this->to; $d = $d->addMonth()) $this->flows[$c][$d->format('Y-m')] = $this->flow($currency, $d->format('Y-m'), $m->from());
            $equity = $this->setup->equity_rate === Setups::JOINED ? $this->rates->on($currency, $this->setup->currency, $m->from()) : $closing;
        } catch (MissingExchangeRateException $e) {
            $this->stop($c, "لا سعرَ مسجَّلاً من {$e->from} إلى {$e->to} ليوم {$e->onDay} ولا في الشهر الذي قبله");

            return ['rates' => null, 'known' => false];
        }

        $months = $this->flows[$c];
        $loose = $sums = $results = $unpriced = [];
        $gap = BigDecimal::zero();
        $add = function (string $line, BigDecimal $v, BigDecimal $rate) use (&$sums, &$gap, $closing): void {
            $sums[$line] = ($sums[$line] ?? BigDecimal::zero())->plus($v->multipliedBy($rate));
            $gap = $gap->plus($v->multipliedBy($closing->minus($rate)));
        };
        foreach ($b->accounts as $key => $a) {
            if ($a['kind'] === AccountKinds::OFF_BALANCE) continue;
            $line = $this->lines->of($key, $a['kind']);
            $place = $line === null ? null : $this->lines->place($line);
            if ($line === null || $place === null) $loose[] = trim($a['code'] . ' ' . $a['name']);
            elseif (GroupLines::isResult($place)) $results[$key] = $line;
            else $add($line, $a['opening']->plus($a['movement']), $place === 'equity' ? $equity : $closing);
        }
        if ($loose !== []) {
            $this->stop($c, 'حساباتٌ لا يُعرف بندُها: ' . implode('، ', array_slice($loose, 0, 5)) . (count($loose) > 5 ? ' وغيرُها (' . count($loose) . ')' : ''));

            return ['rates' => null, 'known' => false];
        }
        // ما قبل دخولها، ثم ما بعده وقبل الفترة، ثم الفترةُ مقطوعةً يومَ تغيّرت حصّةُ الأمّ
        $cuts = [$m->from(), $start, ...array_slice(array_column($this->shares[$c] ?? [], 'from'), 1)];
        foreach ($results === [] ? [] : $b->results(array_keys($results), $cuts) as $r) {
            if ($r['piece'] === 0) {
                $add(GroupLines::PRIOR, $r['amount'], $equity);
                continue;
            }
            if ($r['piece'] === 1) {
                if ($r['amount']->isZero()) continue;
                try {
                    $months[$r['month']] ??= $this->flow($currency, $r['month'], $m->from());
                } catch (MissingExchangeRateException) {
                    $unpriced[$r['month']] = $r['month'];
                }
                $add(GroupLines::PRIOR, $r['amount'], $months[$r['month']] ?? $equity);
                continue;
            }
            $add($results[$r['key']], $r['amount'], $months[$r['month']]);
            $n = $r['piece'] - 2;
            $this->earned[$c][$n] = ($this->earned[$c][$n] ?? BigDecimal::zero())->minus($r['amount']->multipliedBy($months[$r['month']]));
        }
        // لا يغيّر صافيَ أصولٍ ولا ربحاً: ينقل بين نتائجِ ما قبل الفترة وفروقِ الترجمة، فيُقال ولا يوقفها
        if ($unpriced !== []) $this->note($c, 'لا سعرَ مسجَّلاً لأيّامٍ من ' . implode('، ', $unpriced) . '، فتُرجم ما كُسب فيها بسعر حقوق الملكيّة، وفرقُه في فروق الترجمة');
        if (in_array(MemberBooks::UNBALANCED, $b->stops, true)) return ['rates' => null, 'known' => false];
        $sums[GroupLines::TRANSLATION] = $gap;
        $left = BigDecimal::zero();
        foreach ($sums as $line => $v) {
            $this->put($line, $c, $r = $this->round($v));
            $left = $left->plus($r);
        }
        $this->put(GroupLines::ROUNDING, $c, $left->negated());

        ksort($months);

        return ['rates' => ['closing' => self::said($closing), 'flow' => count($this->flows[$c]) === 1 ? self::said(array_values($this->flows[$c])[0]) : null, 'equity' => self::said($equity), 'months' => $currency === $this->setup->currency ? [] : array_map(self::said(...), $months)], 'known' => true];
    }

    /** سعرُ ما تحرّك في شهر: من دخولها فيه إن دخلت فيه @throws MissingExchangeRateException */
    private function flow(string $currency, string $month, string $joined): BigDecimal
    {
        $first = $month . '-01';
        $last = min(CarbonImmutable::parse($first, 'UTC')->endOfMonth()->toDateString(), $this->to);

        return $this->setup->flow_rate === Setups::AVERAGE ? $this->rates->average($currency, $this->setup->currency, max($first, $joined), $last) : $this->rates->on($currency, $this->setup->currency, $last);
    }

    private static function said(BigDecimal $v): string
    {
        return (string) $v->strippedOfTrailingZeros();
    }

    // ── ما بين الأعضاء ──

    /**
     * ما في دفتر كلٍّ منهما عن الآخر، بالبندين المتقابلين: أصلٌ عند هذا التزامٌ عند ذاك، وإيرادٌ عند هذا مصروفٌ عند ذاك.
     * يُستبعد ما اتّفقا عليه بقيدٍ متوازن، وما زاد عند أحدهما يبقى في القوائم ويُعرض.
     *
     * @param  list<string>  $ids
     * @param  array<string, MemberBooks>  $books
     * @param  array<string, string>  $starts
     * @param  array<string, array{rates: ?array{closing: string, flow: ?string, equity: string, months: array<string, string>}, known: bool}>  $columns
     */
    private function intercompany(array $ids, array $books, array $starts, array $columns): void
    {
        $who = Contacts::of($ids);
        foreach (Contacts::twice($who) as [$a, $b]) $this->stop($a, 'جهةُ اتصالٍ واحدةٌ قيل إنها هذه الشركةُ وشركةٌ أخرى من المجموعة');
        $names = Contacts::names($ids);
        foreach ($ids as $a) foreach (Contacts::unsure($books[$a]->books->sources, array_diff_key($names, [$a => 1]), $this->to) as $q) {
            $this->stop($a, "في دفترها جهةُ اتصالٍ يشبه اسمُها اسمَ شركةٍ من المجموعة، ولم يُقل أهي هي", "هي «{$q['name']}»");
        }
        $seen = [];
        $of = function (string $a, string $b) use (&$seen, $books, $who, $starts, $columns): array {
            return $seen["$a>$b"] ??= $this->between($books[$a], $who[$b], max($starts[$a], $starts[$b]), $columns[$a]['rates']);
        };
        foreach ($ids as $a) foreach ($ids as $b) {
            if ($a === $b) continue;
            if (array_intersect_key($who[$b], $books[$a]->books->sources->keyBy('connection_id')->all()) === []) $this->quiet[] = [$a, $b];
            foreach (['owed' => [['assets'], ['liabilities']], 'trade' => [['income'], ['cost_of_sales', 'operating_expenses']]] as $what => [$mine, $theirs]) {
                $this->pair($what, $a, $b, array_intersect_key($of($a, $b), $this->placed($mine)), array_intersect_key($of($b, $a), $this->placed($theirs)));
            }
        }
        foreach ($seen as $pair => $amounts) $this->inputs['dealings'][$pair] = array_map(fn (BigDecimal $v) => (string) $v, $amounts);
    }

    /** @param list<string> $places @return array<string, int> */
    private function placed(array $places): array
    {
        return array_fill_keys(array_keys(array_filter($this->lines->all(), fn (array $l) => in_array($l['place'], $places, true))), 1);
    }

    /**
     * @param  array<string, list<int>>  $partners
     * @param  ?array{closing: string, flow: ?string, equity: string, months: array<string, string>}  $rates
     * @return array<string, BigDecimal> بندٌ ⇒ مبلغُه مترجَماً، بترتيب البنود
     */
    private function between(MemberBooks $b, array $partners, string $since, ?array $rates): array
    {
        if ($partners === [] || $rates === null) return [];
        $sums = [];
        foreach ($b->with($partners, $since) as $key => $a) {
            $line = $this->lines->of($key, $a['kind']);
            if ($line === null || ($place = $this->lines->place($line)) === 'equity') continue;
            if (GroupLines::isResult($place)) {
                $v = BigDecimal::zero();
                foreach ($a['months'] as $month => $moved) $v = $v->plus($moved->multipliedBy($this->flows[$b->companyId][$month]));
            } else {
                $v = $a['closing']->multipliedBy($rates['closing']);
            }
            $sums[$line] = ($sums[$line] ?? BigDecimal::zero())->plus($v);
        }
        $out = [];
        foreach (array_keys($this->lines->all()) as $line) if (isset($sums[$line]) && ! ($r = $this->round($sums[$line]))->isZero()) $out[$line] = $r;

        return $out;
    }

    /** @param array<string, BigDecimal> $mine @param array<string, BigDecimal> $theirs */
    private function pair(string $what, string $a, string $b, array $mine, array $theirs): void
    {
        if ($mine === [] && $theirs === []) return;
        $sum = fn (array $of) => array_reduce($of, fn (BigDecimal $s, BigDecimal $v) => $s->plus($v), BigDecimal::zero());
        [$x, $y] = [$sum($mine), $sum($theirs)];
        $agreed = $x->getSign() * $y->getSign() < 0 ? BigDecimal::min($x->abs(), $y->abs()) : BigDecimal::zero();
        $lines = [];
        foreach ([[$a, $mine, $x], [$b, $theirs, $y]] as [$c, $items, $total]) {
            $rest = $agreed;
            foreach ($items as $line => $v) {
                if ($rest->isZero()) break;
                if ($v->getSign() !== $total->getSign()) continue;   // ما يعاكس المجموعَ لا يُستبعد منه شيء
                $take = BigDecimal::min($rest, $v->abs());
                $rest = $rest->minus($take);
                $out = $v->isPositive() ? $take->negated() : $take;
                $this->put($line, 'out', $out);
                $lines[] = ['line' => $line, 'company' => $c, 'amount' => (string) $out];
            }
        }
        $say = fn (BigDecimal $v) => (string) $v->toScale($this->decimals);
        $this->matches[] = ['what' => $what, 'a' => $a, 'b' => $b, 'a_amount' => $say($x), 'b_amount' => $say($y), 'agreed' => $say($agreed), 'left' => $say($x->plus($y)), 'lines' => $lines];
    }

    // ── قيودُ المجموعة ──

    /**
     * الأصل: Working/GroupEntries. القيدُ يُحسب في كلِّ فترةٍ تحويه، ويبقى أثرُه بعدها كما يبقى أثرُ قيدٍ في دفتر: ما مسّ الإيرادَ
     * والمصروفَ يصير من نتائج ما قبل الفترة، وما مسّ الأرصدةَ قائمٌ حتى يُعكس. وما قُطعت فترتُه يوقف القوائمَ باسمه.
     * ويخرج القيدُ مع الشركة التي هو عنها، ولا يعود معها إن عادت: عضويّتُها الثانيةُ لها قيدُها (`Spells`). ولا يُذكر هنا عنوانُه إلا لمن يقرأ القيود: قد يكون فيه اسمُ من لا يصله القارئ.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    private function entries(array $ids, string $head): array
    {
        $out = [];
        $eliminated = [];
        $shared = array_filter($this->shares, fn (array $of) => array_filter($of, fn (array $x) => $x['percent'] !== '100') !== []) !== [];
        $rows = GroupEntry::query()->where('group_id', $this->group->id)->whereNull('withdrawn_at')->whereDate('from_day', '<=', $this->to)->orderBy('created_at')->orderBy('id')->get();
        $spells = new Spells($this->group);
        /** @var GroupEntry $e */
        foreach ($rows as $e) {
            $about = Entries::about($e);
            $here = $spells->still($e, $this->from, $this->to);
            if ($here !== $about && Entries::endsWithout($e, $here)) continue;
            if ($here !== $about) {
                $this->stop(null, 'قيدٌ من قيود المجموعة عن أكثرَ من شركتين، ومنها ما ليس فيها في هذه الفترة أو خرجت وعادت بعده. اسحبه واكتبه لكلِّ شركتين وحدَهما');
                continue;
            }
            $said = "«{$e->title}»";
            $carried = $e->to() !== null && $e->to() < $this->from;
            if (! $carried && $e->to() !== null && ($e->from() < $this->from || $e->to() > $this->to)) {
                $this->stop(null, "قيدٌ من قيود المجموعة لفترة {$e->from()} — {$e->to()}، وبعضُها خارجَ هذه الفترة. أعدّ قوائمَ تحويها كلَّها", $said);
                continue;
            }
            if ($e->currency !== $this->setup->currency) {
                $this->stop(null, "قيدٌ من قيود المجموعة بعملة {$e->currency}، والقوائمُ بعملة {$this->setup->currency}", $said);
                continue;
            }
            $sum = BigDecimal::zero();
            $lines = [];
            $nobody = false;
            foreach ($e->lines as $l) {
                $place = $this->lines->place($l['line']);
                if ($place === null) $this->stop(null, 'قيدٌ من قيود المجموعة في بندٍ لم يعد في إعدادها', $said);
                $nobody = $nobody || ($l['company'] === null && $place !== 'equity');
                if ($carried && GroupLines::isResult($place)) $l['line'] = GroupLines::PRIOR;
                $v = BigDecimal::of($l['debit'])->minus($l['credit']);
                $sum = $sum->plus($v);
                $lines[] = $l;
                $this->put($l['line'], 'entries', $this->round($v));
            }
            if (! $sum->isZero()) $this->stop(null, 'قيدٌ من قيود المجموعة غيرُ متوازن', $said);
            $row = ['id' => (string) $e->id, 'kind' => $e->kind, 'title' => $e->title, 'standing' => $e->to() === null, 'carried' => $carried, 'from' => $e->from(), 'to' => $e->to(), 'subject' => $e->subject_id, 'note' => $e->note, 'document' => $e->document_id, 'made_by' => (string) $e->made_by, 'lines' => $lines];
            // قبل أن يُنقل سطرُ الدخل المحمول إلى الملكيّة
            $falls = Falls::of(['lines' => $e->lines] + $row, $this->lines);
            $this->falls[$row['id']] = $falls ?? [];
            $row['falls'] = $falls === null ? null : Falls::told($falls, $carried);
            if (Falls::isTooLong(['lines' => $e->lines] + $row, $this->lines)) $this->stop(null, 'قيدٌ من قيود المجموعة لا تُبنى عليه: ' . Entries::tooLong(), $said);
            elseif ($shared && ($nobody || ($falls === null && in_array(null, array_column($e->lines, 'company'), true)))) $this->stop(null, 'قيدٌ من قيود المجموعة لا يقول لأيِّ شركةٍ سطرُه، ونصيبُ غير المسيطرين يتبع ذلك. اسحبه واكتبه بشركاته', $said);
            elseif ($shared && $falls === null) $this->stop(null, 'قيدٌ من قيود المجموعة يجمع أكثرَ من أمر، ولا يُعرف من سطوره على أيِّ شركةٍ يقع كلٌّ منها. اسحبه واكتب كلَّ أمرٍ في قيد', $said);
            $out[] = $row;
            if ($e->kind === Entries::INVESTMENT) $eliminated[(string) $e->subject_id] = true;
        }
        foreach ($ids as $c) {
            if ($c === $head) continue;
            $said = $this->setup->investments[$c] ?? null;
            if ($said === null) $this->stop($c, 'لم يُقل في الإعداد: أفي دفاتر من يملكها حسابُ استثمارٍ فيها');
            if ($said === Setups::CARRIED && ! isset($eliminated[$c])) $this->stop($c, 'في دفاتر من يملكها استثمارٌ فيها، ولا قيدَ مجموعةٍ يستبعده مقابلَ حقوق ملكيّتها');
        }

        return $out;
    }

    // ── نصيبُ غير المسيطرين ──

    /**
     * @param  list<string>  $ids
     * @param  array<string, string>  $starts
     * @return array<string, ?string> نسبةُ آخر يوم. وما قبلها في `shares`
     */
    private function interests(string $head, array $ids, array $starts): array
    {
        if ($head === '') return [];
        $this->shares = Interests::over($head, $ids, $starts, $this->from, $this->to);
        $out = [];
        foreach ($this->shares as $c => $of) {
            foreach ($of as $x) if ($x['percent'] === null) $this->stop($c, 'نصيبُ الأمِّ فيها غيرُ معروف', count($of) > 1 ? "من {$x['from']} إلى {$x['to']}: {$x['why']}" : $x['why']);
            $out[$c] = $of[count($of) - 1]['percent'] ?? null;
        }

        return $out;
    }

    /**
     * نصيبُهم من ربح الفترة ومن صافي الأصول، شركةً شركة. والربحُ بالنسبة يومَ كُسب، وصافي الأصول بنسبة آخر يوم. وما تفعله قيودُ
     * المجموعة يقع على من يقوله `Falls`، بقاعدةٍ واحدةٍ للربح ولصافي الأصول، وربحُها بنسبة آخر يومٍ في فترة القيد.
     *
     * @param  list<string>  $ids
     * @param  list<array<string, mixed>>  $entries
     * @return array{profit: string, equity: string, companies: list<array{company: string, percent: string, profit: string, equity: string}>}
     */
    private function minority(string $head, array $ids, array $entries): array
    {
        [$profit, $equity, $rows] = [BigDecimal::zero(), BigDecimal::zero(), []];
        foreach ($ids as $c) {
            if ($c === $head) continue;
            $shares = $this->shares[$c];
            $last = count($shares) - 1;
            [$all, $net] = [BigDecimal::zero(), $this->worth($c, $entries)];
            foreach ($this->cells as $line => $of) if (isset($of[$c]) && GroupLines::isResult($this->lines->place($line))) $all = $all->minus($of[$c]);
            // آخرُ القطع ما بقي من ربح العمود المقرَّب، فلا يضيع فلسٌ بين القطع
            $earned = array_map(fn (int $n) => $this->round($this->earned[$c][$n] ?? BigDecimal::zero()), array_keys($shares));
            $earned[$last] = $all->minus(BigDecimal::sum(BigDecimal::zero(), ...array_slice($earned, 0, $last)));
            foreach ($entries as $e) {
                $falls = $this->falls[$e['id']][$c] ?? null;
                if ($falls !== null && ! $e['carried'] && ! $falls['result']->isZero()) {
                    $n = $last;
                    while ($n > 0 && $e['to'] !== null && $e['to'] < $shares[$n]['from']) $n--;
                    $earned[$n] = $earned[$n]->plus($falls['result']);
                    if ($e['from'] < $shares[$n]['from'] && $n > 0) $this->note($c, 'تغيّرت حصّةُ الأمِّ فيها داخلَ فترة قيدٍ من قيود المجموعة، فحُسب ربحُه بحصّة آخر يومٍ فيها', "«{$e['title']}»", true);
                }
            }
            $others = fn (int $n) => BigDecimal::of(100)->minus((string) $shares[$n]['percent']);
            $part = fn (BigDecimal $v) => $this->round($v->dividedBy(100, 12, RoundingMode::HalfUp));
            $p = $part(array_reduce(array_keys($shares), fn (BigDecimal $s, int $n) => $s->plus($earned[$n]->multipliedBy($others($n))), BigDecimal::zero()));
            $n = $part($net->multipliedBy($others($last)));
            $rows[] = ['company' => $c, 'percent' => self::said($others($last)), 'profit' => (string) $p, 'equity' => (string) $n];
            $profit = $profit->plus($p);
            $equity = $equity->plus($n);
        }

        return ['profit' => (string) $this->round($profit), 'equity' => (string) $this->round($equity), 'companies' => $rows];
    }

    /** صافي أصول شركةٍ في القوائم: دفترُها وما يقع عليها من القيود @param list<array<string, mixed>> $entries */
    private function worth(string $c, array $entries): BigDecimal
    {
        $net = $this->balances(fn (array $of) => $of[$c] ?? null);
        foreach ($entries as $e) $net = $net->plus($this->falls[$e['id']][$c]['worth'] ?? 0);

        return $net;
    }

    /** أصولٌ ناقصَ التزامات @param callable(array<string, BigDecimal>): ?BigDecimal $of من خلايا السطر */
    private function balances(callable $of): BigDecimal
    {
        $net = BigDecimal::zero();
        foreach ($this->cells as $line => $cells) if (GroupLines::isBalance($this->lines->place($line))) $net = $net->plus($of($cells) ?? 0);

        return $net;
    }

    /**
     * البرهانُ بعد القيود كلِّها: الأصولُ ناقصَ الالتزامات = حقوقُ الملكيّة = نصيبُ ملّاك الأمِّ + نصيبُ غيرهم. ونصيبُ ملّاك الأمِّ يُجمع هنا
     * شركةً شركة ولا يُؤخذ بالطرح: قيدٌ لم يقع كلُّه على أحد يُكشف. وما زاد في قيد الاستثمار (الشهرةُ) للمجموعة وحدَها.
     *
     * @param  list<string>  $ids
     * @param  list<array<string, mixed>>  $entries
     * @param  array{profit: string, equity: string, companies: list<array{company: string, percent: string, profit: string, equity: string}>}  $minority
     */
    private function isWhole(array $ids, array $entries, array $minority): bool
    {
        $all = fn (array $of) => BigDecimal::sum(BigDecimal::zero(), ...array_values($of));
        $net = $this->balances($all);
        $equity = BigDecimal::zero();
        foreach ($this->cells as $line => $of) if (! GroupLines::isBalance($this->lines->place($line))) $equity = $equity->minus($all($of));
        $others = array_column($minority['companies'], 'equity', 'company');
        $owners = $this->balances(fn (array $of) => $of['out'] ?? null);
        foreach ($ids as $c) $owners = $owners->plus($this->worth($c, $entries))->minus($others[$c] ?? 0);
        $shared = array_filter($others, fn (string $v) => ! BigDecimal::of($v)->isZero()) !== [];
        foreach ($entries as $e) {
            $moved = BigDecimal::zero();
            foreach ($e['lines'] as $l) if (GroupLines::isBalance($this->lines->place($l['line']))) $moved = $moved->plus($l['debit'])->minus($l['credit']);
            // ومجموعةٌ لا نصيبَ فيها لغيرهم: ما لم يُسمَّ صاحبُه لهم
            if ($e['kind'] === Entries::INVESTMENT || ! $shared) foreach ($ids as $c) $moved = $moved->minus($this->falls[$e['id']][$c]['worth'] ?? 0);
            if ($e['kind'] === Entries::INVESTMENT || ! $shared) $owners = $owners->plus($moved);
        }

        return $net->isEqualTo($equity) && $net->isEqualTo($owners->plus($minority['equity']));
    }

    /** @return list<array{key: string, label: string, place: string, cells: array<string, string>, total: ?string}> */
    private function lines(): array
    {
        $out = [];
        foreach ($this->lines->all() as $key => $l) {
            $cells = array_filter($this->cells[$key] ?? [], fn (BigDecimal $v) => ! $v->isZero());
            if ($cells === []) continue;
            $total = array_reduce($cells, fn (BigDecimal $s, BigDecimal $v) => $s->plus($v), BigDecimal::zero());
            $out[] = $l + ['cells' => array_map(fn (BigDecimal $v) => (string) $this->round($v), $cells), 'total' => $this->problems === [] ? (string) $this->round($total) : null];
        }

        return $out;
    }
}
