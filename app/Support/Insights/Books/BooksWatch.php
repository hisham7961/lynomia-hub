<?php

namespace App\Support\Insights\Books;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **راصدُ الدفاتر** — أربعُ قواعدَ معلنةٍ على دفتر أمس، ولكلٍّ تنبيهٌ واحدٌ للشركة يُغلق حين تزول.
 *
 *  - `overdue`: ما تأخّر على العملاء أكثرَ من ٦٠ يوماً بلغ العتبةَ من المستحقّ لنا.
 *  - `unbalanced`: قيدٌ مرحّلٌ مدينُه غيرُ دائنه.
 *  - `suspense`: بندٌ بنكيٌّ بقي مفتوحاً في حسابٍ وسيطٍ أكثرَ من ٣٠ يوماً.
 *  - `cash_negative`: حسابُ نقدٍ رصيدُه الدفتريّ سالب.
 *
 * والمجهولُ لا يُنبّه ولا يُشفي: دفترٌ لم يكتمل استيرادُ أمسِه، أو أعمارٌ لا تطابق حساباتِها، يُبقي التنبيهَ على حاله.
 * والنصُّ بلا مبالغ ولا أسماء أطراف: يبلغ من قد لا يملك رؤيتَها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/Checks/{EntriesBalance,UnreconciledItems}.php
 */
final class BooksWatch
{
    public const FEATURE = 'books.watch';
    public const DOMAIN = 'books';
    public const KINDS = ['overdue', 'unbalanced', 'suspense', 'cash_negative'];
    public const OPEN_AFTER_DAYS = 30;

    /** تقريبُ أودو لا يُسمّى اختلالاً */
    private const TOLERANCE = '0.0005';

    private const REOPEN_MINUTES = 7 * 1440;

    public static function threshold(): int
    {
        return max(1, min(100, (int) setting('books.watch_overdue_pct', '25')));
    }

    public static function key(string $kind, string $companyId): string
    {
        return "books.{$kind}:{$companyId}";
    }

    /** @return array<string, string> القاعدةُ ⇒ off · unknown · fine · raised · updated · reopened · unavailable */
    public static function check(string $companyId): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null || ! self::watched($companyId)) {
            foreach (self::KINDS as $k) AlertEngine::settle(self::key($k, $companyId));

            return array_fill_keys(self::KINDS, 'off');
        }
        $b = Books::forCompany($companyId);
        $day = CarbonImmutable::now(config('app.timezone'))->subDay()->toDateString();
        $name = trim((string) ($company->name_ar ?: $company->name_en));
        $out = [];
        foreach (self::KINDS as $k) {
            $w = $b->at($k === 'overdue' || $k === 'suspense' ? 'aging' : 'books', $day);
            $found = $w->stop !== null || ! $w->whole ? null : match ($k) {
                'overdue' => self::overdue($b, $day),
                'unbalanced' => $w->held > 0 ? null : self::unbalanced($b, $day),   // قيدٌ حُجز بعضُه ليس مختلّاً
                'suspense' => self::suspense($b, $day),
                'cash_negative' => self::cashNegative($b, $day),
            };
            if ($found === null) {
                $out[$k] = 'unknown';
            } elseif ($found === false) {
                AlertEngine::settle(self::key($k, $companyId));
                $out[$k] = 'fine';
            } else {
                $out[$k] = AlertEngine::raise(self::key($k, $companyId), ['title' => str_replace('{name}', $name, $found['title']), 'body' => $found['body'], 'module' => 'entries', 'company_id' => $companyId,
                    'severity' => $found['severity'], 'domain' => self::DOMAIN, 'subject' => $name, 'fields' => $found['fields'] ?? [], 'link' => $found['link'],
                    'recipients' => self::readers($companyId), 'reopen_after_min' => self::REOPEN_MINUTES])['outcome'];
            }
        }

        return $out;
    }

    public static function watched(string $companyId): bool
    {
        return CompanyFeatures::on(self::FEATURE, $companyId) && MirrorScope::areaForCompany(Books::AREA, $companyId)->isNotEmpty();
    }

    /** المفعَّلةُ، وما أُطفئ أو فُكّ ربطُه وبقي له تنبيهٌ مفتوح @return list<string> */
    public static function companies(?string $only = null): array
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('status', '!=', 'resolved')
            ->whereNotNull('company_id')->when($only !== null, fn ($q) => $q->where('company_id', $only))->orderBy('id')->pluck('company_id')->map('strval')->all();

        return array_values(array_unique([...CompanyFeatures::onlyEnabled(self::FEATURE, $only === null ? null : [$only]), ...$open]));
    }

    /** @return array<string, mixed>|false|null */
    private static function overdue(Books $b, string $day): array|false|null
    {
        $s = Aging::summary($b, 'receivable', $day);
        if ($s['state'] !== 'ok' || $s['gaps'] !== []) return null;
        $total = BigDecimal::of($s['total']);
        if (! $total->isPositive()) return false;
        $late = array_column($s['buckets'], 'amount', 'key');
        $pct = BigDecimal::of($late['d90'])->plus($late['older'])->multipliedBy(100)->dividedBy($total, 1, RoundingMode::HalfUp);
        if ($pct->isLessThan(self::threshold())) return false;

        // دفعاتٌ غيرُ مطابَقةٍ تُنقص المجموعَ فقط، فقد تتجاوز النسبةُ المئة
        return ['title' => 'ذممٌ متأخّرة في دفاتر {name}: ' . $pct . '% من المستحقّ لنا', 'severity' => 'high', 'fields' => ['total'],
            'body' => "ما تأخّر أكثرَ من ٦٠ يوماً بلغ {$pct}% من المستحقّ لنا في نهاية {$day}، والعتبةُ " . self::threshold() . '%. افتح الأعمارَ لترى على من ومنذ متى.',
            'link' => route('companybooks.aging', ['company' => $b->companyId, 'side' => 'receivable', 'day' => $day], false)];
    }

    /** @return array<string, mixed>|false */
    private static function unbalanced(Books $b, string $day): array|false
    {
        $n = 0;
        $names = [];
        $tolerance = Ledger::exactly(self::TOLERANCE);
        foreach ($b->sources as $s) {
            $q = Ledger::posted($s)->where('l.entry_day', '<', Ledger::after($day))->groupBy('l.move_odoo_id')->havingRaw('abs(sum(' . Ledger::exactly('l.debit') . ') - sum(' . Ledger::exactly('l.credit') . ")) >= {$tolerance}")
                ->selectRaw('l.move_odoo_id as move, max(l.odoo_id) as line');
            $bad = $q->orderByDesc('move')->limit(200)->get();
            $n += $bad->count();
            foreach (DB::table('odoo_ledger_lines')->where('connection_id', $s->connection_id)->whereIn('odoo_id', $bad->take(3)->pluck('line')->all())->orderByDesc('move_odoo_id')->pluck('move_name') as $x) $names[] = (string) ($x ?: '—');
        }
        if ($n === 0) return false;

        return ['title' => $n === 1 ? 'قيدٌ غيرُ متوازنٍ في دفاتر {name}' : 'قيودٌ غيرُ متوازنةٍ في دفاتر {name}، عددُها ' . ($n >= 200 ? '200 أو أكثر' : $n), 'severity' => 'high',
            'body' => 'مدينُ القيد لا يساوي دائنَه: ' . implode('، ', array_slice($names, 0, 3)) . ($n > 3 ? ' وغيرُها' : '') . '. راجعه في أودو؛ فإن كان متوازناً هناك فقد وصل بعضُه فقط، وأعِد الاستيراد.',
            'link' => route('companybooks.statement', ['kind' => 'trial', 'company' => $b->companyId], false)];
    }

    /**
     * بنودٌ رحّلتها دفاترُ البنك والصندوق إلى حسابٍ متداولٍ وسيط وبقيت مفتوحة. والحسابُ يُعرف وسيطاً بأن فيه
     * ما طوبق فعلاً: المرآةُ لا تحمل علامةَ المطابقة من أودو، وحسابُ ضريبةٍ لا يُطابَق أبداً ليس معلَّقاً.
     *
     * @return array<string, mixed>|false|null
     */
    private static function suspense(Books $b, string $day): array|false|null
    {
        $before = CarbonImmutable::parse($day, 'UTC')->subDays(self::OPEN_AFTER_DAYS - 1)->toDateString();
        $n = $unknown = 0;
        $names = [];
        $first = null;
        foreach ($b->sources as $s) {
            $rows = Aging::open($s, $b->ledger->idsOf($s, ['asset_current', 'liability_current']), $day)->where('r.entry', '<', $before)
                ->join('odoo_ledger_lines as x', fn ($j) => $j->on('x.odoo_id', '=', 'r.line')->where('x.connection_id', $s->connection_id))
                ->leftJoin('odoo_journals as j', fn ($j) => $j->on('j.odoo_id', '=', 'x.journal_odoo_id')->where('j.connection_id', $s->connection_id))
                ->where(fn ($q) => $q->whereNull('j.type')->orWhereIn('j.type', ['bank', 'cash']))
                ->groupBy('r.account', 'j.type')->orderBy('r.account')->orderBy('j.type')->selectRaw('r.account as account, j.type as type, count(*) as n')->get();
            $clearing = self::matchedAccounts($s, $rows->pluck('account')->map(fn ($v) => (int) $v)->unique()->values()->all());
            foreach ($rows as $r) {
                if (! in_array((int) $r->account, $clearing, true)) continue;
                if ($r->type === null) {   // دفترُ يوميةٍ عند الشركة الأمّ لا يصل فرعَها: لا يُعرف أبنكيٌّ هو
                    $unknown += (int) $r->n;
                    continue;
                }
                $n += (int) $r->n;
                $a = $b->ledger->account((string) $s->id, (int) $r->account);
                $names[$s->id . ':' . $r->account] = '«' . trim(($a['code'] ?? '') . ' ' . $a['name']) . '»';
                $first ??= $s->id . ':' . $r->account;
            }
        }
        if ($n === 0) return $unknown > 0 ? null : false;

        return ['title' => 'بنودٌ بنكيّةٌ معلَّقةٌ في دفاتر {name}، عددُها ' . $n, 'severity' => 'medium',
            'body' => 'مضى عليها أكثرُ من ' . self::OPEN_AFTER_DAYS . ' يوماً بلا مطابقةٍ في حسابٍ وسيط: ' . implode('، ', array_slice($names, 0, 3)) . '. طابِقها في أودو مع كشف البنك، أو ألغِ الدفعةَ إن لم تتمّ.',
            'link' => route('companybooks.lines', ['company' => $b->companyId, 'account' => $first, 'to' => $day], false)];
    }

    /** ما طوبق سطرٌ واحدٌ منه على الأقلّ. و`leftJoin` تُلزم البدءَ من التسويات: السؤالُ لكلِّ حسابٍ يمسح الدفترَ مرّاتٍ @param list<int> $accounts @return list<int> */
    private static function matchedAccounts(OdooCompany $s, array $accounts): array
    {
        if ($accounts === []) return [];
        $found = [];
        foreach (['debit_line_odoo_id', 'credit_line_odoo_id'] as $end) {
            array_push($found, ...DB::table('odoo_reconciles as r')->leftJoin('odoo_ledger_lines as l', fn ($j) => $j->on('l.connection_id', '=', 'r.connection_id')->on('l.odoo_id', '=', "r.{$end}"))
                ->where('r.odoo_company_id', $s->id)->whereNull('r.removed_at')->groupBy('l.account_odoo_id')->orderBy('l.account_odoo_id')->pluck('l.account_odoo_id')->all());
        }

        return array_values(array_intersect($accounts, array_map('intval', $found)));
    }

    /** @return array<string, mixed>|false|null */
    private static function cashNegative(Books $b, string $day): array|false|null
    {
        $names = [];
        $known = false;
        $first = null;
        foreach ($b->ledger->accounts($day, $day) as $a) {
            if ($a->kind !== AccountKinds::CASH) continue;
            $known = true;
            if (! $a->closing()->isNegative()) continue;
            $names[] = '«' . trim(($a->code ?? '') . ' ' . $a->name) . '»';
            $first ??= $a->key;
        }
        if (! $known) return null;
        if ($names === []) return false;

        return ['title' => 'رصيدُ نقدٍ سالبٌ في دفاتر {name}', 'severity' => 'medium',
            'body' => 'في نهاية ' . $day . ' كان الرصيدُ الدفتريُّ سالباً في ' . implode('، ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' وغيرِها' : '') . '. إمّا سحبٌ على المكشوف، وإمّا قبضٌ لم يُقيَّد بعد.',
            'link' => route('companybooks.lines', ['company' => $b->companyId, 'account' => $first, 'to' => $day], false)];
    }

    /** من يقرأ هذه الدفاترَ من شاشتها، لا أكثر @return list<string> */
    private static function readers(string $companyId): array
    {
        $ids = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if (MirrorScope::areaCompanies(Books::AREA, $u, [$companyId]) !== []) $ids[] = (string) $u->id;
        }

        return $ids;
    }
}
