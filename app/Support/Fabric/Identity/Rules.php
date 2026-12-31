<?php

namespace App\Support\Fabric\Identity;

use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * **ما تجده القواعد**، ولماذا، وما الذي يقول غيرَ ذلك. لا تكتب ولا تربط: الأكيدُ يربطه `Matcher`، والباقي سؤال.
 *
 * الأكيدُ معرّفٌ فريدٌ يقوله الاثنان، ولا شيءَ يعارضه. ورمزٌ من أرقامٍ قليلةٍ لا يكون أكيداً إلا مع اسمٍ يشبه الاسم. وما يتكرّر في جهةٍ أكثرَ من خمس مرّاتٍ حشوٌ لا يقول شيئاً. والاسمُ
 * وحدَه سؤالٌ دائماً.
 *
 * ولا قاعدةَ من البريد أو الهاتف لعملاء أودو: مرآتُه لا تقرؤهما عن قصد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Rules.php (كان نصَّ SQL على جداولَ مؤقّتة)
 */
final class Rules
{
    /** نسخةُ كلٍّ منها. نسخةٌ جديدةٌ لا تعيد السؤالَ عمّا قُرّر */
    public const VERSIONS = ['first_told' => 1, 'by_hand' => 1, 'named_order' => 1, 'marketplace_number' => 1, 'same_gtin' => 1, 'same_sku' => 1, 'like_name' => 1, 'same_orders' => 1, 'reference_in_the_bank' => 1, 'same_amount_and_day' => 1];

    private const TOO_OFTEN = 5;

    private const DAYS_APART = 7;

    private const ALIKE = 0.55;

    private const VERY_ALIKE = 0.8;

    private const NAMES_AT_ONCE = 2000;

    /**
     * أمرٌ في أودو يحمل رقمَ طلبٍ في متجر.
     *
     * @param  array<string, Said>  $said  كلُّ ما يحمل أرقاماً بعينها، في الجهتين
     * @return list<Pair>
     */
    public function namedOrders(array $said): array
    {
        $shops = $books = $pairs = [];
        foreach ($said as $one) {
            if ($one->source() === null) $books[$one->code][] = $one;
            else $shops[$one->code][] = $one;
        }
        foreach ($shops as $number => $ours) {
            $theirs = $books[$number] ?? [];
            if (count($ours) > self::TOO_OFTEN || count($theirs) > self::TOO_OFTEN) continue;
            foreach ($ours as $a) foreach ($theirs as $b) $pairs[] = self::orders($a, $b, 'named_order', count($ours) > 1 || self::among($theirs, $b->origin) > 1);
        }

        return $pairs;
    }

    /**
     * طلبٌ يسمّي طلباً آخرَ عند السوق الذي جاء منه.
     *
     * @param  array<array-key, list<Said>>  $naming  الرقمُ ⇒ من يسمّيه
     * @param  array<string, Said>  $called  من رقمُه أو مفتاحُه واحدٌ منها
     * @return list<Pair>
     */
    public function marketplace(array $naming, array $called): array
    {
        $by = $pairs = [];
        foreach ($called as $one) foreach (array_unique(array_filter([$one->code, mb_strtolower($one->key)])) as $number) $by[$number][] = $one;
        foreach ($naming as $number => $ours) {
            $theirs = $by[$number] ?? [];
            if (count($ours) > self::TOO_OFTEN || count($theirs) > self::TOO_OFTEN) continue;
            foreach ($ours as $a) foreach ($theirs as $b) {
                if ($a->origin !== $b->origin) $pairs[] = self::orders($a, $b, 'marketplace_number', count($theirs) - self::among($theirs, $a->origin) > 1 || count($ours) - self::among($ours, $b->origin) > 1);
            }
        }

        return $pairs;
    }

    /**
     * صنفان يحملان باركوداً واحداً أو رمزاً واحداً.
     *
     * @param  array<string, Said>  $said
     * @return list<Pair>
     */
    public function sameCodes(array $said): array
    {
        $pairs = [];
        foreach (['other' => 'same_gtin', 'code' => 'same_sku'] as $field => $rule) {
            $by = [];
            foreach ($said as $one) if ($one->{$field} !== null) $by[$one->{$field}][$one->origin][] = $one;
            foreach ($by as $code => $origins) {
                $code = (string) $code;
                if (count($origins) < 2 || max(array_map('count', $origins)) > self::TOO_OFTEN) continue;
                $doubt = $rule === 'same_gtin' ? (Plain::isMadeInHouse($code) ? 'made_in_house' : null) : (mb_strlen($code) < 3 || trim($code, '0') === '' ? 'too_short' : null);
                $all = array_merge(...array_values($origins));
                foreach ($all as $at => $a) foreach (array_slice($all, $at + 1) as $b) {
                    if ($a->origin === $b->origin) continue;
                    $against = count($origins[$a->origin]) > 1 || count($origins[$b->origin]) > 1 ? [['code' => 'stands_more_than_once']] : [];
                    if ($rule === 'same_sku') $against = [...$against, ...self::otherwise('bar_code_differs', $a->other, $b->other)];
                    if ($rule === 'same_sku' && $doubt === null && self::isACount($code) && ($a->other === null || $a->other !== $b->other) && ! self::isNamedAlike($a, $b)) $against[] = ['code' => 'only_a_number'];
                    if ($doubt !== null) $against[] = ['code' => $doubt];
                    $pairs[] = new Pair($a, $b, 'code', $rule, $against === [] ? Pair::CERTAIN : Pair::LIKELY, [['code' => $rule === 'same_gtin' ? 'same_bar_code' : 'same_sku', 'ours' => $code, 'theirs' => $code]], $against);
                }
            }
        }

        return $pairs;
    }

    /**
     * صنفٌ في متجرٍ لم يوجد له بالرموز أحد، واسمُه يشبه اسماً. سؤالٌ، ولا يُربط به أبداً.
     *
     * @param  array<string, Said>  $said
     * @param  array<string, true>  $settled  ما وُجد له أكيدٌ أو قام على شيءٍ مع غيره
     * @return list<Pair>
     */
    public function likeNames(array $said, array $settled, string $today): array
    {
        $named = array_values(array_filter($said, static fn (Said $one): bool => $one->plain !== null));
        $alone = array_values(array_filter($named, static fn (Said $one): bool => $one->source() !== null && ! isset($settled[$one->ref])));
        if ($alone === []) return [];
        if (count($alone) > self::NAMES_AT_ONCE) {
            // كلَّ ليلةٍ بعضُهم، وغيرُهم في التالية
            usort($alone, static fn (Said $a, Said $b): int => md5($today . $a->ref) <=> md5($today . $b->ref));
            $alone = array_slice($alone, 0, self::NAMES_AT_ONCE);
        }
        $names = new Alike(array_map(static fn (Said $one): string => (string) $one->plain, $named));
        $pairs = [];
        foreach ($alone as $a) {
            foreach ($names->to((string) $a->plain, self::ALIKE, 2, static fn (int $at): bool => $named[$at]->origin !== $a->origin) as $at => $alike) {
                $b = $named[$at];
                $between = $a->ref < $b->ref ? "{$a->ref} {$b->ref}" : "{$b->ref} {$a->ref}";
                if (isset($pairs[$between])) continue;
                $against = [
                    ...(Plain::sizes((string) $a->plain) === Plain::sizes((string) $b->plain) ? [] : [['code' => 'size_differs']]), ...self::prices($a, $b),
                    ...self::otherwise('bar_code_differs', $a->other, $b->other), ...self::otherwise('sku_differs', $a->code, $b->code),
                ];
                $pairs[$between] = new Pair($a, $b, 'rule', 'like_name', $alike >= self::VERY_ALIKE && $against === [] ? Pair::LIKELY : Pair::WEAK,
                    [['code' => 'like_name', 'ours' => $a->name, 'theirs' => $b->name, 'percent' => (int) round($alike * 100)]], $against);
            }
        }

        return array_values($pairs);
    }

    /**
     * عميلُ متجرٍ كلُّ طلباته المربوطة لعميلٍ واحدٍ في أودو، ولا أحدَ سواه من المتجر على سجلّه. طلبان على الأقلّ، ومتجرٌ
     * تفرّق دفاترُه بين عملائه: من يقيّد كلَّ طلباته على عميلٍ واحدٍ لا يقول من هو أحد.
     *
     * ولا يُسأل عن غير ذلك: بصمةٌ لا يعرف أحدٌ صاحبَها.
     *
     * @param  iterable<array{source: string, customer: string, connection: string, partner: int}>  $orders
     * @return list<Pair>
     */
    public function sameOrders(iterable $orders): array
    {
        $customers = $partners = $pairs = [];
        foreach ($orders as $one) {
            $between = "{$one['source']}|{$one['connection']}";
            $customers[$between][$one['customer']][$one['partner']] = ($customers[$between][$one['customer']][$one['partner']] ?? 0) + 1;
            $partners[$between][$one['partner']][$one['customer']] = true;
        }
        foreach ($customers as $between => $its) {
            if (count($partners[$between]) < 2) continue;
            [$source, $connection] = explode('|', $between);
            foreach ($its as $customer => $of) {
                // من نُسي لا يُبحث عنه، ويبقى سجلُّه في أودو يقول إنّ للمتجر أكثرَ من عميل
                if (((string) $customer)[0] === 'x') continue;
                $partner = array_key_first($of);
                if (count($of) !== 1 || $of[$partner] < 2 || count($partners[$between][$partner]) !== 1) continue;
                $pairs[] = new Pair(new Said("source:{$source}", (string) $customer), new Said("odoo:{$connection}", (string) $partner), 'orders', 'same_orders', Pair::CERTAIN, [['code' => 'same_orders', 'many' => $of[$partner]]]);
            }
        }

        return $pairs;
    }

    /**
     * ما قال فيه أحدٌ «لا» يُترك ما دام الاثنان يقولان عن نفسيهما ما قالاه يومَها. فإن قال أحدُهما غيرَه جاز السؤالُ عنه
     * ثانية، ولا تجيب عنه قاعدةٌ أبداً.
     *
     * @param  list<Pair>  $pairs
     * @param  array<string, list<array{mark: string, told: array<string, string>}>>  $refused  بالمفتاح
     * @return list<Pair>
     */
    public function askNobodyTwice(array $pairs, array $refused): array
    {
        return array_values(array_filter($pairs, static function (Pair $pair) use ($refused): bool {
            [$isRefused, $isAsThen] = [false, false];
            foreach ([[$pair->a, $pair->b], [$pair->b, $pair->a]] as [$one, $other]) {
                foreach ($refused[$one->ref] ?? [] as $no) {
                    if (! isset($no['told'][$other->ref])) continue;
                    $isRefused = true;
                    $isAsThen = $isAsThen || ($no['told'][$other->ref] === $other->mark && $no['mark'] === $one->mark);
                }
            }
            if ($isRefused && ! $isAsThen) $pair->doubt('refused_before');

            return ! $isAsThen;
        }));
    }

    /** «1001» رقّم به المتجرُ أصنافَه وبه رقّم غيرُه أصنافَه: لا يكفي وحدَه */
    private static function isACount(string $code): bool
    {
        return mb_strlen($code) <= 6 && ctype_digit($code);
    }

    private static function isNamedAlike(Said $a, Said $b): bool
    {
        return $a->plain !== null && $b->plain !== null && (new Alike([$b->plain]))->to($a->plain, self::ALIKE, 1, static fn (): bool => true) !== [];
    }

    private static function orders(Said $a, Said $b, string $rule, bool $isOften): Pair
    {
        $against = $isOften ? [['code' => 'stands_more_than_once']] : [];
        if ($a->currency !== $b->currency) {
            $against = [...$against, ...self::otherwise('currency_differs', $a->currency, $b->currency)];
        } elseif ($a->amount !== null && $b->amount !== null && ! BigDecimal::of($a->amount)->isEqualTo($b->amount)) {
            $against[] = ['code' => 'amount_differs', 'ours' => self::money($a), 'theirs' => self::money($b)];
        }
        if ($a->day !== null && $b->day !== null && abs(CarbonImmutable::parse($a->day)->diffInDays(CarbonImmutable::parse($b->day))) > self::DAYS_APART) $against[] = ['code' => 'day_differs', 'ours' => $a->day, 'theirs' => $b->day];

        return new Pair($a, $b, 'number', $rule, $against === [] ? Pair::CERTAIN : Pair::LIKELY, [['code' => 'names_the_number', 'ours' => $a->name, 'theirs' => $b->name]], $against);
    }

    /** @return list<array<string, string>> */
    private static function prices(Said $a, Said $b): array
    {
        if ($a->amount === null || $b->amount === null || $a->currency !== $b->currency) return [];
        [$ours, $theirs] = [BigDecimal::of($a->amount), BigDecimal::of($b->amount)];
        [$less, $more] = $ours->isLessThan($theirs) ? [$ours, $theirs] : [$theirs, $ours];

        return $less->isPositive() && $more->isGreaterThan($less->multipliedBy('1.5')) ? [['code' => 'price_differs', 'ours' => self::money($a), 'theirs' => self::money($b)]] : [];
    }

    /** @return list<array<string, string>> اثنان قال كلٌّ منهما شيئاً غيرَ ما قاله الآخر */
    private static function otherwise(string $code, ?string $ours, ?string $theirs): array
    {
        return $ours === null || $theirs === null || $ours === $theirs ? [] : [['code' => $code, 'ours' => $ours, 'theirs' => $theirs]];
    }

    private static function money(Said $one): string
    {
        return (string) Money::of($one->amount, (string) $one->currency);
    }

    /** @param list<Said> $some */
    private static function among(array $some, string $origin): int
    {
        return count(array_filter($some, static fn (Said $one): bool => $one->origin === $origin));
    }
}
