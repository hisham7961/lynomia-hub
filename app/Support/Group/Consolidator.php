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
            $c = (string) $m->company_id;
            if ($m->to() !== null && $m->to() < $this->to) $this->stop($c, "خرجت من المجموعة في {$m->to()}، وما بعد خروجها لا يُفصل هنا. أعدّ القوائمَ حتى نهاية شهر خروجها أو من بعده");
            if (isset($starts[$c])) continue;   // خرجت وعادت: قيل فوقَه
            $starts[$c] = max($this->from, $m->from());
            $b = $books[$c] = new MemberBooks($c, $starts[$c], $this->to);
            foreach ($b->stops as $why) $this->stop($c, $why);
            $columns[$c] = $this->column($b, $m, $starts[$c]);
            $this->inputs['books'][$c] = $b->print();
            $this->inputs['rates'][$c] = $columns[$c]['rates'];
        }
        $this->intercompany($ids, $books, $starts, $columns);
        $entries = $this->entries($ids, $head);
        $interests = $this->interests($head, $ids);
        $lines = $this->lines();

        return [
            'period' => ['from' => $this->from, 'to' => $this->to], 'currency' => $this->setup->currency, 'decimals' => $this->decimals,
            'setup' => ['version' => $this->setup->version, 'flow_rate' => $this->setup->flow_rate, 'equity_rate' => $this->setup->equity_rate, 'basis' => $this->setup->basis],
            'members' => array_map(fn (string $c) => ['company' => $c, 'head' => $c === $head, 'from' => $starts[$c], 'currency' => $books[$c]->currency(), 'closed' => $books[$c]->closed, 'percent' => $interests[$c]['percent'] ?? null] + $columns[$c], $ids),
            'lines' => $lines, 'minority' => $this->problems === [] ? $this->minority($head, $ids, $interests, $entries) : null,
            'matches' => $this->matches, 'quiet' => $this->quiet, 'entries' => $entries, 'problems' => $this->problems,
            'inputs' => $this->inputs + ['members' => $members->map(fn (CompanyGroupMember $m) => [(string) $m->company_id, $m->is_head, $m->from(), $m->to()])->all(), 'setup' => $this->setup->version,
                'interests' => array_map(fn (array $i) => $i['percent'], $interests), 'entries' => array_column($entries, 'id')],
        ];
    }

    /** @param ?string $private ما يُزاد لمن يرى الملّاك */
    private function stop(?string $company, string $why, ?string $private = null): void
    {
        $this->problems[] = ['company' => $company, 'text' => $why, 'private' => $private];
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
     * عمودُ شركة: حساباتُها في بنودها مترجمةً. الأصولُ والالتزامات بسعر آخر يوم، وما تحرّك من إيرادٍ ومصروفٍ بسعر الفترة،
     * وحقوقُ الملكيّة ونتائجُ ما قبلها بما اختارته المجموعة. وفرقُ الترجمة مجموعُ (الرصيد × فرق السعرين) حساباً حساباً.
     *
     * @return array{rates: ?array{closing: string, flow: string, equity: string}, known: bool}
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
            $flow = $this->setup->flow_rate === Setups::AVERAGE ? $this->rates->average($currency, $this->setup->currency, $start, $this->to) : $closing;
            $equity = $this->setup->equity_rate === Setups::JOINED ? $this->rates->on($currency, $this->setup->currency, $m->from()) : $closing;
        } catch (MissingExchangeRateException $e) {
            $this->stop($c, "لا سعرَ مسجَّلاً من {$e->from} إلى {$e->to} ليوم {$e->onDay} ولا في الشهر الذي قبله");

            return ['rates' => null, 'known' => false];
        }

        $loose = [];
        $sums = [];
        $gap = BigDecimal::zero();
        $add = function (string $line, BigDecimal $v, BigDecimal $rate) use (&$sums, &$gap, $closing): void {
            $sums[$line] = ($sums[$line] ?? BigDecimal::zero())->plus($v->multipliedBy($rate));
            $gap = $gap->plus($v->multipliedBy($closing->minus($rate)));
        };
        foreach ($b->accounts as $key => $a) {
            if ($a['kind'] === AccountKinds::OFF_BALANCE) continue;
            $line = $this->lines->of($key, $a['kind']);
            $place = $line === null ? null : $this->lines->place($line);
            if ($line === null || $place === null) {
                $loose[] = trim($a['code'] . ' ' . $a['name']);
            } elseif (GroupLines::isResult($place)) {
                $add($line, $a['movement'], $flow);
                $add(GroupLines::PRIOR, $a['opening'], $equity);
            } else {
                $add($line, $a['opening']->plus($a['movement']), $place === 'equity' ? $equity : $closing);
            }
        }
        if ($loose !== []) {
            $this->stop($c, 'حساباتٌ لا يُعرف بندُها: ' . implode('، ', array_slice($loose, 0, 5)) . (count($loose) > 5 ? ' وغيرُها (' . count($loose) . ')' : ''));

            return ['rates' => null, 'known' => false];
        }
        if (in_array(MemberBooks::UNBALANCED, $b->stops, true)) return ['rates' => null, 'known' => false];
        $sums[GroupLines::TRANSLATION] = $gap;
        $left = BigDecimal::zero();
        foreach ($sums as $line => $v) {
            $this->put($line, $c, $r = $this->round($v));
            $left = $left->plus($r);
        }
        $this->put(GroupLines::ROUNDING, $c, $left->negated());

        return ['rates' => ['closing' => self::said($closing), 'flow' => self::said($flow), 'equity' => self::said($equity)], 'known' => true];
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
     * @param  array<string, array{rates: ?array{closing: string, flow: string, equity: string}, known: bool}>  $columns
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
     * @param  ?array{closing: string, flow: string, equity: string}  $rates
     * @return array<string, BigDecimal> بندٌ ⇒ مبلغُه مترجَماً، بترتيب البنود
     */
    private function between(MemberBooks $b, array $partners, string $since, ?array $rates): array
    {
        if ($partners === [] || $rates === null) return [];
        $sums = [];
        foreach ($b->with($partners, $since) as $key => $a) {
            $line = $this->lines->of($key, $a['kind']);
            if ($line === null || ($place = $this->lines->place($line)) === 'equity') continue;
            $v = GroupLines::isResult($place) ? $a['movement']->multipliedBy($rates['flow']) : $a['closing']->multipliedBy($rates['closing']);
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

    /** @param list<string> $ids @return list<array<string, mixed>> */
    private function entries(array $ids, string $head): array
    {
        $out = [];
        $eliminated = [];
        $rows = GroupEntry::query()->where('group_id', $this->group->id)->whereNull('withdrawn_at')->orderBy('created_at')->orderBy('id')->get();
        /** @var GroupEntry $e */
        foreach ($rows as $e) {
            if ($e->to() === null ? $e->from() > $this->to : ($e->from() !== $this->from || $e->to() !== $this->to)) continue;
            $row = ['id' => (string) $e->id, 'kind' => $e->kind, 'title' => $e->title, 'standing' => $e->to() === null, 'subject' => $e->subject_id, 'note' => $e->note, 'document' => $e->document_id, 'made_by' => (string) $e->made_by, 'lines' => $e->lines];
            $out[] = $row;
            if ($e->currency !== $this->setup->currency) {
                $this->stop(null, "قيدُ المجموعة «{$e->title}» بعملة {$e->currency}، والقوائمُ بعملة {$this->setup->currency}");
                continue;
            }
            $sum = BigDecimal::zero();
            foreach ($e->lines as $l) {
                if ($this->lines->place($l['line']) === null) $this->stop(null, "قيدُ المجموعة «{$e->title}» في بندٍ لم يعد في إعدادها");
                if ($l['company'] !== null && ! in_array($l['company'], $ids, true)) $this->stop(null, "قيدُ المجموعة «{$e->title}» يذكر شركةً ليست فيها في هذه الفترة");
                $v = BigDecimal::of($l['debit'])->minus($l['credit']);
                $sum = $sum->plus($v);
                $this->put($l['line'], 'entries', $this->round($v));
            }
            if (! $sum->isZero()) $this->stop(null, "قيدُ المجموعة «{$e->title}» غيرُ متوازن");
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

    /** @param list<string> $ids @return array<string, array{percent: ?string, why: ?string}> */
    private function interests(string $head, array $ids): array
    {
        if ($head === '') return [];
        $all = (new Interests($head, $ids, $this->to))->all();
        foreach ($all as $c => $i) if ($i['percent'] === null) $this->stop($c, 'نصيبُ الأمِّ فيها غيرُ معروف', $i['why']);

        return $all;
    }

    /**
     * نصيبُهم من ربح الفترة ومن صافي الأصول، شركةً شركة. وقيودُ المجموعة التي تخصّ شركةً تدخل أساسَها؛ وقيدُ الاستثمار يُنقص
     * أصلَ من يحمله، ولا يمسّ حقوقَ ملكيّة المستثمَر فيها: نصيبُهم منها قائم.
     *
     * @param  list<string>  $ids
     * @param  array<string, array{percent: ?string, why: ?string}>  $interests
     * @param  list<array<string, mixed>>  $entries
     * @return array{profit: string, equity: string, companies: list<array{company: string, percent: string, profit: string, equity: string}>}
     */
    private function minority(string $head, array $ids, array $interests, array $entries): array
    {
        [$profit, $equity, $rows] = [BigDecimal::zero(), BigDecimal::zero(), []];
        foreach ($ids as $c) {
            if ($c === $head) continue;
            [$earned, $net] = [BigDecimal::zero(), BigDecimal::zero()];
            foreach ($this->cells as $line => $of) {
                if (! isset($of[$c])) continue;
                if (GroupLines::isResult($this->lines->place($line))) $earned = $earned->minus($of[$c]);
                if (GroupLines::isBalance($this->lines->place($line))) $net = $net->plus($of[$c]);
            }
            foreach ($entries as $e) foreach ($e['lines'] as $l) {
                if ($l['company'] !== $c) continue;
                $v = BigDecimal::of($l['debit'])->minus($l['credit']);
                if (GroupLines::isResult($this->lines->place($l['line']))) $earned = $earned->minus($v);
                if (GroupLines::isBalance($this->lines->place($l['line']))) $net = $net->plus($v);
            }
            $others = BigDecimal::of(100)->minus((string) $interests[$c]['percent']);
            $of = fn (BigDecimal $v) => $this->round($v->multipliedBy($others)->dividedBy(100, 12, RoundingMode::HalfUp));
            $rows[] = ['company' => $c, 'percent' => self::said($others), 'profit' => (string) ($p = $of($earned)), 'equity' => (string) ($n = $of($net))];
            $profit = $profit->plus($p);
            $equity = $equity->plus($n);
        }

        return ['profit' => (string) $this->round($profit), 'equity' => (string) $this->round($equity), 'companies' => $rows];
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
