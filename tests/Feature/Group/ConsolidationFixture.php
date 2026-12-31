<?php

namespace Tests\Feature\Group;

use App\Models\Company;
use App\Models\Group\GroupRun;
use App\Models\LegalEntity;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Group\Contacts;
use App\Support\Group\Entries;
use App\Support\Group\Setups;
use App\Support\Group\Statement;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * يونيو ٢٠٢٦. القابضةُ تملك ٨٠٪ من المصنع، وكلٌّ منهما بدفترٍ في حساب أودو وحدَه.
 *
 *   القابضة: نقد 1000 · استثمار 400 · ذمم 300 (منها على المصنع 120) — رأس مال 1500 · إيراد 200 (منه للمصنع 120)
 *   المصنع:  نقد 700 · ذمم موردين 100 (للقابضة) — رأس مال 500 · إيراد 250 · مصروف 150 (منه للقابضة 100)
 */
trait ConsolidationFixture
{
    use GroupFixture;

    protected OdooCompany $of;   // دفترُ القابضة

    protected OdooCompany $by;   // دفترُ المصنع

    /** @var array<string, LegalEntity> */
    protected array $entity = [];

    protected function bootBooks(string $currency = 'KWD'): void
    {
        $this->bootGroup();
        $this->of = $this->src;
        $this->by = $this->source($this->sub, $currency);
        $this->synced($this->by);
        foreach ([[$this->head, $this->of], [$this->sub, $this->by]] as [$c, $s]) {
            $this->booksOn($c, $s);
            $this->closedThrough($c, '2026-06-30');
            foreach ([[1, '1010', 'النقد', 'asset_cash'], [2, '1200', 'العملاء', 'asset_receivable'], [3, '2100', 'الموردون', 'liability_payable'], [4, '4000', 'المبيعات', 'income'], [5, '5000', 'الخدمات', 'expense'], [6, '3000', 'رأس المال', 'equity'], [7, '1800', 'استثمارات', 'asset_non_current']] as [$id, $code, $name, $kind]) $this->account($id, $code, $name, $kind, $s);
        }
        $this->partner(20, 'شركة المصنع', $this->of);
        $this->partner(21, 'زبونٌ بعيد', $this->of);
        $this->partner(30, 'القابضة', $this->by);
        $in = ['currency_code' => $currency];
        $this->entry('2026-01-05', [[1, '1100', '0'], [7, '400', '0'], [6, '0', '1500']], [], $this->of);
        $this->entry('2026-06-10', [[2, '120', '0', ['partner_odoo_id' => 20]], [4, '0', '120', ['partner_odoo_id' => 20]]], [], $this->of);
        $this->entry('2026-06-12', [[2, '180', '0', ['partner_odoo_id' => 21]], [4, '0', '80', ['partner_odoo_id' => 21]], [1, '0', '100']], [], $this->of);
        $this->entry('2026-01-05', [[1, '500', '0'], [6, '0', '500']], $in, $this->by);
        $this->entry('2026-06-11', [[5, '100', '0', ['partner_odoo_id' => 30]], [3, '0', '100', ['partner_odoo_id' => 30]]], $in, $this->by);
        $this->entry('2026-06-20', [[1, '200', '0'], [5, '50', '0'], [4, '0', '250']], $in, $this->by);
        $this->entity = ['head' => $this->entityOf($this->head, 'القابضة ذ.م.م'), 'sub' => $this->entityOf($this->sub, 'المصنع ذ.م.م')];
        $this->owns($this->entity['sub'], 'القابضة', '80', $this->entity['head']);
        $this->owns($this->entity['sub'], 'شريك', '20');
    }

    protected function closedThrough(Company $c, string $day): void
    {
        CompanyFeatures::set($this->owner, Closings::FEATURE, (string) $c->id, true, 'تجربة');
        DB::table(PeriodLock::TABLE)->where('company_id', $c->id)->delete();
        DB::table(PeriodLock::TABLE)->insert(['id' => (string) Str::uuid(), 'company_id' => $c->id, 'through' => $day, 'state' => 'closed', 'asked_by' => $this->owner->id, 'asked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param array<string, mixed> $with */
    protected function settle(User $by, array $with = []): void
    {
        $seen = (string) (Setups::current($this->group)->version ?? 0);
        Setups::save($by, $this->group, $with + ['currency' => 'KWD', 'flow_rate' => 'average', 'equity_rate' => 'joined', 'basis' => 'سياسةُ المدقّق', 'investments' => [(string) $this->sub->id => 'carried'], 'seen' => $seen], [], [(string) $this->sub->id]);
    }

    protected function identified(User $by): void
    {
        Contacts::say($by, collect([$this->of]), (string) $this->of->connection_id, 20, (string) $this->sub->id, true, null);
        Contacts::say($by, collect([$this->by]), (string) $this->by->connection_id, 30, (string) $this->head->id, true, null);
    }

    /** يستبعد ٤٠٠ استثماراً مقابلَ ٨٠٪ من رأس مال ٥٠٠ @param array<string, mixed> $with */
    protected function investment(User $by, array $with = []): \App\Models\Group\GroupEntry
    {
        return Entries::write($by, $this->group, $with + ['kind' => 'investment', 'title' => 'استثمارُ المصنع', 'standing' => 1, 'subject' => (string) $this->sub->id, 'note' => 'عقدُ التأسيس',
            'lines' => [['line' => 'equity', 'company' => (string) $this->sub->id, 'debit' => '400'], ['line' => 'asset_non_current', 'company' => (string) $this->head->id, 'credit' => '400']]],
            [(string) $this->head->id, (string) $this->sub->id], ['2026-01-01', '2026-01-31']);
    }

    /** كلُّ ما يلزم لتكتمل @param array<string, mixed> $setup */
    protected function ready(User $by, array $setup = []): void
    {
        $this->settle($by, $setup);
        $this->identified($by);
        $this->investment($by);
    }

    /** @return array<string, mixed> */
    protected function built(string $from = '2026-06-01', string $to = '2026-06-30'): array
    {
        return Statement::live($this->group->fresh(), $from, $to)['content'];
    }

    /** @param array<string, mixed> $c @return array<string, ?string> عنوانُ السطر ⇒ مجموعُه */
    protected static function totals(array $c, string $of): array
    {
        return array_column(array_filter(Statement::sheet($c, true)[$of], fn (array $r) => $r['level'] !== 'heading'), 'total', 'label');
    }

    /** @param array<string, mixed> $c @return list<string> */
    protected static function why(array $c): array
    {
        return array_column($c['problems'], 'text');
    }

    protected function submitted(User $by, string $note = 'فرقُ فاتورةٍ لم تصل', string $from = '2026-06-01', string $to = '2026-06-30'): GroupRun
    {
        return \App\Support\Group\Runs::submit($by, $this->group->fresh(), $from, $to, Statement::live($this->group->fresh(), $from, $to)['hash'], $note);
    }
}
