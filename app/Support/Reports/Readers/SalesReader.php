<?php

namespace App\Support\Reports\Readers;

use App\Models\User;
use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesAnswer;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Reports\ReportDefinition;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportReader;
use App\Support\Reports\ReportRun;
use App\Support\Sources\MirrorScope;

/** المبيعاتُ المؤكّدة والمفوترة من `SalesMetrics`: الصفوفُ مجموعاتُ التفصيل ومعها «غير ذلك» وفرقُ التقريب، فمجموعُها هو الرقم */
final class SalesReader implements ReportReader
{
    private ?SalesAnswer $a = null;

    private ?Coverage $arrived = null;

    public function __construct(private readonly User $u, private readonly ReportDefinition $d, private readonly ReportFilters $f)
    {
    }

    private function read(): SalesAnswer
    {
        $f = $this->f->f;

        return $this->a ??= SalesMetrics::compare($this->u, new SalesQuestion(ReportFilters::METRICS[$this->d->key], $f['company'], $f['from'], $f['to'], $f['compare'], $f['by'], SalesQuestion::MAX_LIMIT, $f['span']));
    }

    public function answer(): array
    {
        $a = $this->read()->toArray();
        // رقمُ الفترة معلومٌ وإن غابت المقارنةُ وحدَها: يُعرض ويُقال سببُ غيابها
        $known = $a['current'] !== null;

        return ['state' => $known ? 'ok' : $a['state'], 'reason' => $known ? null : $a['reason'], 'definition' => $a['definition'], 'currency' => $a['currency'], 'period' => $a['period'], 'comparison' => $a['comparison'],
            'comparison_reason' => $known && $a['previous'] === null ? $a['reason'] : null, 'complete_through' => $a['complete_through'],
            'complete' => $known && $this->awaits() === null && $this->arrived()->held === 0,
            'headline' => $known ? ReportRun::measure($a['label'], $a['current'], 'money', $a['previous'], $a) : null,
            'columns' => [ReportRun::column('label', SalesQuestion::BY[$this->f->f['by']]), ReportRun::column('current', 'هذه الفترة', 'money'), ReportRun::column('previous', 'المقابلة', 'money'),
                ReportRun::column('delta', 'الفرق', 'money'), ReportRun::column('share', 'حصّتُه من الفرق', 'percent')],
            'notes' => [...$a['notes'], ...($a['groups_reason'] === null || ! $known ? [] : ['بلا تفصيل: ' . $a['groups_reason']['text'] . '.'])],
            'source_url' => route('companysales.index', ['metric' => $a['metric']] + $this->f->link(), false)];
    }

    public function rows(int $page, int $per): array
    {
        return array_map(fn (array $r) => ReportRun::row(['label' => $r['label'], 'current' => $r['current'], 'previous' => $r['previous'], 'delta' => $r['delta'], 'share' => $r['share']]), array_slice($this->read()->groups, ($page - 1) * $per, $per));
    }

    public function count(): int
    {
        return count($this->read()->groups);
    }

    public function hold(int $limit): string
    {
        return sha1(serialize($this->read()->groups));
    }

    public function awaits(): ?string
    {
        $c = $this->arrived();

        return $c->isOk() && $c->asOf < $this->f->range?->to() ? $c->through?->toIso8601String() : null;
    }

    private function arrived(): Coverage
    {
        return $this->arrived ??= Coverage::of(MirrorScope::sources($this->u, [$this->f->company]), MetricRegistry::get(ReportFilters::METRICS[$this->d->key])->entityGroups);
    }
}
