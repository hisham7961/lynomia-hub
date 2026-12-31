<?php

namespace App\Support\Law\Tax;

use App\Models\EntityTax;
use App\Models\EntityTaxRecord;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Group\Dealings;
use App\Support\Group\MemberBooks;
use App\Support\Group\Papers;
use App\Support\Law\EntityScope;
use App\Support\Metrics\Books\Books;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Tax/TaxReconciliation.php (ما في الدفاتر بجانب ما كُتب)
 *
 * ضرائبُ كيانٍ وأين تقف، وبجانبها رصيدُ حساباتها في الدفاتر آخرَ شهر. والفرقُ يُعرض ولا يُعلَّل بما لا يُعرف.
 */
final class TaxPage
{
    /** ما قد يكون حسابَ ضريبة. والبنوكُ ليست منها */
    private const KINDS = ['liability_current', 'liability_payable', 'liability_non_current', 'asset_current', 'asset_prepayments', 'asset_receivable', 'asset_non_current'];

    /** @return array<string, mixed> */
    public static function of(User $u, LegalEntity $e, string $month): array
    {
        $last = CarbonImmutable::now()->startOfMonth()->subDay();
        $day = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? CarbonImmutable::parse("$month-01", config('app.timezone'))->endOfMonth() : $last;
        $day = ($day->toDateString() > $last->toDateString() ? $last : $day)->toDateString();
        [$books, $no] = self::books($u, $e, $day);
        $taxes = EntityTax::query()->where('legal_entity_id', $e->id)->orderBy('name')->orderBy('id')->get()->toBase();
        $records = EntityTaxRecord::query()->whereIn('tax_id', $taxes->pluck('id')->all())->orderByDesc('to_day')->orderByDesc('on_day')->orderBy('id')->get()->toBase()->groupBy('tax_id');
        $rows = [];
        foreach ($taxes as $t) {
            if (! $t instanceof EntityTax) continue;
            $live = [];
            foreach ($records[$t->id] ?? [] as $r) if ($r instanceof EntityTaxRecord && $r->withdrawn_at === null) $live[] = Claim::of($r);
            $rows[] = ['tax' => $t, 'periods' => TaxStanding::of($live, now()->toDateString()), 'records' => $records[$t->id] ?? collect(), 'ledger' => self::beside($t, $live, $books, $no, $day)];
        }
        $may = TaxDesk::mayWrite($u, $e);
        $companies = self::reached($u, $e);

        return ['e' => $e, 'name' => EntityScope::name($u, $e), 'day' => $day, 'rows' => $rows, 'mayWrite' => $may, 'choices' => self::choices($books), 'stops' => array_values(array_unique(array_merge(...array_map(fn (MemberBooks $b) => $b->stops, array_values($books)), ...[[]]))),
            'papers' => $may ? Papers::options($u, $companies) : [], 'titles' => Papers::named($u, array_values(array_filter($records->flatten(1)->pluck('document_id')->all())))];
    }

    /** ما يُختار منه حسابُ الضريبة @return array<string, string> */
    public static function accounts(User $u, LegalEntity $e): array
    {
        return self::choices(self::books($u, $e, CarbonImmutable::now()->startOfMonth()->subDay()->toDateString())[0]);
    }

    /** @return list<string> */
    public static function reached(User $u, LegalEntity $e): array
    {
        return array_values(array_intersect(EntityScope::openCompanies($e), TaxDesk::companies($u)));
    }

    /**
     * دفاترُ شركات الكيان كلِّها، أو لا شيء: رصيدٌ من بعضها ليس رصيدَ الكيان.
     *
     * @return array{0: array<string, MemberBooks>, 1: ?string}
     */
    private static function books(User $u, LegalEntity $e, string $day): array
    {
        $no = Dealings::denied($u);
        if ($no !== null) return [[], $no];
        $all = $e->verified()->orderBy('company_id')->pluck('company_id')->map('strval')->all();
        if ($all === [] || array_diff($all, MirrorScope::areaCompanies(Books::AREA, $u, $all)) !== []) return [[], 'لا تُقرأ لك دفاترُ هذا الكيان كاملةً'];
        $out = [];
        foreach ($all as $c) $out[$c] = new MemberBooks($c, substr($day, 0, 8) . '01', $day);

        return [$out, null];
    }

    /** @param array<string, MemberBooks> $books @return array<string, string> */
    private static function choices(array $books): array
    {
        $out = [];
        foreach ($books as $b) foreach ($b->books->ledger->everyAccount() as $key => $a) if (in_array($a->kind, self::KINDS, true)) $out[$key] = trim($a->code . ' ' . $a->name);
        asort($out);

        return $out;
    }

    /**
     * @param  list<Claim>  $claims
     * @param  array<string, MemberBooks>  $books
     * @return array{ledger: ?BigDecimal, records: ?BigDecimal, gap: ?BigDecimal, why: list<string>} الرصيدُ الدائنُ موجب: ما علينا
     */
    private static function beside(EntityTax $t, array $claims, array $books, ?string $no, string $day): array
    {
        $why = $no === null ? [] : [$no];
        ['amount' => $said, 'missing' => $missing] = TaxStanding::expected($claims, $day);
        if ($missing !== []) $why[] = 'لا مستحقَّ ولا مخصَّصَ مكتوباً لـ' . implode('، ', $missing);
        $ledger = null;
        if ($no === null) {
            $known = [];
            foreach ($books as $b) $known += $b->books->ledger->everyAccount();
            if ($t->accounts === []) $why[] = 'لم تُختر حساباتُها في الدفاتر';
            elseif (array_diff($t->accounts, array_keys($known)) !== []) $why[] = 'من حساباتها ما لم يعد في الدفاتر';
            elseif (array_filter($books, fn (MemberBooks $b) => $b->currency() === null) !== []) $why[] = 'دفترٌ من دفاتر الكيان لا يُقرأ الآن';
            elseif (($late = array_filter(array_map(fn (MemberBooks $b) => $b->missing, $books))) !== []) $why[] = 'رصيدُها في الدفاتر مجهول: ' . implode('، ', array_unique($late));
            elseif (array_filter($books, fn (MemberBooks $b) => $b->currency() !== $t->currency) !== []) $why[] = 'عملةُ الدفاتر غيرُ عملة الضريبة، فلا يُقارنان';
            else {
                $ledger = BigDecimal::zero();
                foreach ($books as $b) foreach (array_intersect_key($b->accounts, array_flip($t->accounts)) as $a) $ledger = $ledger->minus($a['opening']->plus($a['movement']));
            }
        }

        return ['ledger' => $ledger, 'records' => $said, 'gap' => $ledger === null || $said === null ? null : $ledger->minus($said), 'why' => $why];
    }
}
