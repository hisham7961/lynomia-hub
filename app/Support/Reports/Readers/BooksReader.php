<?php

namespace App\Support\Reports\Readers;

use App\Models\User;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\Books\Window;
use App\Support\Metrics\Unavailable;
use App\Support\Reports\Charts\MoneyCharts;
use App\Support\Reports\ReportDefinition;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportReader;
use App\Support\Reports\ReportRun;
use Illuminate\Database\Query\Builder;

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

    /** @var list<string>|null سطورُ الذمم أو الدفعاتُ كلُّها كما قُرئت مرّةً: كلُّ سطرٍ نصٌّ، ففي الذاكرة مئةُ ألفٍ منها بلا ثقل */
    private ?array $held = null;

    /** @var list<string> */
    private array $cols = [];

    public function rows(int $page, int $per): array
    {
        if (! $this->isListed()) return array_slice($this->all(), ($page - 1) * $per, $per);
        $b = $this->b;
        $got = $this->held === null ? $this->lines()?->forPage($page, $per)->get() ?? collect()
            : collect(array_map(fn (string $s) => (object) array_combine($this->cols, (array) json_decode($s, true)), array_slice($this->held, ($page - 1) * $per, $per)));
        if ($this->d->key === 'receipts') {
            return array_map(fn (array $x) => ReportRun::row(['name' => $x['name'], 'day' => $x['day']] + ($b->names ? ['party' => $x['party']] : []) + ['journal' => $x['journal'], 'amount' => $x['amount'], 'currency' => $x['currency']]), Receipts::told($b, $got));
        }

        return array_map(fn (array $x) => ReportRun::row(['name' => $x['name']] + ($b->names ? ['party' => $x['party']] : []) + ['entry_day' => $x['entry_day'], 'due_day' => $x['due_day'],
            'days_late' => $x['days_late'], 'amount' => $x['amount'], 'residual' => $x['residual']]), Aging::told($b, $this->range()->to(), $got));
    }

    public function count(): int
    {
        return match ($this->d->key) {
            'receivable', 'payable' => Aging::count($this->b, $this->d->key, $this->range()->to()) ?? 0,
            'receipts' => Receipts::count($this->b, $this->range()),
            default => count($this->all()),
        };
    }

    public function hold(int $limit): string
    {
        if (! $this->isListed()) return $this->read()['state'] === 'ok' ? sha1(serialize($this->all())) : '';
        [$h, $this->held] = [hash_init('sha1'), []];
        foreach ($this->lines()?->limit($limit)->cursor() ?? [] as $r) {
            $r = (array) $r;
            $this->cols = array_keys($r);
            $this->held[] = $s = json_encode(array_values($r), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            hash_update($h, $s . "\n");
        }

        return hash_final($h);
    }

    public function awaits(): ?string
    {
        $w = $this->window();

        return $w->stop === Unavailable::SOURCE_BEHIND || ($w->stop === null && ! $w->whole) ? $w->through : null;
    }

    /** أصفوفُه سطورٌ من الدفتر (قد تبلغ عشراتِ الآلاف) لا جدولٌ محسوب؟ */
    private function isListed(): bool
    {
        return in_array($this->d->key, ['receivable', 'payable', 'receipts'], true);
    }

    private function lines(): ?Builder
    {
        return $this->d->key === 'receipts' ? Receipts::lines($this->b, $this->range()) : Aging::lines($this->b, $this->d->key, $this->range()->to());
    }

    /** @return list<array{level: string, cells: array<string, ?string>, url: ?string}> */
    private function all(): array
    {
        $id = $this->b->companyId;

        return $this->b->once('report-rows', fn () => $this->d->key === 'cash'
            ? array_map(fn (array $x) => ReportRun::row(['code' => $x['code'], 'label' => $x['name'], 'amount' => $x['amount']], BooksScreen::linesUrl($id, $x['open'])), $this->read()['accounts'])
            : array_map(fn (array $l) => ReportRun::row(['code' => $l['code'], 'label' => $l['label']] + $l['amounts'] + ['note' => $l['note']], BooksScreen::linesUrl($id, $l['open']), $l['level']), $this->read()['lines']));
    }

    /** ما وصل من أيّام السؤال */
    private function window(): Window
    {
        return match (true) {
            $this->d->key === 'receipts' => $this->b->during('payments', $this->range()),
            in_array($this->d->key, ['receivable', 'payable'], true) => $this->b->at('aging', $this->range()->to()),
            $this->d->atDay => $this->b->at('books', $this->range()->to()),
            default => $this->b->during('books', $this->range()),
        };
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
    private function frame(array $s, string $route, array $args = []): array
    {
        $w = $this->window();

        return ['state' => $s['state'], 'reason' => $s['reason'], 'definition' => $s['definition'], 'currency' => $s['currency'], 'complete_through' => $s['complete_through'],
            'complete' => $w->stop === null && $w->whole && $w->held === 0, 'notes' => $s['notes'], 'gaps' => array_column($s['gaps'] ?? [], 'text'),
            'source_url' => route($route, $args + $this->f->link(), false)] + ($this->d->atDay ? ['as_of' => $s['period']['to']] : ['period' => $s['period']]);
    }

    /** @return array<string, mixed> */
    private function statement(): array
    {
        $s = $this->read();
        $g = $s['figures'];
        $m = fn (string $label, string $k) => ReportRun::measure($label, $g[$k] ?? null, 'money', $g['previous'][$k] ?? null);

        return $this->frame($s, 'companybooks.statement', ['kind' => $this->d->key]) + [
            'comparison' => $s['comparison'] ?? null, 'comparison_reason' => $s['comparison_reason'] ?? null,
            'headline' => $g === null ? null : match ($this->d->key) {
                'profit' => ReportRun::measure('الربح في الدفاتر', $g['net'], 'money', $g['previous']['net'] ?? null, $g),
                'balance' => $m('مجموع الأصول', 'assets'),
                'expense_kinds', 'income_kinds' => ReportRun::measure($this->d->key === 'expense_kinds' ? 'مجموع المصروفات' : 'إيراد الدفاتر', $g['total'], 'money', $g['previous']['total'] ?? null, $g),
                RecordedTax::SHEET => $m('مجموعُ ضريبة المبيعات المسجَّلة', 'sale'),
                'trial' => $m('ما تحرّك مديناً في الفترة', 'debit'),
                default => $m('صافي حركة النقد', 'net'),
            },
            'measures' => $g === null ? [] : match ($this->d->key) {
                'profit' => [$m('إيراد الدفاتر', 'income'), $m('تكلفة المبيعات', 'cost_of_sales'), $m('المصروفات', 'expenses')],
                'expense_kinds', 'income_kinds' => [$m('غيرُ مصنَّف', 'unclassified'), ReportRun::measure('حساباتٌ لم تُصنَّف', (string) $g['accounts'], 'count')],
                RecordedTax::SHEET => [$m('مجموعُ ضريبة المشتريات المسجَّلة', 'purchase'), $m('سطورُ ضريبةٍ في قيودٍ أخرى', 'other'), ReportRun::measure('مستنداتٌ لا توافق سطورَها', (string) $g['differ'], 'count')],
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

        return $this->frame($s, 'companybooks.aging', ['side' => $this->d->key, 'by' => 'documents']) + [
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

        return $this->frame($s, 'companybooks.receipts') + [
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

        return $this->frame($s, 'companybooks.index') + [
            'headline' => $s['total'] === null ? null : ReportRun::measure($s['label'], $s['total']),
            'columns' => [ReportRun::column('label', 'الحساب'), ReportRun::column('code', 'الرمز'), ReportRun::column('amount', 'الرصيد', 'money')]];
    }
}
