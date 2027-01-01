<?php

namespace App\Support\Fabric\Identity;

use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\FabricEntityChange;
use App\Models\Fabric\FabricEntityLink;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Intake\Reads;
use App\Support\Fabric\Intake\Tables;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * **أيُّ الأشياء واحد؟** يسأل القواعد، فيربط ما هي متيقّنةٌ منه، ويسأل عمّا هو محتمل، ويسحب سؤالاً لم يعد له ما يقوله.
 *
 * الرابطُ لا يدمج: كلُّ صفٍّ يبقى حيث قيل، وما في أودو يُشار إلى رقمه فيه. والظنُّ لا يُحسب حتى يؤكّده شخص. ولا يقف
 * الأثقلُ: كلُّ دفعةٍ معاملةٌ وحدها ينتظرها من يقرّر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Matcher.php. والفرقُ: لا شيءَ هنا لمفتاحٍ لم يوجد له
 * ثانٍ، فطلبٌ بلا أمرٍ في أودو لا صفَّ له.
 */
final class Matcher
{
    private const PAIRS = 500;

    /** أسئلةُ التشابه بالاسم المفتوحةُ معاً: من يُسأل عن ألفٍ لا يجيب عن واحد. والأشبهُ أوّلاً */
    private const NAMES_ASKED = 200;

    /** ما يُنظر فيما جدّ منه وحدَه كلَّ ساعة */
    public const OFTEN = ['order', 'transfer'];

    public function __construct(private readonly Told $told, private readonly Rules $rules, private readonly Lapsed $lapsed, private readonly Worth $worth, private readonly Tables $tables, private readonly Transfers $transfers) {}

    /** شركاتٌ قدرتُها مفعَّلةٌ وقال مصدرٌ لها طلباً أو صنفاً أو تحويلاً @return list<string> */
    public static function due(): array
    {
        $on = FactScope::isReady() ? CompanyFeatures::onlyEnabled(FactScope::FEATURE) : [];

        return $on === [] ? [] : DB::table('connect_sources as s')->join('fabric_turns as t', 't.connect_source_id', '=', 's.id')->whereIn('s.company_id', $on)->whereIn('t.dataset', ['orders', 'listings', 'payouts'])
            ->distinct()->orderBy('s.company_id')->pluck('s.company_id')->map('strval')->all();
    }

    /**
     * @param  ?CarbonImmutable  $since  ما جدّ بعدها وحده (`OFTEN`). وبلاها يُنظر في الكلّ ويُفكّ ما ذهب دليلُه
     * @param  ?float  $until  لحظةٌ (`microtime`) يقف عندها
     */
    public function propose(string $company, string $kind, ?CarbonImmutable $since = null, ?float $until = null): Proposed
    {
        if (! isset(FabricEntity::KINDS[$kind])) throw new InvalidArgumentException("لا أشياءَ من نوع «{$kind}»");
        $done = new Proposed;
        if (! FactScope::isOn($company) || ($since !== null && ! in_array($kind, self::OFTEN, true))) return $done;
        if ($since !== null && $kind === 'transfer' && ! $this->transfers->isAnyNew($company, $since->utc()->format(Reads::MOMENT))) return $done;
        $this->told->afresh();
        $products = $kind === 'product' ? $this->told->products($company) : [];
        $said = fn (array $refs): array => match ($kind) {
            'order' => $this->told->ordersOf($company, $refs),
            'product' => array_intersect_key($products, array_flip($refs)),
            'transfer' => $this->transfers->of($company, $refs),
            default => [],
        };
        $pairs = $kind === 'customer' ? $this->customers($company) : [];

        if ($since === null) {
            $done->let = $kind === 'customer' ? $this->letCustomersGo($company, $pairs) : $this->lapsed->letGo($company, $kind, function (array $refs) use ($company, $kind, $said): array {
                $its = $said($refs);

                $not = array_values(array_diff($refs, array_keys($its)));

                return [$its, $kind === 'transfer' ? $this->transfers->gone($company, $not) : $this->told->gone($company, $kind, $not)];
            }, $until);
        }
        // ما لم يعد له ما يقوله يُسحب أوّلاً، فيُسأل عنه بدليله الجديد إن كان
        if ($since === null && $kind !== 'customer') $done->withdrawn = $this->withdraw($company, $kind, $said);
        $batches = match ($kind) {
            'order' => $this->orders($company, $since),
            'product' => $this->products($company, $products),
            'transfer' => $this->transfers->pairs($company),
            default => array_chunk($pairs, self::PAIRS),
        };
        foreach ($batches as $batch) {
            if ($batch !== []) $done->and(Turn::take($this->tables, $company, $kind, fn (): array => $this->carryOut($company, $kind, $batch)));
            if ($until !== null && microtime(true) >= $until) {
                $done->isWhole = false;

                return $done;
            }
        }
        $this->worth->again($company, $kind);

        return $done;
    }

    // ── ما يُقارَن، دفعةً دفعة ──

    /** @return Generator<int, list<Pair>> */
    private function orders(string $company, ?CarbonImmutable $since): Generator
    {
        $from = $since?->utc()->format(Reads::MOMENT);
        foreach ($from === null ? $this->told->numbersInBooks($company) : $this->told->numbersSince($company, $from) as $numbers) yield $this->rules->namedOrders($this->told->ordersNumbered($company, $numbers));
        // من يسمّي طلباً عند سوقٍ آخرَ قليل، ويُعدّ كلُّ من يسمّي الرقمَ ولو سمّاه قديماً
        foreach (array_chunk($this->told->ordersNaming($company), 200, true) as $naming) yield $this->rules->marketplace($naming, $this->told->ordersCalled($company, array_map(strval(...), array_keys($naming))));
    }

    /**
     * @param  array<string, Said>  $said
     * @return Generator<int, list<Pair>>
     */
    private function products(string $company, array $said): Generator
    {
        $pairs = $this->rules->sameCodes($said);
        // من يلتقون في صنفٍ واحدٍ يُنظر فيهم معاً، ولو جمعهم رمزان
        $of = [];
        $top = static function (string $ref) use (&$of): string {
            while (($of[$ref] ??= $ref) !== $ref) $ref = $of[$ref] = $of[$of[$ref]];

            return $ref;
        };
        foreach ($pairs as $pair) $of[$top($pair->b->ref)] = $top($pair->a->ref);
        $together = [];
        foreach ($pairs as $pair) $together[$top($pair->a->ref)][] = $pair;
        $batch = [];
        foreach ($together as $some) {
            array_push($batch, ...$some);
            if (count($batch) < self::PAIRS) continue;
            yield $batch;
            $batch = [];
        }
        yield $batch;

        $settled = $this->settled($company);
        foreach ($pairs as $pair) if ($pair->sureness === Pair::CERTAIN) $settled[$pair->a->ref] = $settled[$pair->b->ref] = true;
        $room = self::NAMES_ASKED - DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', 'product')->where('state', FabricEntityLink::PROPOSED)->whereNull('valid_to')->where('rule', 'like_name')->count();
        if ($room <= 0) return;
        $alike = $this->rules->likeNames($said, $settled, BusinessDate::today());
        usort($alike, static fn (Pair $a, Pair $b): int => [Pair::RANK[$a->sureness], -(int) $a->evidence[0]['percent']] <=> [Pair::RANK[$b->sureness], -(int) $b->evidence[0]['percent']]);
        yield array_slice($alike, 0, $room);
    }

    /** @return list<Pair> */
    private function customers(string $company): array
    {
        return $this->told->hasBooks($company) ? $this->rules->sameOrders($this->told->customersOfLinkedOrders($company)) : [];
    }

    /** أصنافٌ تقوم على شيءٍ مع غيرها @return array<string, true> */
    private function settled(string $company): array
    {
        $of = [];
        foreach (DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', 'product')->whereNotNull('live_key')->orderBy('id')->select(['id', 'fabric_entity_id', 'origin', 'key'])->lazyById(2000) as $row) $of[(int) $row->fabric_entity_id][] = "{$row->origin}|{$row->key}";

        return array_fill_keys(array_merge([], ...array_values(array_filter($of, static fn (array $its): bool => count($its) > 1))), true);
    }

    // ── ما يُكتب، والدورُ مأخوذ ──

    /**
     * @param  list<Pair>  $pairs
     * @return array{0: int, 1: int, 2: int} ما رُبط، وما صار جزءاً من غيره، وما سُئل عنه
     */
    private function carryOut(string $company, string $kind, array $pairs): array
    {
        // المعاملةُ قد تُعاد من أوّلها
        $pairs = array_map(static fn (Pair $pair): Pair => clone $pair, $pairs);
        $this->hang($company, $kind, $pairs);
        // ما يقول غيرَ ما كان يقوله ينتظر الليل: تُفكّ روابطُه أوّلاً
        $waits = static fn (Said $one): bool => $one->was !== null && $one->was !== $one->mark;
        $pairs = array_values(array_filter($pairs, static fn (Pair $pair): bool => ($pair->a->thing === null || $pair->a->thing !== $pair->b->thing) && ! $waits($pair->a) && ! $waits($pair->b)));
        if ($pairs === []) return [0, 0, 0];
        $refused = $this->refused($company, $kind);
        $pairs = $this->rules->askNobodyTwice($pairs, $refused);
        [$linked, $joined] = $this->link($company, $kind, $pairs, $refused);

        return [$linked, $joined, $this->ask($company, $kind, $pairs)];
    }

    /** على أيِّ شيءٍ يقوم كلٌّ منها الآن @param list<Pair> $pairs */
    private function hang(string $company, string $kind, array $pairs): void
    {
        $said = [];
        foreach ($pairs as $pair) foreach ([$pair->a, $pair->b] as $one) {
            $one->thing = $one->link = $one->was = null;
            $said[$one->origin][$one->key][] = $one;
        }
        foreach ($said as $origin => $its) {
            foreach (array_chunk(array_map(strval(...), array_keys($its)), 1000) as $keys) {
                foreach (DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('origin', $origin)->whereIn('live_key', $keys)->get(['id', 'key', 'fabric_entity_id', 'mark']) as $row) {
                    foreach ($its[$row->key] ?? [] as $one) [$one->thing, $one->link, $one->was] = [(int) $row->fabric_entity_id, (int) $row->id, (string) $row->mark];
                }
            }
        }
    }

    /** @return array<string, list<array{mark: string, told: array<string, string>}>> ما قال فيه أحدٌ «لا»، بالمفتاح */
    private function refused(string $company, string $kind): array
    {
        $refused = [];
        foreach (DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('state', FabricEntityLink::REJECTED)->whereNull('valid_to')->orderBy('id')->get(['origin', 'key', 'mark', 'told']) as $row) {
            $refused["{$row->origin}|{$row->key}"][] = ['mark' => (string) $row->mark, 'told' => array_map(strval(...), (array) json_decode($row->told, true))];
        }

        return $refused;
    }

    /**
     * ما القواعدُ متيقّنةٌ منه. ما لا يقوم على شيءٍ يذهب إلى شيء الآخر، وشيئان قائمان يصيران أقدمَهما، إلا أن يجتمع اثنان من
     * أصلٍ واحدٍ أو يكون أحدٌ قال إنهما ليسا واحداً: عندها سؤال.
     *
     * @param  list<Pair>  $pairs
     * @param  array<string, list<array{mark: string, told: array<string, string>}>>  $refused
     * @return array{0: int, 1: int}
     */
    private function link(string $company, string $kind, array $pairs, array $refused): array
    {
        $certain = array_values(array_filter($pairs, static fn (Pair $pair): bool => $pair->sureness === Pair::CERTAIN));
        if ($certain === []) return [0, 0];

        $sets = new Sets;
        $said = $things = [];
        foreach ($certain as $pair) foreach ([$pair->a, $pair->b] as $one) {
            $said[$one->ref] ??= $one;
            if ($one->thing !== null) $things[$one->thing] = true;
        }
        array_map($sets->key(...), array_values($said));
        foreach (array_chunk(array_keys($things), 1000) as $some) {
            foreach (Hands::rows($company, static fn (Builder $q) => $q->whereIn('fabric_entity_id', $some)->where('state', FabricEntityLink::LINKED)) as $row) $sets->standing((int) $row->fabric_entity_id, Hands::ref($row), $row->origin);
        }
        foreach ($refused as $ref => $its) foreach ($its as $no) $sets->keepApart($ref, array_map(strval(...), array_keys($no['told'])));

        $why = $told = [];
        foreach ($certain as $pair) {
            $came = $sets->join($pair->a->ref, $pair->b->ref);
            if ($came === Sets::TWO_OF_ONE || $came === Sets::KEPT_APART) {
                $pair->doubt($came === Sets::TWO_OF_ONE ? 'two_in_one_origin' : 'refused_before');
                continue;
            }
            // لماذا يقوم كلٌّ منهما هناك: أوّلُ ما جاء به. وكلُّ ما وُجد به: يبقى الرابطُ ما بقي واحدٌ منها
            if ($came === Sets::JOINED) foreach ([$pair->a, $pair->b] as $one) $why[$one->ref] ??= $pair;
            $told[$pair->a->ref][$pair->b->ref] = $pair->b->mark;
            $told[$pair->b->ref][$pair->a->ref] = $pair->a->mark;
        }

        $all = array_values(array_filter($sets->all(), static fn (array $set): bool => count($set['things']) > 1 || (count($set['keys']) + count($set['things']) > 1 && array_filter($set['keys'], static fn (string $ref): bool => $said[$ref]->link === null) !== [])));
        $made = Hands::makeMany($company, $kind, count(array_filter($all, static fn (array $set): bool => $set['things'] === [])));
        $rows = $grew = [];
        $joined = 0;
        foreach ($all as ['keys' => $keys, 'things' => $its]) {
            $stays = $its[0] ?? array_shift($made);
            foreach (array_slice($its, 1) as $goes) {
                $this->joinByRule($company, $kind, $goes, $stays, $certain, $said, $told);
                $joined++;
            }
            $new = array_values(array_filter($keys, static fn (string $ref): bool => $said[$ref]->link === null));
            foreach ($new as $ref) $rows[] = $this->row($company, $kind, $stays, $said[$ref], FabricEntityLink::LINKED, $why[$ref] ?? null, $told[$ref] ?? []);
            foreach ($keys as $ref) $said[$ref]->thing = $stays;
            if ($its !== [] && $new !== []) $grew[] = $stays;
        }
        Hands::beginAll($rows);
        // ما كان يُسأل عنه وقام الآن عليه
        foreach ($grew as $thing) Hands::settle($company, $thing);
        Hands::moved($company, $grew);
        $linked = count($rows);
        // من قام في الدفعة على شيءٍ يعرفه كلُّ زوجٍ فيها
        foreach ($pairs as $pair) foreach ([$pair->a, $pair->b] as $one) if (isset($said[$one->ref])) $one->thing = $said[$one->ref]->thing;

        return [$linked, $joined];
    }

    /**
     * @param  list<Pair>  $pairs
     * @param  array<string, Said>  $said
     * @param  array<string, array<string, string>>  $told
     */
    private function joinByRule(string $company, string $kind, int $goes, int $stays, array $pairs, array $said, array $told): void
    {
        $by = null;
        foreach ($pairs as $pair) if ($pair->sureness === Pair::CERTAIN && ($said[$pair->a->ref]->thing === $goes) !== ($said[$pair->b->ref]->thing === $goes)) $by ??= $pair;
        $how = $by === null ? ['way' => 'number', 'rule' => 'first_told', 'rule_version' => 1, 'sureness' => Pair::CERTAIN, 'evidence' => '[]', 'against' => '[]']
            : ['way' => $by->way, 'rule' => $by->rule, 'rule_version' => Rules::VERSIONS[$by->rule], 'sureness' => $by->sureness, 'evidence' => Tables::json($by->evidence), 'against' => Tables::json($by->against)];
        $change = Hands::join($company, $kind, $goes, $stays, $how, FabricEntityChange::JOIN, 'rule:' . $how['rule'], null);
        // وما وُجد به كلٌّ منها يُزاد إلى ما كان
        foreach (Hands::linked($company, $stays) as $row) {
            if (! in_array((int) $row->id, $change->begun, true) || ! isset($told[Hands::ref($row)])) continue;
            DB::table('fabric_entity_links')->where('company_id', $company)->where('id', $row->id)->update(['told' => Tables::json((object) ($told[Hands::ref($row)] + (array) json_decode($row->told, true)))]);
        }
    }

    /**
     * ما هو محتملٌ أو ممكنٌ يُسأل عنه، مرّةً لكلِّ اثنين وبأوثق ما وُجد.
     *
     * @param  list<Pair>  $pairs
     */
    private function ask(string $company, string $kind, array $pairs): int
    {
        $asks = [];
        foreach ($pairs as $at => $pair) {
            if ($pair->sureness === Pair::CERTAIN || ($pair->a->thing !== null && $pair->a->thing === $pair->b->thing)) continue;
            // السؤالُ على الذي قام قبل الآخر، ومن لا شيءَ لهما فعلى ما في المتجر
            $isA = $pair->b->thing === null ? ($pair->a->thing !== null || $pair->a->source() !== null) : $pair->a->thing !== null && $pair->a->thing < $pair->b->thing;
            [$stays, $other] = $isA ? [$pair->a, $pair->b] : [$pair->b, $pair->a];
            $two = [$stays->thing ?? $stays->ref, $other->thing ?? $other->ref];
            usort($two, static fn (int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));
            $rank = [Pair::RANK[$pair->sureness], count($pair->against), $at];
            $between = implode(' ', $two);
            if (! isset($asks[$between]) || $rank < $asks[$between]['rank']) $asks[$between] = ['pair' => $pair, 'stays' => $stays, 'other' => $other, 'rank' => $rank];
        }
        if ($asks === []) return 0;
        $open = $this->open($company, $kind, $asks);
        [$asked, $changed] = [0, []];
        foreach ($asks as ['pair' => $pair, 'stays' => $stays, 'other' => $other]) {
            $question = $stays->thing === null ? null : ($open["{$stays->thing} {$other->ref}"] ?? ($other->thing === null ? null : ($open["{$stays->thing} e{$other->thing}"] ?? $open["{$other->thing} e{$stays->thing}"] ?? null)));
            [$evidence, $against] = $pair->saidBy($stays);
            if ($question !== null) {
                // السؤالُ نفسُه بدليلٍ تغيّر: من قرأه قبل الآن يقرؤه ثانية
                $isSame = Hands::ref($question) === $other->ref && (int) $question->fabric_entity_id === $stays->thing;
                $told = [$stays->ref => $stays->mark];
                if ($isSame && ([$question->sureness, $question->rule, $question->mark] !== [$pair->sureness, $pair->rule, $other->mark] || json_decode($question->told, true) != $told || json_decode($question->evidence, true) != $evidence || json_decode($question->against, true) != $against)) {
                    DB::table('fabric_entity_links')->where('company_id', $company)->where('id', $question->id)->update(['way' => $pair->way, 'rule' => $pair->rule, 'rule_version' => Rules::VERSIONS[$pair->rule], 'sureness' => $pair->sureness,
                        'evidence' => Tables::json($evidence), 'against' => Tables::json($against), 'mark' => $other->mark, 'told' => Tables::json($told)]);
                    $changed[] = $stays->thing;
                }
                continue;
            }
            if ($stays->thing === null) {
                $stays->thing = Hands::make($company, $kind);
                Hands::begin([$this->row($company, $kind, $stays->thing, $stays, FabricEntityLink::LINKED, null, [])]);
                foreach ($pairs as $same) foreach ([$same->a, $same->b] as $one) if ($one->ref === $stays->ref) $one->thing = $stays->thing;
            }
            Hands::begin([['evidence' => Tables::json($evidence), 'against' => Tables::json($against)] + $this->row($company, $kind, $stays->thing, $other, FabricEntityLink::PROPOSED, $pair, [$stays->ref => $stays->mark])]);
            $asked++;
        }
        Hands::moved($company, $changed);

        return $asked;
    }

    /**
     * الأسئلةُ القائمةُ عن هذه الأشياء، بالشيء والمفتاح، وبالشيئين حيث يقوم المفتاحُ على شيء.
     *
     * @param  array<string, array{pair: Pair, stays: Said, other: Said, rank: list<int>}>  $asks
     * @return array<string, stdClass>
     */
    private function open(string $company, string $kind, array $asks): array
    {
        $things = [];
        foreach ($asks as $one) foreach ([$one['stays']->thing, $one['other']->thing] as $thing) if ($thing !== null) $things[$thing] = true;
        $rows = [];
        foreach (array_chunk(array_keys($things), 1000) as $some) array_push($rows, ...Hands::rows($company, static fn (Builder $q) => $q->whereIn('fabric_entity_id', $some)->where('state', FabricEntityLink::PROPOSED)));
        $held = [];
        $by = [];
        foreach ($rows as $row) $by[$row->origin][] = (string) $row->key;
        foreach ($by as $origin => $keys) foreach (array_chunk(array_values(array_unique($keys)), 1000) as $some) {
            foreach (DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->where('origin', $origin)->whereIn('live_key', $some)->get(['key', 'fabric_entity_id']) as $one) $held["{$origin}|{$one->key}"] = (int) $one->fabric_entity_id;
        }
        $open = [];
        foreach ($rows as $row) {
            $ref = Hands::ref($row);
            $open["{$row->fabric_entity_id} {$ref}"] = $row;
            if (isset($held[$ref])) $open["{$row->fabric_entity_id} e{$held[$ref]}"] ??= $row;
        }

        return $open;
    }

    /**
     * سؤالٌ لم يعد له ما يقوله: قال أحدُ طرفيه غيرَ ما كان يقول، أو ذهب.
     *
     * @param  Closure(list<string>): array<string, Said>  $said
     */
    private function withdraw(string $company, string $kind, Closure $said): int
    {
        [$after, $withdrawn] = [0, 0];
        do {
            $some = Hands::rows($company, static fn (Builder $q) => $q->where('kind', $kind)->where('state', FabricEntityLink::PROPOSED)->where('id', '>', $after)->limit(500));
            if ($some === []) break;
            $after = (int) $some[count($some) - 1]->id;
            $refs = [];
            foreach ($some as $row) foreach ([Hands::ref($row), ...array_keys((array) json_decode($row->told, true))] as $ref) $refs[(string) $ref] = true;
            $now = $said(array_keys($refs));
            $over = array_values(array_filter($some, static function (stdClass $row) use ($now): bool {
                if (($now[Hands::ref($row)] ?? null)?->mark !== $row->mark) return true;
                foreach ((array) json_decode($row->told, true) as $ref => $mark) if (($now[$ref] ?? null)?->mark !== $mark) return true;

                return false;
            }));
            if ($over === []) continue;
            Turn::take($this->tables, $company, $kind, static function () use ($company, $over): void {
                Hands::end($company, Hands::ids($over), FabricEntityLink::UNDONE, 'evidence_gone');
                Hands::moved($company, array_map(static fn (stdClass $row): int => (int) $row->fabric_entity_id, $over));
            });
            $withdrawn += count($over);
        } while (count($some) === 500);

        return $withdrawn;
    }

    /**
     * روابطُ عملاءَ صنعتها القاعدةُ ولم تعد تقولها: ظهر على سجلّهم في أودو آخرون، أو ذهبت طلباتُهم إلى غيره.
     *
     * @param  list<Pair>  $pairs
     */
    private function letCustomersGo(string $company, array $pairs): int
    {
        // بلا مرآةٍ لا يُعرف شيء، ولا يُفكّ شيء
        if (! $this->told->hasBooks($company)) return 0;
        $stands = [];
        foreach ($pairs as $pair) $stands[$pair->a->ref][$pair->b->ref] = $stands[$pair->b->ref][$pair->a->ref] = true;

        return Turn::take($this->tables, $company, 'customer', static function () use ($company, $stands): int {
            $of = [];
            foreach (Hands::rows($company, static fn (Builder $q) => $q->where('kind', 'customer')->where('state', FabricEntityLink::LINKED)) as $row) $of[(int) $row->fabric_entity_id][] = $row;
            $over = [];
            foreach ($of as $its) {
                // ما قال فيه شخصٌ كلمتَه رأى أجزاءَه كلَّها: لا تفكّه قاعدة
                if (array_filter($its, static fn (stdClass $row): bool => $row->decided_by !== null) !== []) continue;
                $refs = array_map(Hands::ref(...), $its);
                foreach ($its as $row) if ($row->decided_by === null && $row->rule === 'same_orders' && array_intersect_key($stands[Hands::ref($row)] ?? [], array_flip($refs)) === []) $over[] = $row;
            }
            Hands::end($company, Hands::ids($over), FabricEntityLink::UNDONE, 'evidence_gone');
            Hands::moved($company, array_map(static fn (stdClass $row): int => (int) $row->fabric_entity_id, $over));

            return count($over);
        });
    }

    /**
     * @param  array<string, string>  $told
     * @return array<string, mixed>
     */
    private function row(string $company, string $kind, int $thing, Said $one, string $state, ?Pair $by, array $told): array
    {
        return [
            'company_id' => $company, 'kind' => $kind, 'fabric_entity_id' => $thing, 'origin' => $one->origin, 'connect_source_id' => $one->source(), 'key' => $one->key, 'state' => $state,
            'way' => $by === null ? 'number' : $by->way, 'rule' => $by === null ? 'first_told' : $by->rule, 'rule_version' => $by === null ? 1 : Rules::VERSIONS[$by->rule], 'sureness' => $by === null ? Pair::CERTAIN : $by->sureness,
            'evidence' => $by === null ? '[]' : Tables::json($by->evidence), 'against' => $by === null ? '[]' : Tables::json($by->against), 'mark' => $one->mark, 'told' => Tables::json((object) $told),
        ];
    }
}
