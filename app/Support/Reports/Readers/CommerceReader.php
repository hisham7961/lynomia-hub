<?php

namespace App\Support\Reports\Readers;

use App\Models\User;
use App\Support\Insights\Commerce\StockScreen;
use App\Support\Metrics\Commerce\AbcRanking;
use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Unavailable;
use App\Support\Reports\ReportDefinition;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportReader;
use App\Support\Reports\ReportRun;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;

/** المخزونُ والعملاءُ وحصصُ الأصناف: من `StockScreen` و`CustomerBook` و`ProductClasses` كما تقرؤها شاشاتُها */
final class CommerceReader implements ReportReader
{
    /** @var array<string, mixed>|null */
    private ?array $s = null;

    private ?CustomerBook $book = null;

    private ?StockBook $stock = null;

    /** أصفوفُ المخزون كلُّها في `$s`؟ (`hold`) */
    private bool $whole = false;

    public function __construct(private readonly User $u, private readonly ReportDefinition $d, private readonly ReportFilters $f)
    {
    }

    private function book(): CustomerBook
    {
        return $this->book ??= CustomerBook::forReader($this->u, $this->f->company);
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        return $this->s ??= match ($this->d->key) {
            'stock' => StockScreen::read($this->u, $this->f->company, $this->f->f['state'], 1),
            'classes' => ProductClasses::forReader($this->u, $this->f->company),
            'customers' => $this->book()->segments(),
            default => $this->book()->lapsed(),
        };
    }

    public function answer(): array
    {
        $s = $this->read();
        $ok = $s['state'] === 'ok';
        $n = fn (string $label, int $v) => ReportRun::measure($label, (string) $v, 'count');
        $base = ['state' => $s['state'], 'reason' => $s['reason'], 'currency' => $s['currency'] ?? null, 'period' => $s['window'] ?? null,
            'complete' => $ok && ! array_filter($this->parts(), fn (Coverage $c) => ! $c->isOk() || $c->held > 0 || self::late($c))];
        if ($this->d->key === 'stock') {
            return ['as_of' => $s['stock']['as_of'], 'complete_through' => $s['stock']['complete_through'],
                'definition' => 'المتاحُ في المواقع الداخلية بمعدّل بيعه في ' . StockBook::RATE_DAYS . ' يوماً مكتملاً',
                'headline' => $ok ? $n('أصنافٌ تحتاج قراراً', $s['counts']['needs']) : null,
                'measures' => $ok ? array_map(fn (string $k, string $label) => $n($label, $s['counts'][$k]), array_keys(StockBook::STATES), array_values(StockBook::STATES)) : [],
                'columns' => [ReportRun::column('name', 'الصنف'), ReportRun::column('state', 'الحال'), ReportRun::column('free', 'المتاح', 'number'), ReportRun::column('unit', 'الوحدة'), ReportRun::column('rate', 'البيع اليوميّ', 'number'),
                    ReportRun::column('cover', 'يكفي أيّاماً', 'count'), ReportRun::column('incoming', 'في الطريق', 'number'), ReportRun::column('arrives', 'يصل', 'day'), ReportRun::column('suggest', 'اطلب نحو', 'number'), ReportRun::column('why', 'السبب')],
                // بنصّ شاشة المخزون: أيُّ رقمٍ غاب ولماذا، لا «لا تملك صلاحيةَ هذا الرقم» فوق صفوفٍ ظاهرة
                'notes' => array_values(array_unique([...$s['stock']['notes'], ...($s['sales']['state'] === 'ok' ? $s['sales']['notes'] : ["معدّلُ البيع غيرُ معلوم: {$s['sales']['reason']}. المعروضُ الكميّاتُ وحدَها."]),
                    ...($s['purchases']['state'] === 'ok' ? $s['purchases']['notes'] : ["ما طُلب من المورّدين غيرُ معلوم: {$s['purchases']['reason']}. فلا تُقترح كميّة، ولا يُحكم على صنفٍ قد يكون توريدُه في الطريق."])])),
                'source_url' => route('companystock.index', $this->f->link(), false)] + $base;
        }
        [$c] = $this->parts();
        $base += ['complete_through' => $c->through?->toIso8601String(), 'notes' => $c->notes];

        return $base + match ($this->d->key) {
            'classes' => ['definition' => 'المبيعاتُ المؤكّدة قبل الضريبة لآخر سنةٍ مكتملة، ومن يصنع أوّلَها',
                'headline' => $ok && $s['total'] !== null ? ReportRun::measure('مبيعاتُ الأصناف في سنة', $s['total']) : null,
                'measures' => $ok ? [...array_map(fn (string $k, array $x) => ReportRun::measure($k === '-' ? AbcRanking::CLASSES[$k] : 'الفئة ' . AbcRanking::CLASSES[$k], $x['amount']), array_keys($s['classes']), $s['classes']),
                    ...($s['unnamed'] === null ? [] : [ReportRun::measure('بيع بلا منتجٍ مسمّى، خارجَ المجموع', $s['unnamed'])])] : [],
                'columns' => [ReportRun::column('name', 'الصنف'), ReportRun::column('class', 'الفئة'), ReportRun::column('amount', 'المبيعات', 'money'), ReportRun::column('share', 'الحصّة', 'percent'), ReportRun::column('cumulative', 'التراكميّ', 'percent')],
                'source_url' => route('companysales.classes', $this->f->link(), false)],
            'customers' => ['definition' => 'كلُّ عميلٍ في شريحةٍ واحدة: متى آخرُ أمر، وكم أمراً، وبكم، في آخر سنةٍ مكتملة',
                'headline' => $ok ? ReportRun::measure('ما اشتراه العملاء في سنة', $s['total']) : null,
                'measures' => $ok ? [$n('عددُ العملاء', $s['customers']), ...($s['unnamed'] === null ? [] : [ReportRun::measure('منه بلا عميلٍ مسجَّل', $s['unnamed']['amount'])])] : [],
                'columns' => [ReportRun::column('label', 'الشريحة'), ReportRun::column('customers', 'العملاء', 'count'), ReportRun::column('amount', 'المبيعات', 'money'), ReportRun::column('share', 'الحصّة', 'percent')],
                'source_url' => route('companycustomers.index', $this->f->link(), false)],
            default => ['definition' => 'من كان يشتري بانتظام، ومضى على آخر أمرٍ له ثلاثةُ أضعاف فجوته المعتادة',
                'headline' => $ok ? $n('توقّفوا عن الشراء', count($s['rows'])) : null,
                'measures' => $ok ? [$n('منهم من الأكبر شراءً', count(array_filter($s['rows'], fn (array $r) => $r['important']))), $n('يشترون بانتظام', $s['regular'])] : [],
                'columns' => [ReportRun::column('name', 'العميل'), ReportRun::column('last', 'آخرُ أمر', 'day'), ReportRun::column('silent', 'أيّام الصمت', 'count'), ReportRun::column('every', 'وكان كلَّ (يوماً)', 'count'), ReportRun::column('amount', 'اشترى في سنتين', 'money')],
                'source_url' => route('companycustomers.records', $this->f->link() + ['list' => 'lapsed'], false)],
        };
    }

    public function rows(int $page, int $per): array
    {
        if ($this->d->key === 'stock') {
            $some = $this->whole ? array_slice($this->read()['rows']->items(), ($page - 1) * $per, $per) : StockScreen::read($this->u, $this->f->company, $this->f->f['state'], $page, '', $per)['rows']->items();

            return array_map(fn (array $r) => ReportRun::row(['name' => $r['name'], 'state' => StockBook::STATES[$r['state']], 'free' => $r['free'], 'unit' => $r['unit'], 'rate' => $r['rate'], 'cover' => $r['cover'], 'incoming' => $r['incoming'],
                'arrives' => $r['arrives'], 'suggest' => $r['suggest'], 'why' => $r['why'] ?? $r['suggest_why'] ?? $r['rate_why']], route('companystock.item', ['company' => $this->f->company, 'item' => $r['key']], false)), $some);
        }
        $part = array_slice($this->all(), ($page - 1) * $per, $per, true);
        if ($this->d->key === 'customers') return array_values(array_map(fn (array $x) => ReportRun::row(['label' => $x['label'], 'customers' => $x['customers'], 'amount' => $x['amount'], 'share' => $x['share']]), $part));
        $keys = array_map('strval', array_keys($part));
        $names = $this->d->key === 'classes' ? ProductClasses::labels($this->u, $this->f->company, $keys) : $this->book()->labels($keys);

        return array_map(fn (string $k, array $r) => ReportRun::row($this->d->key === 'classes'
            ? ['name' => $names[$k], 'class' => AbcRanking::CLASSES[$r['class']], 'amount' => $r['amount'], 'share' => $r['share'], 'cumulative' => $r['cumulative']]
            : ['name' => $names[$k], 'last' => $r['last'], 'silent' => $r['silent'], 'every' => $r['every'], 'amount' => $r['amount']]), $keys, array_values($part));
    }

    public function count(): int
    {
        return $this->d->key === 'stock' ? $this->read()['rows']->total() : count($this->all());
    }

    public function hold(int $limit): string
    {
        // كتابُ المخزون يُحسب كلُّه لكلِّ صفحة: فيُقرأ مرّةً بصفوفه كلِّها
        if ($this->d->key === 'stock') [$this->s, $this->whole] = [StockScreen::read($this->u, $this->f->company, $this->f->f['state'], 1, '', max(1, $limit)), true];

        return $this->read()['state'] !== 'ok' ? '' : sha1(serialize($this->whole ? $this->read()['rows']->items() : $this->all()));
    }

    public function awaits(): ?string
    {
        foreach ($this->parts() as $c) if (self::late($c)) return $c->through?->toIso8601String();

        return null;
    }

    /** يصل ولم يبلغ أمس */
    private static function late(Coverage $c): bool
    {
        return $c->isOk() && $c->asOf < CarbonImmutable::now((string) config('app.timezone'))->subDay()->toDateString();
    }

    /** ما يُجمع في غير المخزون @return array<array-key, array<string, mixed>> */
    private function all(): array
    {
        return $this->read()[['customers' => 'segments', 'classes' => 'entries'][$this->d->key] ?? 'rows'];
    }

    /**
     * حداثةُ ما يُبنى عليه التقرير. وفي المخزون ما يقرؤه صاحبُه ويوجد في أودو: مشترياتٌ محجوبةٌ عنه أو لا تطبيقَ لها لن تصل
     * بالانتظار، فتُقال في الملاحظات ولا يُعدّ بها المصدرُ ناقصاً.
     *
     * @return non-empty-list<Coverage>
     */
    private function parts(): array
    {
        // حصصُ الأصناف والعملاءُ من أوامر البيع، ومعها الأطرافُ للعملاء
        if ($this->d->key !== 'stock') return [$this->d->key === 'classes' ? Coverage::of(MirrorScope::sources($this->u, [$this->f->company])) : $this->book()->coverage];
        $b = $this->stock ??= StockBook::forReader($this->u, $this->f->company);

        return [$b->stock, ...array_filter([$b->sales, $b->purchases], fn (Coverage $c) => ! in_array($c->state, [Unavailable::NOT_PERMITTED, Unavailable::NOT_INSTALLED], true))];
    }
}
