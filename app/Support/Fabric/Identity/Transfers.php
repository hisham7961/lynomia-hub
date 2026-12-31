<?php

namespace App\Support\Fabric\Identity;

use App\Support\Fabric\FactScope;
use App\Support\Money\Money;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * **تحويلُ مزوّد الدفع وحركتُه في البنك**: أهما واحد؟ مرجعُ التحويل كلمةً كاملةً في كلام البنك يكفي. وبعضَ كلمةٍ يكفي ومعه
 * المبلغُ والأيّام. والمبلغُ وحدَه سؤالٌ دائماً، ولا يُسأل إلا حيث لا ثانيَ لأيٍّ منهما.
 *
 * كلامُ البنك مختوم: يُفتح هنا ليُبحث فيه عن المرجع، ولا يخرج منه إلا مرجعُ التحويل نفسُه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatFollows.php (`payout` ⇒ `movement`)
 */
final class Transfers
{
    public const PAYOUT = 'p:';

    public const MOVEMENT = 'm:';

    /** التحويلاتُ التي يُبحث لها، وبُعدُ الحركة عنها */
    private const LOOKS_BACK = 400;

    private const DAYS_BEFORE = 3;

    private const DAYS_AFTER = 60;

    /** وما يكفي منها حيث المبلغُ وحدَه يدلّ */
    private const NEAR = 10;

    /** حركاتٌ لا تكون تحويلاً من مزوّد دفع */
    private const NEVER = ['fee', 'interest', 'cash', 'tax', 'card', 'exchange'];

    private const PAIRS = 500;

    private const PAGE = 2000;

    /** أدخل شيءٌ منهما منذ تلك اللحظة؟ */
    public function isAnyNew(string $company, string $since): bool
    {
        foreach (['payouts', 'movements'] as $set) if (FactScope::forCompany($set, $company)->where("fabric_{$set}.taken_at", '>=', $since)->exists()) return true;

        return false;
    }

    /** @return Generator<int, list<Pair>> */
    public function pairs(string $company): Generator
    {
        [$found, $held] = $this->hanging($company);
        $payouts = $this->payouts($company, $found);
        if ($payouts === []) return;
        $wanted = $amounts = [];
        foreach ($payouts as $one) {
            if ($one['said']->code !== null) $wanted[$one['said']->code][] = $one;
            $amounts[$one['said']->currency . $one['said']->amount][] = $one;
        }
        $first = CarbonImmutable::parse(min(array_map(static fn (array $one): string => (string) $one['said']->day, $payouts)))->subDays(self::DAYS_BEFORE)->toDateString();

        $named = $near = [];
        foreach ($this->free($company, $first) as $row) {
            if (isset($held["source:{$row->connect_source_id}|" . self::MOVEMENT . $row->key])) continue;
            $bank = self::movement($row);
            $its = [];
            foreach (array_unique(explode(' ', (string) $bank->words)) as $word) foreach ($wanted[$word] ?? [] as $one) if (self::isWithin($one['said'], $bank, self::DAYS_AFTER)) $its[$one['said']->ref] = [$one, true];
            foreach ($amounts[$bank->currency . $bank->amount] ?? [] as $one) {
                if (isset($its[$one['said']->ref]) || $one['said']->origin === $bank->origin || ! self::isWithin($one['said'], $bank, self::DAYS_AFTER)) continue;
                if (self::names($bank, $one['said']) !== null) $its[$one['said']->ref] = [$one, false];
                elseif ($one['isOpen'] && ! in_array($row->kind, self::NEVER, true) && self::isWithin($one['said'], $bank, self::NEAR)) $near[] = [$one['said'], $bank];
            }
            foreach ($its as [$one, $isWhole]) if ($one['said']->origin !== $bank->origin) $named[] = [$one['said'], $bank, $isWhole];
        }

        yield from array_chunk([...self::byReference($named), ...self::byAmount($near, $named)], self::PAIRS);
    }

    /**
     * ما تقوله هذه المفاتيحُ الآن.
     *
     * @param  list<string>  $refs
     * @return array<string, Said>
     */
    public function of(string $company, array $refs): array
    {
        $said = [];
        foreach (self::split($refs) as [$origin, $set, $keys]) {
            foreach (array_chunk($keys, 500) as $some) {
                $rows = FactScope::forCompany($set, $company)->where("fabric_{$set}.connect_source_id", Said::sourceOf($origin))->whereIn("fabric_{$set}.key", $some)->get(self::columns($set));
                foreach ($rows as $row) {
                    $one = $set === 'payouts' ? self::payout($row) : self::movement($row);
                    $said[$one->ref] = $one;
                }
            }
        }

        return $said;
    }

    /** @param list<string> $refs @return array<string, true> ما نعرف أنه ذهب من مصدره */
    public function gone(string $company, array $refs): array
    {
        $gone = [];
        foreach (self::split($refs) as [$origin, $set, $keys]) foreach (array_chunk($keys, 500) as $some) {
            foreach (DB::table("fabric_{$set}")->where('company_id', $company)->where('connect_source_id', Said::sourceOf($origin))->whereIn('key', $some)->whereNotNull('gone_at')->pluck('key') as $key) {
                $gone["{$origin}|" . ($set === 'payouts' ? self::PAYOUT : self::MOVEMENT) . $key] = true;
            }
        }

        return $gone;
    }

    /** مفاتيحُ ما يحمل هذا المرجعَ أو الرقم @return array<string, list<string>> */
    public function named(string $company, string $search): array
    {
        $by = [];
        foreach (['payouts' => self::PAYOUT, 'movements' => self::MOVEMENT] as $set => $as) {
            $rows = FactScope::forCompany($set, $company)->where(static fn (Builder $w) => $w->where("fabric_{$set}.reference", $search)->orWhere("fabric_{$set}.key", $search))->orderBy("fabric_{$set}.id")->limit(200)->get(["fabric_{$set}.connect_source_id", "fabric_{$set}.key as its_key"]);
            foreach ($rows as $row) $by["source:{$row->connect_source_id}"][] = $as . $row->its_key;
        }

        return $by;
    }

    /** @return array{0: string, 1: string} النوعُ والرقمُ عند مصدره */
    public static function factOf(string $key): array
    {
        return [str_starts_with($key, self::PAYOUT) ? 'payouts' : 'movements', substr($key, 2)];
    }

    /** أيذكر كلامُ البنك مرجعَ هذا التحويل؟ `whole` كلمةً كاملة، و`part` بعضَها، وnull لا */
    public static function names(Said $bank, Said $payout): ?string
    {
        if ($bank->words === null || $payout->code === null) return null;
        if (str_contains(" {$bank->words} ", " {$payout->code} ")) return 'whole';

        return str_contains(str_replace(' ', '', $bank->words), $payout->code) ? 'part' : null;
    }

    // ── القاعدتان ──

    /**
     * @param  list<array{0: Said, 1: Said, 2: bool}>  $named
     * @return list<Pair>
     */
    private static function byReference(array $named): array
    {
        $often = [];
        foreach ($named as [$payout, $bank]) foreach ([$payout->ref, $bank->ref] as $ref) $often[$ref] = ($often[$ref] ?? 0) + 1;

        return array_map(static function (array $two) use ($often): Pair {
            [$payout, $bank, $isWhole] = $two;
            $isEven = $payout->currency === $bank->currency && $payout->amount === $bank->amount;
            $against = $often[$payout->ref] > 1 || $often[$bank->ref] > 1 ? [['code' => 'stands_more_than_once']] : [];
            if ($payout->currency !== $bank->currency) $against[] = ['code' => 'currency_differs', 'ours' => $payout->currency, 'theirs' => $bank->currency];
            if (! $isWhole && ! self::isWithin($payout, $bank, self::NEAR)) $against[] = ['code' => 'day_differs', 'ours' => $payout->day, 'theirs' => $bank->day];

            return new Pair($payout, $bank, 'number', 'reference_in_the_bank', $against === [] ? Pair::CERTAIN : Pair::LIKELY,
                [['code' => 'names_the_reference', 'ours' => $payout->name], ...($isEven ? [['code' => 'same_amount', 'ours' => self::money($payout), 'theirs' => self::money($bank)]] : [])], $against);
        }, $named);
    }

    /**
     * المبلغُ نفسُه في أيّامٍ قليلة: سؤالٌ حيث واحدٌ في كلِّ جهةٍ لا غير.
     *
     * @param  list<array{0: Said, 1: Said}>  $near
     * @param  list<array{0: Said, 1: Said, 2: bool}>  $named
     * @return list<Pair>
     */
    private static function byAmount(array $near, array $named): array
    {
        $often = [];
        foreach ($near as $two) foreach ($two as $one) $often[$one->ref] = ($often[$one->ref] ?? 0) + 1;
        foreach ($named as [$payout, $bank]) $often[$payout->ref] = $often[$bank->ref] = 2;

        return array_values(array_map(static fn (array $two): Pair => new Pair($two[0], $two[1], 'rule', 'same_amount_and_day', Pair::LIKELY,
            [['code' => 'same_amount', 'ours' => self::money($two[0]), 'theirs' => self::money($two[1])], ['code' => 'same_days', 'ours' => $two[0]->day, 'theirs' => $two[1]->day]]),
            array_filter($near, static fn (array $two): bool => $often[$two[0]->ref] === 1 && $often[$two[1]->ref] === 1)));
    }

    // ── ما يُقرأ ──

    /** ما رُبط: تحويلاتٌ وُجدت حركتُها، وحركاتٌ وُجد تحويلُها @return array{0: array<string, true>, 1: array<string, true>} */
    private function hanging(string $company): array
    {
        $of = [];
        foreach (DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', 'transfer')->whereNotNull('live_key')->orderBy('id')->select(['id', 'fabric_entity_id', 'origin', 'live_key'])->lazyById(self::PAGE) as $row) {
            $of[(int) $row->fabric_entity_id][str_starts_with((string) $row->live_key, self::PAYOUT) ? 0 : 1]["{$row->origin}|{$row->live_key}"] = true;
        }
        $of = array_filter($of, static fn (array $one): bool => count($one) === 2);

        return [array_merge([], ...array_column($of, 0)), array_merge([], ...array_column($of, 1))];
    }

    /** @param array<string, true> $found @return list<array{said: Said, isOpen: bool}> `isOpen`: لم تُربط به حركةٌ وما زال يُنتظر */
    private function payouts(string $company, array $found): array
    {
        $from = CarbonImmutable::parse(BusinessDate::today())->subDays(self::LOOKS_BACK)->toDateString();
        $its = [];
        foreach (FactScope::forCompany('payouts', $company)->where('fabric_payouts.on_day', '>=', $from)->select(self::columns('payouts'))->lazyById(self::PAGE, 'fabric_payouts.id', 'id') as $row) {
            $one = self::payout($row);
            $its[] = ['said' => $one, 'isOpen' => ! isset($found[$one->ref]) && ! in_array($row->state, ['failed', 'cancelled'], true)];
        }

        return $its;
    }

    /** حركاتٌ لم تُعكس ولا تعكس غيرَها @return iterable<stdClass> */
    private function free(string $company, string $from): iterable
    {
        return FactScope::forCompany('movements', $company)->where('fabric_movements.on_day', '>=', $from)->whereIn('fabric_movements.state', ['pending', 'booked'])->whereNull('fabric_movements.reverses_key')
            ->whereNotExists(static fn (Builder $q) => $q->selectRaw('1')->from('fabric_movements as back')->whereColumn('back.company_id', 'fabric_movements.company_id')->whereColumn('back.connect_source_id', 'fabric_movements.connect_source_id')
                ->whereColumn('back.reverses_key', 'fabric_movements.key')->where('back.state', 'booked')->whereNull('back.gone_at'))
            ->select(self::columns('movements'))->lazyById(self::PAGE, 'fabric_movements.id', 'id');
    }

    /** @return list<string> */
    private static function columns(string $set): array
    {
        $its = ['id', 'connect_source_id', 'key', 'state', 'amount', 'currency', 'reference', 'on_day', ...($set === 'movements' ? ['kind', 'about'] : [])];

        return array_map(static fn (string $one): string => "fabric_{$set}.{$one}", $its);
    }

    private static function payout(object $row): Said
    {
        $code = self::squeezed((string) $row->reference);
        // أقصرُ من هذا يقوله البنكُ عن غيره
        $isPlain = mb_strlen($code) >= (ctype_digit($code) ? 8 : 5);

        return self::one($row, self::PAYOUT, $isPlain ? $code : null, null);
    }

    private static function movement(object $row): Said
    {
        $about = null;
        if ($row->about !== null) try {
            $about = Crypt::decryptString((string) $row->about);
        } catch (DecryptException) {
            // خُتم بمفتاحٍ لم يعد عندنا
        }
        $words = trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_map(self::squeezed(...), (array) preg_split('/[\s:;,|\/\\\\()\[\]{}*#=+"\']+/u', "{$row->reference} {$about}")))));

        return self::one($row, self::MOVEMENT, null, $words === '' ? null : $words);
    }

    private static function one(object $row, string $as, ?string $code, ?string $words): Said
    {
        $amount = (string) BigDecimal::of((string) $row->amount)->toScale(6, RoundingMode::HALF_UP);
        $day = substr((string) $row->on_day, 0, 10);

        return new Said("source:{$row->connect_source_id}", $as . $row->key, $row->reference ?? (string) $row->key, "{$amount} {$row->currency} {$day}", $code, amount: $amount, currency: (string) $row->currency, day: $day, words: $words);
    }

    private static function squeezed(string $said): string
    {
        return mb_strtoupper((string) preg_replace('/[^\p{L}\p{N}]+/u', '', Digits::latin($said)));
    }

    private static function isWithin(Said $payout, Said $bank, int $after): bool
    {
        $days = (int) CarbonImmutable::parse((string) $payout->day)->diffInDays(CarbonImmutable::parse((string) $bank->day));

        return $days >= -self::DAYS_BEFORE && $days <= $after;
    }

    private static function money(Said $one): string
    {
        return (string) Money::of((string) $one->amount, (string) $one->currency);
    }

    /** @param list<string> $refs @return list<array{0: string, 1: string, 2: list<string>}> */
    private static function split(array $refs): array
    {
        $by = [];
        foreach (array_unique($refs) as $ref) {
            [$origin, $key] = Said::parts($ref);
            [$set, $its] = self::factOf($key);
            $by["{$origin} {$set}"] ??= [$origin, $set, []];
            $by["{$origin} {$set}"][2][] = $its;
        }
        ksort($by);

        return array_values($by);
    }
}
