<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Company;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Unavailable;
use App\Support\Ops\AlertEngine;
use App\Support\Ops\ErrorLog;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **تدقيقُ الدفاتر** — يسأل كلَّ فحصٍ عن كلِّ سنةٍ في الدفتر المستورد، الأحدثُ أوّلاً، ويكتب ما وُجد في السجلّ.
 *
 * السنةُ الجارية والتي قبلها كلَّ يوم، وما قبلهما كلَّ أسبوع. وما لم يكتمل استيرادُه في مدّتِه «لم يُفحص» بسببه، لا «سليم».
 * ولا يُصحَّح شيءٌ من هنا: ملاحظةٌ ودليلُها، والقرارُ لإنسان (`FindingDecision`)، والتصحيحُ في أودو.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/{BooksAudit,BooksSweep}.php
 */
final class BooksAudit
{
    public const FEATURE = 'books.audit';

    /** أوّلُ يومِ ما يُسأل عن حاله الآن: لا سنةَ له */
    public const NOW = '1970-01-01';

    private const YEARS = 40;
    private const AGAIN_DAYS = 7;
    private const REOPEN_MINUTES = 7 * 1440;

    public static function key(string $companyId): string
    {
        return "books.audit:{$companyId}";
    }

    public static function on(string $companyId): bool
    {
        return CompanyFeatures::on(self::FEATURE, $companyId) && MirrorScope::areaForCompany(Books::AREA, $companyId)->isNotEmpty();
    }

    /** المفعَّلةُ، وما أُطفئ وبقي له تنبيه @return list<string> */
    public static function companies(?string $only = null): array
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('dedup_key', 'like', self::key('') . '%')->where('status', '!=', 'resolved')->whereNotNull('company_id')
            ->when($only, fn ($q, $id) => $q->where('company_id', $id))->orderBy('id')->pluck('company_id')->map('strval')->all();

        return array_values(array_unique([...CompanyFeatures::onlyEnabled(self::FEATURE, $only === null ? null : [$only]), ...$open]));
    }

    /**
     * @param  int  $seconds  حدُّ الزمن: ما لم يُسأل عنه يُسأل عنه في التشغيل التالي
     * @return array{state: string, asked: int, left: int} state: off · busy · done
     */
    public static function run(string $companyId, int $seconds = 240): array
    {
        if (! self::on($companyId)) {
            AlertEngine::settle(self::key($companyId));

            return ['state' => 'off', 'asked' => 0, 'left' => 0];
        }
        $lock = Cache::lock('books-audit:' . $companyId, $seconds + 300);
        if (! $lock->get()) return ['state' => 'busy', 'asked' => 0, 'left' => 0];
        try {
            $until = microtime(true) + $seconds;
            $b = Books::forCompany($companyId);
            $todo = self::todo($b);
            $asked = 0;
            foreach ($todo as [$check, $from, $to]) {
                if ($asked > 0 && microtime(true) >= $until) break;
                FindingRegister::keep($companyId, $check, $from, $to, self::ask($b, $check, $from, $to));
                $asked++;
            }
            self::alert($companyId);

            return ['state' => 'done', 'asked' => $asked, 'left' => count($todo) - $asked];
        } finally {
            $lock->release();
        }
    }

    /**
     * ما يُسأل اليوم بترتيبه: الآن، ثم السنةُ الجارية، ثم التي قبلها، ثم الأقدمُ ممّا لم يُسأل عنه منذ أسبوع.
     *
     * @return list<array{0: string, 1: string, 2: string}> [الفحص، أوّلُ المدّة، آخرُها]
     */
    private static function todo(Books $b): array
    {
        $day = CarbonImmutable::now(config('app.timezone'))->subDay()->toDateString();
        $year = (int) substr($day, 0, 4);
        $since = array_filter([$b->since('books'), $b->since('invoices'), $b->since('payments'), $b->since('orders')]);
        $first = max($year - self::YEARS + 1, min($year, (int) substr($since === [] ? $day : min($since), 0, 4)));
        [$now, $yearly] = [array_keys(array_filter($all = AuditCatalogue::on($b->companyId), fn (array $c) => $c['now'] ?? false)), array_keys(array_filter($all, fn (array $c) => ! ($c['now'] ?? false)))];

        $out = array_map(fn (string $k) => [$k, self::NOW, $day], $now);
        $fresh = DB::table('books_checks')->where('company_id', $b->companyId)->where('checked_at', '>=', now()->subDays(self::AGAIN_DAYS))->where(fn ($q) => $q->whereNull('code')->orWhereNotIn('code', ['behind', 'held', 'failed']))
            ->get(['check_key', 'from_day'])->map(fn ($c) => $c->check_key . '|' . substr((string) $c->from_day, 0, 4))->flip();
        for ($y = $year; $y >= $first; $y--) {
            foreach ($yearly as $k) {
                if ($y >= $year - 1 || ! isset($fresh["{$k}|{$y}"])) $out[] = [$k, "{$y}-01-01", min($day, "{$y}-12-31")];
            }
        }

        return $out;
    }

    /** فحصٌ واحدٌ عن مدّة. وعطلُه لا يوقف غيرَه، ولا يصير «سليماً» */
    public static function ask(Books $b, string $check, string $from, string $to): AuditAnswer
    {
        foreach (AuditCatalogue::of($check)['needs'] as $group) {
            $w = $b->at($group, $to);
            if ($w->stop === Unavailable::BEFORE_COVERAGE) return AuditAnswer::skipped('before', 'لا شيءَ مستورداً من هذا الصنف في المدّة');
            if ($w->stop !== null) return AuditAnswer::skipped($w->stop, Unavailable::text($w->stop, $w->detail));
            if (! $w->whole) return AuditAnswer::skipped('behind', 'لم يكتمل استيرادُ ' . $to . ' بعد');
            if ($w->held > 0) return AuditAnswer::skipped('held', "صفوفٌ وصلت من أودو ولم تُحفظ بعد، عددُها {$w->held}: قد يكون وصل بعضُ السجلّ");
        }
        try {
            return self::answer(new AuditScope($b, $from, $to, CarbonImmutable::now(config('app.timezone'))->toDateString()), $check);
        } catch (\Throwable $e) {
            report($e);
            ErrorLog::capture('php', "تدقيق الدفاتر ({$check}): " . class_basename($e), $e->getFile(), $e->getLine());

            return AuditAnswer::skipped('failed', 'تعطّل الفحصُ وسُجّل الخطأ');
        }
    }

    private static function answer(AuditScope $a, string $check): AuditAnswer
    {
        return match ($check) {
            'entries_balance' => EntryChecks::balance($a),
            'numbering' => EntryChecks::numbering($a),
            'posting_dates' => EntryChecks::postingDates($a),
            'left_in_draft' => EntryChecks::drafts($a),
            'over_settled' => EntryChecks::overSettled($a),
            'unusual_entries' => EntryChecks::unusual($a),
            'document_totals' => DocumentChecks::totals($a),
            'payment_status' => DocumentChecks::paymentStatus($a),
            'credit_notes' => DocumentChecks::creditNotes($a),
            'exchange_rates' => DocumentChecks::exchangeRates($a),
            'cutoff' => DocumentChecks::cutoff($a),
            'revenue_agreement' => DocumentChecks::revenue($a),
            'duplicates' => PaymentChecks::duplicates($a),
            'unmatched_payments' => PaymentChecks::unmatched($a),
            'overdue' => StandingChecks::overdue($a),
            'suspense' => StandingChecks::suspense($a),
            'cash_negative' => StandingChecks::cash($a),
            'sold_below_cost' => OrderChecks::belowCost($a),
            'cost_missing' => OrderChecks::unwritten($a),
            default => throw new \InvalidArgumentException("فحصٌ غيرُ معروف: {$check}"),
        };
    }

    /** ما لا يُنبَّه إليه هنا: ما له تنبيهُه في رصد الدفاتر، وما هو عن رصيد البنك أو التكلفة: التنبيهُ يبلغ من حُجبا عنه @return list<string> */
    public static function silent(string $companyId): array
    {
        return array_values(array_unique([...(BooksWatch::watched($companyId) ? array_keys(AuditCatalogue::WATCHED) : []), ...AuditCatalogue::withCash(), ...AuditCatalogue::withCost()]));
    }

    /** تنبيهٌ واحدٌ للشركة ما بقيت ملاحظةٌ عاجلةٌ أو مهمّةٌ بلا قرار. بلا مبالغ ولا أسماء: يبلغ من قد لا يراها */
    public static function alert(string $companyId): void
    {
        $quiet = [...self::silent($companyId), ...array_keys(array_filter(AuditCatalogue::ALL, fn (array $c) => $c['severity'] === AuditCatalogue::LOW))];
        $n = BooksFindings::waiting($companyId)->whereNotIn('check_key', $quiet)->groupBy('check_key')->selectRaw('check_key, count(*) as n')->pluck('n', 'check_key')->map(fn ($v) => (int) $v)->all();
        if ($n === []) {
            AlertEngine::settle(self::key($companyId));

            return;
        }
        $company = Company::query()->find($companyId);
        $name = trim((string) ($company?->name_ar ?: $company?->name_en));
        $by = array_intersect_key(AuditCatalogue::ALL, $n);   // بترتيب الكتالوج
        $said = array_map(fn (string $k) => AuditCatalogue::ALL[$k]['title'] . ' (' . $n[$k] . ')', array_keys($by));
        AlertEngine::raise(self::key($companyId), ['title' => "ملاحظاتٌ في دفاتر {$name} تنتظر قراراً، عددُها " . array_sum($n), 'module' => 'entries', 'company_id' => $companyId, 'domain' => BooksWatch::DOMAIN, 'subject' => $name,
            'severity' => in_array(AuditCatalogue::HIGH, array_column($by, 'severity'), true) ? 'high' : 'medium', 'fields' => [],
            'body' => implode('، ', array_slice($said, 0, 5)) . (count($said) > 5 ? ' وغيرُها' : '') . '. لكلِّ ملاحظةٍ مستندُها ودليلُها، والتصحيحُ في أودو.',
            'link' => route('companybooks.audit', ['company' => $companyId], false), 'recipients' => FindingDecision::deciders($companyId), 'reopen_after_min' => self::REOPEN_MINUTES]);
    }
}
