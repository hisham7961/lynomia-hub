<?php

namespace App\Support\Insights\Strategy\Capital;

use App\Models\Strategy\CapitalOption;
use App\Models\Strategy\CapitalTie;
use App\Models\User;
use App\Support\Group\Entries;
use App\Support\Group\GroupRates;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\CurrencyCode;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/** ما تقرؤه شاشةُ «أين نضع المال» والجوال: خياراتُ ما يراه من الشركات وصلاتُها ورتبتُها، والمقارنةُ وبجانبها ما تطلبه خياراتُ كلِّ شركة */
final class CapitalBook
{
    /** @return array{money: bool, currency: string, all: Collection<int, CapitalOption>, open: Collection<int, CapitalOption>, closed: Collection<int, CapitalOption>, ties: list<CapitalTie>, order: ?array<string, mixed>, comparisons: list<array<string, mixed>>} */
    public static function of(User $u, string $available = '', string $currency = ''): array
    {
        $on = SectionAccess::companyIds(SectionAccess::GROUP, $u);
        $money = PlanAccess::seesMoney($u);
        $q = CapitalOption::query();
        $q->whereIn('company_id', $on)->orderByDesc('created_at')->orderBy('id')->limit(300);
        $all = new Collection($q->get()->all());
        $open = $all->filter(fn (CapitalOption $o) => $o->state === CapitalOption::OPEN)->values();
        $currency = CurrencyCode::iso($currency) ?? CurrencyCode::iso((string) $open->countBy('currency')->sortKeys()->sortDesc()->keys()->first()) ?? 'KWD';
        $has = $money && $available !== '' ? Entries::amount($available, CurrencyCode::decimals($currency), 'available') : null;
        $ties = CapitalTies::of($on);
        $rates = new GroupRates();
        $comparisons = GroupComparison::of($u);
        if ($money) $comparisons = array_map(fn (array $g) => self::beside($g, $open, $ties, $rates), $comparisons);

        return ['money' => $money, 'currency' => $currency, 'all' => $all, 'open' => $open, 'closed' => $all->filter(fn (CapitalOption $o) => $o->state !== CapitalOption::OPEN)->values(), 'ties' => $ties,
            'order' => $money ? CapitalOrder::of($open, $currency, $has, now()->toDateString(), $rates, $ties) : null, 'comparisons' => $comparisons];
    }

    /**
     * ما يلزم خياراتِ كلِّ شركةٍ المطروحة بجانب حقوق ملكيتها في القوائم. يُحسب داخل مجموعةٍ يرى القارئُ شركاتِها كلَّها.
     *
     * @param  array<string, mixed>  $g
     * @param  Collection<int, CapitalOption>  $open
     * @param  list<CapitalTie>  $ties
     * @return array<string, mixed>
     */
    private static function beside(array $g, Collection $open, array $ties, GroupRates $rates): array
    {
        $members = array_map('strval', array_column($g['rows'], 'key'));
        foreach ($g['rows'] as $i => $x) {
            $some = $open->filter(fn (CapitalOption $o) => $x['key'] === 'total' ? in_array((string) $o->company_id, $members, true) : (string) $o->company_id === (string) $x['key'])->values();
            $sum = $some->isEmpty() ? null : CapitalOrder::of($some, $g['currency'], null, now()->toDateString(), $rates, $ties);
            $equity = BigDecimal::of($x['figures']['equity']);
            $g['rows'][$i]['options'] = ['count' => $some->count(), 'need' => $sum['total'] ?? null, 'why' => $sum !== null && $sum['total'] === null ? implode('. ', $sum['missing']) : null,
                // حقوقُ ملكيةٍ سالبةٌ أو صفرٌ لا نسبةَ إليها
                'of_equity' => ($sum['total'] ?? null) === null || $equity->isLessThanOrEqualTo(0) ? null : (string) BigDecimal::of($sum['total'])->multipliedBy(100)->dividedBy($equity, 1, RoundingMode::HalfUp)];
        }

        return $g;
    }
}
