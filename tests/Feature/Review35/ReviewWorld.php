<?php

namespace Tests\Feature\Review35;

use App\Models\Company;
use App\Models\Group\CompanyGroup;
use App\Models\LegalEntity;
use App\Models\Mirror\OdooCompany;
use App\Support\Group\Contacts;
use App\Support\Group\Entries;
use App\Support\Group\Groups;
use App\Support\Group\Setups;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Tests\Feature\Group\ConsolidationFixture;

/** عالمٌ يُبنى شركةً شركة، بدفترٍ لكلٍّ منها في حساب أودو وحدَه */
trait ReviewWorld
{
    use ConsolidationFixture;

    protected const CHART = [1 => ['1010', 'asset_cash'], 2 => ['1200', 'asset_receivable'], 3 => ['2100', 'liability_payable'], 4 => ['4000', 'income'], 5 => ['5000', 'expense'], 6 => ['3000', 'equity'], 7 => ['1800', 'asset_non_current'], 8 => ['2500', 'liability_non_current'], 9 => ['5100', 'expense_direct_cost'], 10 => ['1290', 'asset_current'], 11 => ['4900', 'income_other']];

    private int $partnerNo = 500;

    /** @return array{0: Company, 1: OdooCompany, 2: LegalEntity} */
    protected function firm(string $name, string $currency = 'KWD', string $closed = '2026-06-30'): array
    {
        $c = $this->company($name);
        foreach ([Groups::FEATURE, EntityScope::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
        $s = $this->source($c, $currency);
        $this->synced($s);
        $this->booksOn($c, $s);
        $this->closedThrough($c, $closed);
        foreach (self::CHART as $id => [$code, $kind]) $this->account($id, $code, 'حساب ' . $code, $kind, $s);

        return [$c, $s, $this->entityOf($c, 'كيان ' . $name)];
    }

    /** في دفتر الأول جهةٌ هي الثاني @param array{0: Company, 1: OdooCompany} $in @param array{0: Company} $is */
    protected function known(array $in, array $is): int
    {
        $id = $this->partnerNo++;
        $this->partner($id, 'طرف ' . $id, $in[1]);
        Contacts::say($this->owner, collect([$in[1]]), (string) $in[1]->connection_id, $id, (string) $is[0]->id, true, null);

        return $id;
    }

    /** @param array<int, array{0: int, 1: string, 2: string, 3?: ?int}> $lines */
    protected function book(array $firm, string $day, array $lines): void
    {
        $this->entry($day, array_map(fn (array $l) => [$l[0], $l[1], $l[2], ['partner_odoo_id' => $l[3] ?? null]], $lines), ['currency_code' => $firm[1]->currency_code], $firm[1]);
    }

    /** @param list<array{0: Company}> $firms @param array<string, string> $carried */
    protected function policy(CompanyGroup $g, array $firms, string $flow = 'average', string $equity = 'joined', string $said = 'none', string $currency = 'KWD'): void
    {
        $this->group = $g;
        $subs = array_map(fn (array $f) => (string) $f[0]->id, array_slice($firms, 1));
        Setups::save($this->owner, $g, ['currency' => $currency, 'flow_rate' => $flow, 'equity_rate' => $equity, 'basis' => 'المدقّق', 'investments' => array_fill_keys($subs, $said), 'seen' => (string) (Setups::current($g)->version ?? 0)], [], $subs);
    }

    /** @param list<array{0: string, 1: ?Company, 2: string, 3: string}> $lines @param array{0: string, 1: string} $period */
    protected function groupEntry(string $kind, array $lines, array $firms, array $period = ['2026-06-01', '2026-06-30'], bool $standing = false, ?Company $subject = null, string $title = 'قيد'): \App\Models\Group\GroupEntry
    {
        return Entries::write($this->owner, $this->group, ['kind' => $kind, 'title' => $title, 'note' => 'ورقةُ عمل', 'standing' => $standing ? 1 : 0, 'subject' => $subject === null ? '' : (string) $subject->id,
            'lines' => array_map(fn (array $l) => ['line' => $l[0], 'company' => $l[1] === null ? '' : (string) $l[1]->id, 'debit' => $l[2], 'credit' => $l[3]], $lines)], array_map(fn (array $f) => (string) $f[0]->id, $firms), $period);
    }

    /** @param array<string, mixed> $c @return array<string, string> بندٌ ⇒ مجموع */
    protected static function byLine(array $c): array
    {
        return array_column($c['lines'], 'total', 'key');
    }

    /** كلُّ عمودٍ صفر، والمجموعُ صفر، والأصولُ = الالتزاماتُ + حقوقُ الملكيّة، ونصيبُ الأمِّ + غيرِها = الكلّ @param array<string, mixed> $c */
    protected function sound(array $c): void
    {
        $this->assertSame([], self::why($c));
        $cols = [];
        foreach ($c['lines'] as $l) {
            $row = BigDecimal::zero();
            foreach ($l['cells'] as $k => $v) {
                $cols[$k] = ($cols[$k] ?? BigDecimal::zero())->plus($v);
                $row = $row->plus($v);
            }
            $this->assertTrue($row->isEqualTo($l['total']), $l['key']);
        }
        foreach ($cols as $k => $v) $this->assertTrue($v->isZero(), "عمود {$k}: {$v}");
        $b = self::totals($c, 'balance');
        $this->assertSame($b['مجموعُ الأصول'], $b['مجموعُ الالتزامات وحقوق الملكيّة']);
        $this->assertTrue(BigDecimal::of($b['منه لملّاك الأمّ'])->plus($b['ومنه لغير المسيطرين'])->isEqualTo($b['مجموعُ حقوق الملكيّة']));
        $i = self::totals($c, 'income');
        $this->assertTrue(BigDecimal::of($i['منه لملّاك الأمّ'])->plus($i['ومنه لغير المسيطرين'])->isEqualTo($i['ربحُ الفترة']));
    }
}
