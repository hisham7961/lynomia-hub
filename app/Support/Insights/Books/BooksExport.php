<?php

namespace App\Support\Insights\Books;

use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Platform\Modules\ModuleExport;
use Symfony\Component\HttpFoundation\Response;

/** تصديرُ القوائم والأعمار CSV عبر حزام التصدير القائم: صلاحيتُه وتجميدُه وساعاتُه وأثرُ تدقيقه، بوحدة القيود */
final class BooksExport
{
    public const MODULE = 'entries';
    public const LIMIT = 5000;

    public static function allowed(): bool
    {
        return hub_can(auth()->user(), self::MODULE, 'export') || hub_exporter();
    }

    /** @return Response|null null = لا أرقامَ تُصدَّر */
    public static function statement(Books $b, string $kind, DateRange $range, string $mode, string $company): ?Response
    {
        $s = Statements::of($b, $kind, $range, $mode);
        if ($s['state'] !== 'ok') return null;
        $rows = array_map(fn ($l) => [$l['code'], $l['label'], ...array_map(fn ($c) => $l['amounts'][$c] ?? null, array_keys($s['columns'])), $l['note']], $s['lines']);

        return self::send($b, (string) (BooksScreen::named($b, $kind)[0] ?? $s['label']), $kind, $company, $s, ['الرمز', 'البند', ...array_values($s['columns']), 'ملاحظة'], $rows, count($rows));
    }

    public static function aging(Books $b, string $side, string $day, string $company): ?Response
    {
        $s = Aging::summary($b, $side, $day);
        if ($s['state'] !== 'ok') return null;
        $docs = Aging::documents($b, $side, $day, null, null, 1, self::LIMIT);
        $rows = array_map(fn ($r) => [$r['name'], ...($b->names ? [$r['party']] : []), $r['entry_day'], $r['due_day'], (string) $r['days_late'], $r['amount'], $r['residual']], $docs?->items() ?? []);

        return self::send($b, $s['label'], $side, $company, $s, ['القيد', ...($b->names ? ['الطرف'] : []), 'يوم القيد', 'الاستحقاق', 'أيّام التأخّر', 'المبلغ', 'المتبقّي'], $rows, $docs?->total() ?? 0);
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  list<string>  $head
     * @param  list<list<?string>>  $rows
     */
    private static function send(Books $b, string $title, string $name, string $company, array $s, array $head, array $rows, int $total): Response
    {
        if ($stepUp = ModuleExport::exportBelt(self::MODULE, count($rows), "سطر من «{$title}» في دفاتر {$company} (CSV)", [], $b->companyId)) return $stepUp;

        $top = [[$title, $company, $b->currency], [isset($s['as_of']) || $s['kind'] === 'balance' ? 'في ' . $s['period']['to'] : "من {$s['period']['from']} إلى {$s['period']['to']}"], ...array_map(fn ($g) => ['تنبيه', $g['text']], $s['gaps']), ...array_map(fn ($n) => ['ملاحظة', $n], $s['notes'])];
        if ($total > count($rows)) $top[] = ['تنبيه', 'صُدّر أوّلُ ' . count($rows) . " من {$total}، الأقدمُ استحقاقاً أوّلاً"];

        return response()->streamDownload(function () use ($top, $head, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ([...$top, $head, ...$rows] as $row) fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '');
            fclose($out);
        }, "books-{$name}-{$s['period']['to']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** نصٌّ يبدأ بعلامةِ صيغةٍ يُحيَّد؛ والمبلغُ السالبُ رقمٌ يبقى رقماً */
    public static function cell(?string $v): string
    {
        $v = (string) $v;

        return $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && preg_match('/^-\d+(\.\d+)?$/', $v) !== 1 ? "'" . $v : $v;
    }
}
