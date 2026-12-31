<?php

namespace App\Support\Insights\Strategy\Flow;

use App\Models\User;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Planning\Settling;
use App\Support\Money\CurrencyCode;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;

/** **من الفاتورة إلى التحصيل** — كم يمضي حتى تُسدَّد فاتورةُ العميل، وكم ينتظر الآن. من تسويات دفاتر أودو (`Settling`) لا من شرط الدفع */
final class Collecting
{
    /** @return array{state: string, reason: ?string, as_of: ?string, settled: int, half: ?int, most: ?int, open: ?string, documents: int, overdue: ?string, unapplied: ?string, currency: string}|null null = لا يقرأ دفاترَ هذه الشركة */
    public static function of(User $u, string $companyId): ?array
    {
        if (MirrorScope::areaCompanies('books', $u, [$companyId]) === []) return null;
        $b = Books::for($u, $companyId);
        $day = CarbonImmutable::now((string) config('app.timezone'))->subDay()->toDateString();
        $s = Aging::summary($b, 'receivable', $day);
        $out = ['state' => $s['state'], 'reason' => $s['reason'], 'as_of' => $s['as_of'], 'settled' => 0, 'half' => null, 'most' => null, 'open' => $s['total'], 'documents' => (int) $s['documents'], 'overdue' => $s['overdue'], 'unapplied' => $s['unapplied'], 'currency' => CurrencyCode::label((string) $b->currency)];
        if ($s['state'] !== 'ok') return $out;

        $lines = [];
        foreach ($b->ledger->sources as $src) {
            $accounts = $b->ledger->idsOf($src, [Aging::SIDES['receivable']]);
            if ($accounts === []) continue;
            foreach (Aging::open($src, $accounts, (string) $s['as_of'])->orderBy('r.due')->orderBy('r.line')->get(['r.partner', 'r.entry', 'r.due', 'r.rest']) as $r) {
                if (Ledger::decimal($r->rest)->isPositive()) $lines[] = ['key' => $src->id . ':' . (int) $r->partner, 'entry' => substr((string) $r->entry, 0, 10), 'due' => substr((string) $r->due, 0, 10)];
            }
        }
        $habit = Settling::read($b, 'receivable', (string) $s['as_of'], $lines);

        return ['settled' => $habit->settled(), 'half' => $habit->lag(), 'most' => $habit->lag(80)] + $out;
    }
}
