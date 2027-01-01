<?php

namespace App\Support\Finance\Closing;

use App\Models\User;
use App\Support\Metrics\Books\AccountKinds;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Unavailable;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **الأرصدةُ التي أُقفلت عليها الفترة، وما يقوله أودو الآن** — مع كلِّ اعتمادٍ نسخةٌ من رصيد كلِّ حسابٍ في دفاتر أودو يومَها، لا
 * تُبدَّل ولو أُعيد الفتح. وما تبدّل بعدها في أودو يُسمّى حساباً حساباً، ولا تُصحَّح النسخةُ ولا أودو.
 *
 * ومن حُجب عنه رصيدُ البنوك أو الضريبةُ لا يُفتح له شيءٌ منها: مجموعُ الأرصدة والفروق صفر، فما حُجب يُعرف من سائره.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Closing/ClosingVersions.php ; backend/app/Models/LegalBookBalance.php
 */
final class ClosingBalances
{
    public const FEATURE = 'finance.closing_balances';
    public const VERSIONS = 'books_closing_versions';
    public const LINES = 'books_closing_balances';

    public static function on(string $companyId): bool
    {
        return SchemaCache::hasTable(self::LINES) && CompanyFeatures::onlyEnabled(self::FEATURE, [$companyId]) !== [];
    }

    /** نسخةُ هذا الاعتماد، داخلَ معاملته. وما لا يُعرف في أودو يُحفظ سببُه ولا يمنع الإقفال */
    public static function take(string $closingId, string $companyId, string $through): void
    {
        if (! self::on($companyId)) return;
        $b = Books::forCompany($companyId);
        $w = $b->at('books', $through);
        $why = match (true) {
            $w->stop !== null => Unavailable::text($w->stop, $w->detail),
            ! $w->whole || $w->day() !== $through => 'لم يكتمل استيرادُ دفاتر أودو حتى آخر يومٍ في الفترة حين اعتُمدت',
            default => null,
        };
        $id = (string) Str::uuid();
        $rows = $why !== null ? [] : array_map(fn (array $r) => ['id' => (string) Str::uuid(), 'version_id' => $id] + $r, array_values(self::now($b, $through)));
        DB::table(self::VERSIONS)->insert(['id' => $id, 'closing_id' => $closingId, 'company_id' => $companyId, 'through' => $through, 'number' => 1 + (int) DB::table(self::VERSIONS)->where('company_id', $companyId)->where('through', $through)->max('number'),
            'currency_code' => $why === null ? $b->currency : null, 'accounts' => $why === null ? count($rows) : null, 'reason' => $why === null ? null : mb_substr($why, 0, 300), 'note' => $w->notes === [] || $why !== null ? null : mb_substr(implode(' ', $w->notes), 0, 500),
            'digest' => $why === null ? self::digest($rows) : null, 'source_through' => $w->through, 'taken_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        foreach (array_chunk($rows, 400) as $part) DB::table(self::LINES)->insert($part);
    }

    /** نسخُ هذه الإقفالات @param list<string> $closings @return array<string, object> رقمُ الإقفال ⇒ نسختُه */
    public static function of(string $companyId, array $closings): array
    {
        return $closings === [] || ! self::on($companyId) ? [] : DB::table(self::VERSIONS)->where('company_id', $companyId)->whereIn('closing_id', $closings)->orderBy('id')->get()->keyBy('closing_id')->all();
    }

    /**
     * نسخةُ إقفالٍ مقابلَ أودو الآن ومقابلَ النسخة التي قبلها. null = لا نسخةَ له ضمن ما يراه.
     *
     * @return array{through: string, number: int, taken_at: string, currency: ?string, stop: ?string, intact: ?bool, note: ?string, accounts: ?int, now: ?string, differs: list<array<string, mixed>>|null, before: ?array{number: int, count: int}, kept: list<array<string, mixed>>}|null
     */
    public static function page(User $u, string $companyId, string $closingId): ?array
    {
        $v = isset(Closings::companies($u)[$companyId]) ? self::of($companyId, [$closingId])[$closingId] ?? null : null;
        if ($v === null) return null;
        $day = substr((string) $v->through, 0, 10);
        $out = ['through' => $day, 'number' => (int) $v->number, 'taken_at' => (string) $v->taken_at, 'currency' => $v->currency_code, 'stop' => null, 'intact' => null, 'note' => $v->note, 'accounts' => null, 'now' => null, 'differs' => null, 'before' => null, 'kept' => []];
        if ($v->accounts === null) return ['stop' => 'لم تُحفظ أرصدةٌ مع هذا الإقفال: ' . $v->reason] + $out;
        $b = Books::for($u, $companyId);
        $w = $b->withCash($b->at('books', $day));
        $hidden = match (true) {
            $b->stop === Unavailable::NOT_PERMITTED => 'الأرصدةُ لمن يقرأ دفاترَ أودو',
            ! $b->cash => Unavailable::text(Unavailable::CASH_HIDDEN),
            ! $b->taxes => Unavailable::text(Unavailable::TAX_HIDDEN),
            default => null,
        };
        if ($hidden !== null) return ['stop' => $hidden] + $out;

        $kept = self::lines((string) $v->id);
        $text = fn (BigDecimal $x) => \App\Support\Money\Money::of($x, (string) $v->currency_code)->toString();
        $out = ['intact' => count($kept) === (int) $v->accounts && self::digest(array_values($kept)) === $v->digest, 'accounts' => (int) $v->accounts,
            'kept' => array_map(fn (array $r) => ['code' => $r['code'], 'name' => $r['name'], 'kind' => AccountKinds::label($r['kind']), 'amount' => $text(BigDecimal::of($r['balance']))], array_values($kept))] + $out;
        $was = DB::table(self::VERSIONS)->where('company_id', $companyId)->where('through', $v->through)->where('number', '<', $v->number)->whereNotNull('accounts')->orderByDesc('number')->first();
        if ($was !== null && $was->currency_code === $v->currency_code) $out['before'] = ['number' => (int) $was->number, 'count' => count(self::differences(self::lines((string) $was->id), $kept, $text))];

        $known = $b->sources->map(fn ($s) => "{$s->connection_id}:{$s->odoo_id}")->all();
        $away = array_filter($kept, fn (array $r) => ! in_array("{$r['connection_id']}:{$r['source_odoo_id']}", $known, true));
        $no = match (true) {
            $w->stop !== null => Unavailable::text($w->stop, $w->detail),
            $away !== [] => 'الشركةُ في أودو التي أُخذت منها لم تعد مربوطةً بهذه الشركة',
            $b->currency !== $v->currency_code => 'تبدّلت عملةُ الدفاتر بعد الإقفال',
            ! $w->whole || $w->day() !== $day => 'لم يكتمل استيرادُ دفاتر أودو حتى آخر يومٍ في الفترة',
            default => null,
        };
        if ($no !== null) return ['now' => $no] + $out;
        $source = [];
        foreach ($b->sources as $s) $source["{$s->connection_id}:{$s->odoo_id}"] = (string) $s->id;

        return ['differs' => array_map(fn (array $d) => ['open' => ['account' => $source[$d['from']] . ':' . $d['account'], 'to' => $day]] + array_diff_key($d, ['from' => 1, 'account' => 1]), self::differences($kept, self::now($b, $day), $text))] + $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $kept
     * @param  array<string, array<string, mixed>>  $now
     * @return list<array{from: string, account: int, code: ?string, name: string, kept: string, now: string, difference: string}>
     */
    private static function differences(array $kept, array $now, \Closure $text): array
    {
        $out = [];
        foreach ($kept + $now as $key => $any) {
            [$x, $y] = [BigDecimal::of($kept[$key]['balance'] ?? '0'), BigDecimal::of($now[$key]['balance'] ?? '0')];
            if ($x->isEqualTo($y)) continue;
            $a = $now[$key] ?? $any;
            $out[] = ['from' => "{$a['connection_id']}:{$a['source_odoo_id']}", 'account' => (int) $a['account_odoo_id'], 'code' => $a['code'], 'name' => $a['name'], 'kept' => $text($x), 'now' => $text($y), 'difference' => $text($y->minus($x))];
        }
        usort($out, fn (array $x, array $y) => [$x['code'] === null, (string) $x['code'], $x['from'], $x['account']] <=> [$y['code'] === null, (string) $y['code'], $y['from'], $y['account']]);

        return $out;
    }

    /** رصيدُ كلِّ حسابٍ في نهاية يومٍ كما هو في المرآة الآن @return array<string, array<string, mixed>> */
    private static function now(Books $b, string $day): array
    {
        $out = $source = [];
        foreach ($b->sources as $s) $source[(string) $s->id] = $s;
        foreach ($b->ledger->accounts(Books::yearStart($day), $day) as $a) {
            $s = $source[$a->source];
            $id = (int) (explode(':', $a->key)[1] ?? 0);
            if (! $a->closing()->isZero()) $out["{$s->connection_id}:{$s->odoo_id}:{$id}"] = ['connection_id' => (string) $s->connection_id, 'source_odoo_id' => (int) $s->odoo_id, 'account_odoo_id' => $id, 'code' => $a->code, 'name' => mb_substr($a->name, 0, 255), 'kind' => $a->kind, 'balance' => self::plain($a->closing())];
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private static function lines(string $version): array
    {
        $out = [];
        foreach (DB::table(self::LINES)->where('version_id', $version)->orderByRaw('case when code is null then 1 else 0 end')->orderBy('code')->orderBy('connection_id')->orderBy('source_odoo_id')->orderBy('account_odoo_id')->get() as $r) {
            $out["{$r->connection_id}:{$r->source_odoo_id}:{$r->account_odoo_id}"] = ['connection_id' => (string) $r->connection_id, 'source_odoo_id' => (int) $r->source_odoo_id, 'account_odoo_id' => (int) $r->account_odoo_id, 'code' => $r->code, 'name' => (string) $r->name, 'kind' => $r->kind, 'balance' => self::plain(BigDecimal::of((string) $r->balance))];
        }

        return $out;
    }

    private static function plain(BigDecimal $v): string
    {
        return (string) $v->toScale(6, \Brick\Math\RoundingMode::HALF_UP);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function digest(array $rows): string
    {
        $lines = array_map(fn (array $r) => json_encode([(string) $r['connection_id'], (int) $r['source_odoo_id'], (int) $r['account_odoo_id'], $r['code'], $r['name'], $r['kind'], $r['balance']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $rows);
        sort($lines, SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }
}
