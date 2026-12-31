<?php

namespace App\Support\Metrics\Books;

use App\Models\Mirror\OdooCompany;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * استعلاماتُ الدفتر المستورد وحدها — لا صلاحيةَ هنا ولا حكم: الشركاتُ تصل جاهزةً من `MirrorScope` عبر `Books`.
 *
 * - المرحّلُ وغيرُ المحذوف وحدهما. وكلُّ شركةِ مصدرٍ تُقرأ على حدة: رقمُ الحساب نفسُه في حسابَي أودو حسابان.
 * - الجمعُ في القاعدة تامٌّ على المحرّكين: MySQL يجمع `DECIMAL`، وSQLite يجمع أجزاءَ المليون أعداداً صحيحة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reporting/Statements/LedgerBalances.php (كُتب من جديد بلا PostgreSQL)
 */
final class Ledger
{
    /** @var array<string, array<int, object>>|null شركةُ المصدر ⇒ رقمُ الحساب ⇒ صفُّه */
    private ?array $chart = null;

    /** @var array<string, list<AccountBalance>> */
    private array $read = [];

    /** @param Collection<int, OdooCompany> $sources */
    public function __construct(public readonly Collection $sources)
    {
    }

    /** السطورُ المرحّلةُ لشركةِ مصدرٍ (الاسمُ المستعار l) */
    public static function posted(OdooCompany $s): Builder
    {
        return DB::table('odoo_ledger_lines as l')->where('l.odoo_company_id', $s->id)->where('l.state', 'posted')->whereNull('l.removed_at');
    }

    /** اليومُ التالي: الحدُّ الأعلى مفتوحٌ لأن SQLite يحفظ التاريخَ نصّاً وقد يحمل وقتاً */
    public static function after(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDay()->toDateString();
    }

    public static function isDay(string $v): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** تعبيرُ عمودِ مبلغٍ يُجمع بلا عائم */
    public static function exactly(string $expression): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "cast(round(({$expression}) * 1000000) as integer)" : "({$expression})";
    }

    public static function decimal(mixed $sum): BigDecimal
    {
        if ($sum === null) return BigDecimal::zero();

        return is_int($sum) ? BigDecimal::ofUnscaledValue($sum, 6) : BigDecimal::of((string) $sum);
    }

    /**
     * كلُّ حسابٍ تحرّك حتى `$to`، بترتيب رموزه. و`$from` أوّلُ يومٍ في الفترة، وما قبله رصيدٌ مرحَّل.
     *
     * @param  bool  $onlyMovement  لا يُقرأ ما قبل `$from` أصلاً، ورصيدُه المرحَّل صفرٌ لا معنى له
     * @return list<AccountBalance>
     */
    public function accounts(string $from, string $to, bool $onlyMovement = false): array
    {
        $memo = "{$from}|{$to}|" . (int) $onlyMovement;
        if (isset($this->read[$memo])) return $this->read[$memo];

        $out = [];
        foreach ($this->sources as $s) {
            $debit = self::exactly('l.debit');
            $credit = self::exactly('l.credit');
            $q = self::posted($s)->where('l.entry_day', '<', self::after($to))->groupBy('l.account_odoo_id');
            $rows = $onlyMovement
                ? $q->where('l.entry_day', '>=', $from)->selectRaw("l.account_odoo_id as account, sum({$debit}) as debit, sum({$credit}) as credit")->get()
                : $q->selectRaw("l.account_odoo_id as account, sum(case when l.entry_day < ? then {$debit} - {$credit} end) as opening,"
                    . " sum(case when l.entry_day >= ? then {$debit} end) as debit, sum(case when l.entry_day >= ? then {$credit} end) as credit", [$from, $from, $from])->get();
            foreach ($rows as $r) {
                $a = $this->account((string) $s->id, $r->account === null ? null : (int) $r->account);
                $out[] = new AccountBalance($s->id . ':' . (int) $r->account, (string) $s->id, $a['code'], $a['name'], $a['kind'],
                    self::decimal($r->opening ?? null), self::decimal($r->debit), self::decimal($r->credit));
            }
        }
        usort($out, fn (AccountBalance $a, AccountBalance $b) => [$a->code === null, (string) $a->code, $a->key] <=> [$b->code === null, (string) $b->code, $b->key]);

        return $this->read[$memo] = $out;
    }

    /** @return array{code: ?string, name: string, kind: ?string} */
    public function account(string $source, ?int $odooId): array
    {
        $a = $odooId === null ? null : ($this->chart()[$source][$odooId] ?? null);

        return ['code' => $a?->code, 'name' => $a->name ?? ($odooId === null ? 'سطورٌ بلا حساب' : "حسابٌ غيرُ مستورد ({$odooId})"), 'kind' => $a?->kind];
    }

    /** دليلُ الحسابات كلُّه بمفاتيحه «شركةُ المصدر:الرقم» @return array<string, object> */
    public function everyAccount(): array
    {
        $out = [];
        foreach ($this->chart() as $source => $of) foreach ($of as $id => $a) $out["{$source}:{$id}"] = $a;

        return $out;
    }

    /** نوعُ حسابٍ في أودو بمفتاحه */
    public function kindOf(string $key): ?string
    {
        [$source, $id] = explode(':', $key) + [1 => '0'];

        return ($this->chart()[$source][(int) $id] ?? null)?->kind;
    }

    /**
     * أرقامُ حسابات شركةِ مصدرٍ من أنواعٍ بعينها.
     *
     * @param  list<string>  $kinds
     * @return list<int>
     */
    public function idsOf(OdooCompany $s, array $kinds): array
    {
        return array_keys(array_filter($this->chart()[(string) $s->id] ?? [], fn ($a) => in_array($a->kind, $kinds, true)));
    }

    /** أرقامُ ما نعرف موضعَه — وغيرُها، وما لا صفَّ له، بلا موضع @return list<int> */
    public function placedIds(OdooCompany $s): array
    {
        return array_keys(array_filter($this->chart()[(string) $s->id] ?? [], fn ($a) => AccountKinds::known($a->kind)));
    }

    /**
     * عملاتُ الدفتر. الشائعُ واحدةٌ تُعرف من طرفَي الفهرس؛ وما زاد يُسأل عن كلٍّ منها: ألها سطرٌ يدخل رقماً؟
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        $found = [];
        foreach ($this->sources as $s) {
            $edge = fn (string $dir) => DB::table('odoo_ledger_lines')->where('odoo_company_id', $s->id)->orderBy('currency_code', $dir)->limit(1)->value('currency_code');
            $codes = [$edge('asc')];
            if ($codes[0] === null) continue;
            if ($edge('desc') !== $codes[0]) $codes = DB::table('odoo_ledger_lines')->where('odoo_company_id', $s->id)->distinct()->orderBy('currency_code')->pluck('currency_code')->all();
            foreach ($codes as $c) {
                if (count($codes) === 1 || self::posted($s)->where('l.currency_code', $c)->exists()) $found[strtoupper((string) $c)] = true;
            }
        }

        return array_keys($found);
    }

    /** الحسابُ المحذوفُ يبقى اسمُه ونوعُه: سطورُه المرحّلةُ ما زالت في الرقم @return array<string, array<int, object>> */
    private function chart(): array
    {
        if ($this->chart !== null) return $this->chart;
        $this->chart = [];
        foreach (DB::table('odoo_accounts')->whereIn('odoo_company_id', $this->sources->pluck('id')->all())
            ->orderBy('odoo_id')->orderBy('id')->get(['odoo_company_id', 'odoo_id', 'code', 'name', 'kind']) as $a) {
            $this->chart[(string) $a->odoo_company_id][(int) $a->odoo_id] = $a;
        }

        return $this->chart;
    }
}
