<?php

namespace App\Support\Reports\Readers;

use App\Models\User;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Books\Window;
use App\Support\Reports\Charts\MoneyCharts;
use App\Support\Reports\ReportDefinition;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportReader;
use App\Support\Reports\ReportRun;

/** تقاريرُ «دفاتر الشركة»: القوائمُ والأعمارُ والتحصيلُ والنقد من `Metrics\Books` كما تقرؤها شاشاتُها */
final class BooksReader implements ReportReader
{
    private readonly Books $b;

    public function __construct(User $u, private readonly ReportDefinition $d, private readonly ReportFilters $f)
    {
        $this->b = Books::for($u, $f->company);
    }

    public function answer(): array
    {
        return match ($this->d->key) {
            'receivable', 'payable' => $this->aging(),
            'receipts' => $this->receipts(),
            'cash' => $this->cash(),
            default => $this->statement(),
        };
    }

    public function rows(int $page, int $per): array
    {
        [$b, $r, $day] = [$this->b, $this->range(), $this->range()->to()];
        if (in_array($this->d->key, ['receivable', 'payable'], true)) {
            $p = Aging::documents($b, $this->d->key, $day, null, null, $page, $per);

            return [array_map(fn (array $x) => ReportRun::row(['name' => $x['name']] + ($b->names ? ['party' => $x['party']] : []) + ['entry_day' => $x['entry_day'], 'due_day' => $x['due_day'],
                'days_late' => $x['days_late'], 'amount' => $x['amount'], 'residual' => $x['residual']]), $p?->items() ?? []), $p?->total() ?? 0];
        }
        if ($this->d->key === 'receipts') {
            $p = Receipts::documents($b, $r, $page, $per);

            return [array_map(fn (array $x) => ReportRun::row(['name' => $x['name'], 'day' => $x['day']] + ($b->names ? ['party' => $x['party']] : []) + ['journal' => $x['journal'], 'amount' => $x['amount'], 'currency' => $x['currency']]), $p?->items() ?? []), $p?->total() ?? 0];
        }
        $all = $this->d->key === 'cash'
            ? array_map(fn (array $x) => ReportRun::row(['code' => $x['code'], 'label' => $x['name'], 'amount' => $x['amount']], BooksScreen::linesUrl($b->companyId, $x['open'])), $this->read()['accounts'])
            : array_map(fn (array $l) => ReportRun::row(['code' => $l['code'], 'label' => $l['label']] + $l['amounts'] + ['note' => $l['note']], BooksScreen::linesUrl($b->companyId, $l['open']), $l['level']), $this->read()['lines']);

        return [array_slice($all, ($page - 1) * $per, $per), count($all)];
    }

    private function range(): \App\Support\Metrics\DateRange
    {
        return $this->f->range ?? throw new \LogicException('تقريرُ دفاترَ بلا فترة');
    }

    /** القراءةُ مرّةً للجواب والصفوف @return array<string, mixed> */
    private function read(): array
    {
        return $this->b->once('report', fn () => match ($this->d->key) {
            'receivable', 'payable' => Aging::summary($this->b, $this->d->key, $this->range()->to()),
            'receipts' => Receipts::compare($this->b, $this->range(), $this->f->compare()),
            'cash' => Cash::at($this->b, $this->range()->to()),
            default => Statements::of($this->b, $this->d->key, $this->range(), $this->f->compare()),
        });
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function frame(array $s, Window $w, string $route, array $args = []): array
    {
        return ['state' => $s['state'], 'reason' => $s['reason'], 'definition' => $s['definition'], 'currency' => $s['currency'], 'complete_through' => $s['complete_through'],
            'complete' => $w->stop === null && $w->whole && $w->held === 0, 'notes' => $s['notes'], 'gaps' => array_column($s['gaps'] ?? [], 'text'),
            'source_url' => route($route, $args + $this->f->link(), false)] + ($this->d->atDay ? ['as_of' => $s['period']['to']] : ['period' => $s['period']]);
    }

    /** @return array<string, mixed> */
    private function statement(): array
    {
        $s = $this->read();
        $w = $this->d->atDay ? $this->b->at('books', $this->range()->to()) : $this->b->during('books', $this->range());
        $g = $s['figures'];
        $m = fn (string $label, string $k) => ReportRun::measure($label, $g[$k] ?? null, 'money', $g['previous'][$k] ?? null);

        return $this->frame($s, $w, 'companybooks.statement', ['kind' => $this->d->key]) + [
            'comparison' => $s['comparison'] ?? null, 'comparison_reason' => $s['comparison_reason'] ?? null,
            'headline' => $g === null ? null : match ($this->d->key) {
                'profit' => ReportRun::measure('الربح في الدفاتر', $g['net'], 'money', $g['previous']['net'] ?? null, $g),
                'balance' => $m('مجموع الأصول', 'assets'),
                'trial' => $m('ما تحرّك مديناً في الفترة', 'debit'),
                default => $m('صافي حركة النقد', 'net'),
            },
            'measures' => $g === null ? [] : match ($this->d->key) {
                'profit' => [$m('إيراد الدفاتر', 'income'), $m('تكلفة المبيعات', 'cost_of_sales'), $m('المصروفات', 'expenses')],
                'balance' => [$m('مجموع الالتزامات', 'liabilities'), $m('مجموع حقوق الملكيّة', 'equity')],
                'trial' => [$m('رصيد أوّل الفترة', 'opening'), $m('ما تحرّك دائناً', 'credit'), $m('رصيد آخر الفترة', 'closing')],
                default => [$m('النقد أوّلَ الفترة', 'opening'), $m('النقد آخرَ الفترة', 'closing')],
            },
            'columns' => [ReportRun::column('label', 'البند'), ReportRun::column('code', 'الرمز'), ...array_map(fn ($k, $n) => ReportRun::column((string) $k, $n, 'money'), array_keys($s['columns']), $s['columns']), ReportRun::column('note', 'ملاحظة')],
            'charts' => $g === null ? [] : MoneyCharts::of($s)];
    }

    /** @return array<string, mixed> */
    private function aging(): array
    {
        $s = $this->read();
        $n = fn (string $label, string $k, string $type = 'money') => ReportRun::measure($label, $s[$k] === null ? null : (string) $s[$k], $type);

        return $this->frame($s, $this->b->at('aging', $this->range()->to()), 'companybooks.aging', ['side' => $this->d->key, 'by' => 'documents']) + [
            'headline' => $s['total'] === null ? null : $n($s['label'], 'total'),
            'measures' => $s['total'] === null ? [] : [$n('المتأخّر', 'overdue'), $n('دفعاتٌ لم تُطابَق', 'unapplied'), $n('عددُ السطور المفتوحة', 'documents', 'count'),
                ...array_map(fn (array $x) => ReportRun::measure($x['label'], $x['amount']), $s['buckets'])],
            'columns' => [ReportRun::column('name', 'القيد'), ...($this->b->names ? [ReportRun::column('party', 'الطرف')] : []), ReportRun::column('entry_day', 'يوم القيد', 'day'), ReportRun::column('due_day', 'الاستحقاق', 'day'),
                ReportRun::column('days_late', 'أيّام التأخّر', 'count'), ReportRun::column('amount', 'المبلغ', 'money'), ReportRun::column('residual', 'المتبقّي', 'money')]];
    }

    /** @return array<string, mixed> */
    private function receipts(): array
    {
        $s = $this->read();

        return $this->frame($s, $this->b->during('payments', $this->range()), 'companybooks.receipts') + [
            'comparison' => $s['comparison'], 'comparison_reason' => $s['comparison_reason'],
            'headline' => $s['current'] === null ? null : ReportRun::measure($s['label'], $s['current'], 'money', $s['previous'], $s),
            'measures' => $s['count'] === null ? [] : [ReportRun::measure('عددُ الدفعات', (string) $s['count'], 'count')],
            'columns' => [ReportRun::column('name', 'الدفعة'), ReportRun::column('day', 'اليوم', 'day'), ...($this->b->names ? [ReportRun::column('party', 'العميل')] : []), ReportRun::column('journal', 'الدفتر'),
                ReportRun::column('amount', 'المبلغ', 'money'), ReportRun::column('currency', 'العملة')]];
    }

    /** @return array<string, mixed> */
    private function cash(): array
    {
        $s = $this->read();

        return $this->frame($s, $this->b->at('books', $this->range()->to()), 'companybooks.index') + [
            'headline' => $s['total'] === null ? null : ReportRun::measure($s['label'], $s['total']),
            'columns' => [ReportRun::column('label', 'الحساب'), ReportRun::column('code', 'الرمز'), ReportRun::column('amount', 'الرصيد', 'money')]];
    }
}
