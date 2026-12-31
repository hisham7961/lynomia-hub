<?php

namespace App\Support\Insights\Books;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\Books\AccountBalance;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\RemovedSource;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **راصدُ الدفاتر** — أربعُ قواعدَ معلنةٍ على دفتر أمس، ولكلٍّ تنبيهٌ واحدٌ للشركة يُغلق حين تزول.
 *
 *  - `overdue`: ما تأخّر على العملاء أكثرَ من ٦٠ يوماً بلغ العتبةَ من المستحقّ لنا، والمقاصّةُ داخل كلِّ عميلٍ وحدَه.
 *  - `unbalanced`: قيدٌ مرحّلٌ مدينُه غيرُ دائنه.
 *  - `suspense`: بندٌ بنكيٌّ بقي مفتوحاً في حسابٍ وسيطٍ أكثرَ من ٣٠ يوماً.
 *  - `cash_negative`: حسابُ نقدٍ رصيدُه الدفتريّ سالب.
 *
 * والمجهولُ لا يُنبّه ولا يُشفي: دفترٌ لم يكتمل استيرادُ أمسِه أو فيه صفوفٌ وصلت ولم تُحفظ، أو أعمارٌ لا تطابق حساباتِها، يُبقي التنبيهَ على حاله.
 * والنصُّ بلا مبالغ ولا أسماء أطراف: يبلغ من قد لا يملك رؤيتَها. و`cash_negative` عن رصيد بنك، فهو تنبيهٌ في وحدة
 * «البنوك» بحقلها `balance`: لا يبلغ ولا يُقرأ لمن حُجب عنه.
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
            $why = RemovedSource::note($companyId);
            foreach (self::KINDS as $k) AlertEngine::settle(self::key($k, $companyId), $why);

            return array_fill_keys(self::KINDS, 'off');
        }
        $b = Books::forCompany($companyId);
        $day = CarbonImmutable::now(config('app.timezone'))->subDay()->toDateString();
        $name = trim((string) ($company->name_ar ?: $company->name_en));
        $out = [];
        foreach (self::KINDS as $k) {
            $w = $b->at($k === 'overdue' || $k === 'suspense' ? 'aging' : 'books', $day);
            $found = $w->stop !== null || ! $w->whole || $w->held > 0 ? null : match ($k) {
                'overdue' => self::overdue($b, $day),
                'unbalanced' => self::unbalanced($b, $day),
                'suspense' => self::suspense($b, $day),
                'cash_negative' => self::cashNegative($b, $day),
            };
            if ($found === null) {
                $out[$k] = 'unknown';
            } elseif ($found === false) {
                AlertEngine::settle(self::key($k, $companyId));
                $out[$k] = 'fine';
            } else {
                $out[$k] = AlertEngine::raise(self::key($k, $companyId), ['title' => str_replace('{name}', $name, $found['title']), 'body' => $found['body'], 'module' => $found['module'] ?? 'entries', 'company_id' => $companyId,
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

    /**
     * ما تأخّر أكثرَ من ٦٠ يوماً من المستحقّ لنا ونسبتُه. وهو وما يليه من هذه القواعد يقرؤه تدقيقُ الدفاتر أيضاً: قاعدةٌ واحدةٌ لمكانين.
     *
     * @return array{pct: BigDecimal, owed: BigDecimal, late: BigDecimal}|false|null null مجهول، وfalse لا شيءَ مستحقٌّ لنا
     */
    public static function late(Books $b, string $day): array|false|null
    {
        $s = Aging::summary($b, 'receivable', $day);
        if ($s['state'] !== 'ok' || $s['gaps'] !== []) return null;
        ['owed' => $owed, 'late60' => $late] = Aging::owed($b, 'receivable', $day);

        return $owed->isPositive() ? ['pct' => $late->multipliedBy(100)->dividedBy($owed, 1, RoundingMode::HalfUp), 'owed' => $owed, 'late' => $late] : false;
    }

    /** @return array<string, mixed>|false|null */
    private static function overdue(Books $b, string $day): array|false|null
    {
        $x = self::late($b, $day);
        if (! is_array($x)) return $x;
        $pct = $x['pct'];
        if ($pct->isLessThan(self::threshold())) return false;

        return ['title' => 'ذممٌ متأخّرة في دفاتر {name}: ' . $pct . '% من المستحقّ لنا', 'severity' => 'high', 'fields' => ['total'],
            'body' => "ما تأخّر أكثرَ من ٦٠ يوماً بلغ {$pct}% من المستحقّ لنا في نهاية {$day}، بعد خصم دفعات كلِّ عميلٍ من دَينه هو، والعتبةُ " . self::threshold() . '%. افتح الأعمارَ لترى على من ومنذ متى.',
            'link' => route('companybooks.aging', ['company' => $b->companyId, 'side' => 'receivable', 'day' => $day], false)];
    }

    /** القيودُ المرحّلةُ التي لا يساوي مدينُها دائنَها: (move, name, day, n, debit, credit) */
    public static function unequal(OdooCompany $s, ?string $from, string $to): Builder
    {
        [$debit, $credit] = ['sum(' . Ledger::exactly('l.debit') . ')', 'sum(' . Ledger::exactly('l.credit') . ')'];

        return Ledger::posted($s)->when($from, fn ($q, $d) => $q->where('l.entry_day', '>=', $d))->where('l.entry_day', '<', Ledger::after($to))->groupBy('l.move_odoo_id')
            ->havingRaw("abs({$debit} - {$credit}) >= " . Ledger::exactly(self::TOLERANCE))
            ->selectRaw("l.move_odoo_id as move, max(l.move_name) as name, min(l.entry_day) as day, count(*) as n, {$debit} as debit, {$credit} as credit");
    }

    /** @return array<string, mixed>|false */
    private static function unbalanced(Books $b, string $day): array|false
    {
        $n = 0;
        $names = [];
        foreach ($b->sources as $s) {
            $bad = self::unequal($s, null, $day)->orderByDesc('move')->limit(200)->get();
            $n += $bad->count();
            foreach ($bad->take(3) as $x) $names[] = (string) ($x->name ?: '—');
        }
        if ($n === 0) return false;

        return ['title' => $n === 1 ? 'قيدٌ غيرُ متوازنٍ في دفاتر {name}' : 'قيودٌ غيرُ متوازنةٍ في دفاتر {name}، عددُها ' . ($n >= 200 ? '200 أو أكثر' : $n), 'severity' => 'high',
            'body' => 'مدينُ القيد لا يساوي دائنَه: ' . implode('، ', array_slice($names, 0, 3)) . ($n > 3 ? ' وغيرُها' : '') . '. راجعه في أودو؛ فإن كان متوازناً هناك فقد وصل بعضُه فقط، وأعِد الاستيراد.',
            'link' => route('companybooks.statement', ['kind' => 'trial', 'company' => $b->companyId], false)];
    }

    /**
     * بنودٌ رحّلتها دفاترُ البنك والصندوق إلى حسابٍ وسيطٍ وبقيت مفتوحة. والوسيطُ كما يقول أودو:
     *
     *  - حسابُ التعليق في دفتر البنك (`suspense_account_id`): لا يُطابَق فيه سطر، بل يُستبدل عند تسوية الكشف. فما بقي فيه
     *    معلَّقٌ ما دام له رصيد.
     *  - وحسابٌ متداولٌ يقبل المطابقة (`reconcile`).
     *
     * وحسابٌ لم تُقرأ علامتُه بعد يُستدلّ عليه بأن فيه ما طوبق فعلاً، ويُقال إنه استدلال؛ وما لا دليلَ عليه مجهولٌ لا سليم.
     *
     * @return array{rows: list<array{source: string, account: int, n: int, last: int, rest: BigDecimal, guessed: bool}>, unknown: int} صفٌّ لكلِّ حساب، و`unknown` بنودٌ لا يُعرف أمعلَّقةٌ هي
     */
    public static function suspended(Books $b, string $day): array
    {
        $before = CarbonImmutable::parse($day, 'UTC')->subDays(self::OPEN_AFTER_DAYS - 1)->toDateString();
        $unknown = 0;
        $found = [];
        foreach ($b->sources as $s) {
            $declared = self::suspenseAccounts($b, $s, $day);
            $rows = Aging::open($s, array_values(array_unique([...$b->ledger->idsOf($s, ['asset_current', 'liability_current']), ...array_keys($declared)])), $day)->where('r.entry', '<', $before)
                ->join('odoo_ledger_lines as x', fn ($j) => $j->on('x.odoo_id', '=', 'r.line')->where('x.connection_id', $s->connection_id))
                ->leftJoin('odoo_journals as j', fn ($j) => $j->on('j.odoo_id', '=', 'x.journal_odoo_id')->where('j.connection_id', $s->connection_id))
                ->where(fn ($q) => $q->whereNull('j.type')->orWhereIn('j.type', ['bank', 'cash']))
                ->groupBy('r.account', 'j.type')->orderBy('r.account')->orderBy('j.type')->selectRaw('r.account as account, j.type as type, count(*) as n, max(r.line) as last, sum(r.rest) as rest')->get();
            $ids = $rows->pluck('account')->map(fn ($v) => (int) $v)->unique()->values()->all();
            $flag = DB::table('odoo_accounts')->where('odoo_company_id', $s->id)->whereIn('odoo_id', $ids)->pluck('reconcile', 'odoo_id')->all();
            $matched = self::matchedAccounts($s, array_values(array_filter($ids, fn (int $id) => ! isset($declared[$id]) && ($flag[$id] ?? null) === null)));
            foreach ($rows as $r) {
                $id = (int) $r->account;
                $told = $declared[$id] ?? (($flag[$id] ?? null) === null ? null : (bool) $flag[$id]);
                if ($told === false) continue;
                if ($r->type === null || ($told === null && ! in_array($id, $matched, true))) {   // دفترُ يوميةٍ عند الشركة الأمّ لا يصل فرعَها: لا يُعرف أبنكيٌّ هو
                    $unknown += (int) $r->n;   // أو حسابٌ لا نعرف أوسيطٌ هو
                    continue;
                }
                $was = $found[$s->id . ':' . $id] ?? ['source' => (string) $s->id, 'account' => $id, 'n' => 0, 'last' => 0, 'rest' => BigDecimal::zero(), 'guessed' => $told === null];
                $found[$s->id . ':' . $id] = ['n' => $was['n'] + (int) $r->n, 'last' => max($was['last'], (int) $r->last), 'rest' => $was['rest']->plus(Ledger::decimal($r->rest))] + $was;
            }
        }

        return ['rows' => array_values($found), 'unknown' => $unknown];
    }

    /** @return array<string, mixed>|false|null */
    private static function suspense(Books $b, string $day): array|false|null
    {
        ['rows' => $rows, 'unknown' => $unknown] = self::suspended($b, $day);
        if ($rows === []) return $unknown > 0 ? null : false;
        $n = array_sum(array_column($rows, 'n'));
        $guessed = in_array(true, array_column($rows, 'guessed'), true);
        $first = $rows[0]['source'] . ':' . $rows[0]['account'];
        $names = [];
        foreach ($rows as $x) {
            $a = $b->ledger->account($x['source'], $x['account']);
            $names[] = '«' . trim(($a['code'] ?? '') . ' ' . $a['name']) . '»';
        }

        return ['title' => 'بنودٌ بنكيّةٌ معلَّقةٌ في دفاتر {name}، عددُها ' . $n, 'severity' => 'medium',
            'body' => 'مضى عليها أكثرُ من ' . self::OPEN_AFTER_DAYS . ' يوماً بلا مطابقةٍ في حسابٍ وسيط: ' . implode('، ', array_slice($names, 0, 3)) . '. طابِقها في أودو مع كشف البنك، أو ألغِ الدفعةَ إن لم تتمّ.'
                . ($guessed ? ' عُرف الحسابُ وسيطاً استدلالاً بأن فيه ما طوبق، لا من إعداده في أودو.' : ''),
            'link' => route('companybooks.lines', ['company' => $b->companyId, 'account' => $first, 'to' => $day], false)];
    }

    /**
     * حساباتُ التعليق كما سمّتها دفاترُ البنك والصندوق: رقمُه ⇒ أله رصيدٌ يومَها؟ ورصيدُه صفرٌ يعني أن ما فيه عُكس بقيدٍ
     * ولم يبقَ معلَّق، وسطورُه لا تُطابَق أبداً فتبقى «مفتوحة».
     *
     * @return array<int, bool>
     */
    private static function suspenseAccounts(Books $b, OdooCompany $s, string $day): array
    {
        $out = [];
        foreach (DB::table('odoo_journals')->where('connection_id', $s->connection_id)->whereIn('type', ['bank', 'cash'])->whereNull('removed_at')->whereNotNull('suspense_account_odoo_id')
            ->distinct()->orderBy('suspense_account_odoo_id')->pluck('suspense_account_odoo_id') as $id) $out[(int) $id] = false;
        if ($out === []) return [];
        foreach ($b->ledger->accounts($day, $day) as $a) {
            [$source, $id] = explode(':', $a->key, 2);
            if ($source === (string) $s->id && isset($out[(int) $id])) $out[(int) $id] = ! $a->closing()->isZero();
        }

        return $out;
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

    /** حساباتُ النقد التي نزل رصيدُها الدفتريُّ عن الصفر @return list<AccountBalance>|null null = لا حسابَ نقدٍ في الدفتر */
    public static function belowZero(Books $b, string $day): ?array
    {
        $cash = array_filter($b->ledger->accounts($day, $day), fn (AccountBalance $a) => $a->kind === AccountKinds::CASH);

        return $cash === [] ? null : array_values(array_filter($cash, fn (AccountBalance $a) => $a->closing()->isNegative()));
    }

    /** @return array<string, mixed>|false|null */
    private static function cashNegative(Books $b, string $day): array|false|null
    {
        $below = self::belowZero($b, $day);
        if ($below === null) return null;
        if ($below === []) return false;
        $names = array_map(fn (AccountBalance $a) => '«' . trim(($a->code ?? '') . ' ' . $a->name) . '»', $below);
        $first = $below[0]->key;

        return ['title' => 'رصيدُ نقدٍ سالبٌ في دفاتر {name}', 'severity' => 'medium', 'module' => 'banks', 'fields' => ['balance'],
            'body' => 'في نهاية ' . $day . ' كان الرصيدُ الدفتريُّ سالباً في ' . implode('، ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' وغيرِها' : '') . '. إمّا سحبٌ على المكشوف، وإمّا قبضٌ لم يُقيَّد بعد.',
            'link' => route('companybooks.lines', ['company' => $b->companyId, 'account' => $first, 'to' => $day], false)];
    }

    /** من يقرأ هذه الدفاترَ من شاشتها، لا أكثر @return list<string> */
    public static function readers(string $companyId): array
    {
        $ids = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if (MirrorScope::areaCompanies(Books::AREA, $u, [$companyId]) !== []) $ids[] = (string) $u->id;
        }

        return $ids;
    }
}
