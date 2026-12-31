<?php

namespace App\Support\Metrics\Books\Kinds;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/** ما قيل في حسابات شركة، وما يقوله أودو فيما لم يُقل فيه. القراءةُ وحدَها: يكتبه `AccountSorting` */
final class GivenKinds
{
    public const FEATURE = 'books.account_kinds';
    public const TABLE = 'books_account_kinds';

    /** النوعُ قاله إنسان، أو يقوله نوعُ الحساب في أودو */
    public const GIVEN = 'given';
    public const STATED = 'stated';

    /** @param array<string, object> $rows «الاتصال:رقم الحساب» ⇒ صفُّه @param array<string, string> $connection شركةُ المصدر ⇒ اتصالُها */
    private function __construct(private readonly array $rows, private readonly array $connection)
    {
    }

    public static function on(string $companyId): bool
    {
        return CompanyFeatures::on(self::FEATURE, $companyId) && SchemaCache::hasTable(self::TABLE);
    }

    public static function of(Books $b): self
    {
        $connection = $b->ledger->sources->mapWithKeys(fn (OdooCompany $s) => [(string) $s->id => (string) $s->connection_id])->all();
        $rows = [];
        if ($connection !== [] && SchemaCache::hasTable(self::TABLE)) {
            foreach (DB::table(self::TABLE)->where('company_id', $b->companyId)->whereIn('connection_id', array_unique(array_values($connection)))->orderBy('id')->get() as $r) $rows["{$r->connection_id}:{$r->account_odoo_id}"] = $r;
        }

        return new self($rows, $connection);
    }

    /** @param string $key مفتاحُ الحساب في الدفتر: شركةُ المصدر:رقمُه @return array{connection: string, account: int}|null */
    public function at(string $key): ?array
    {
        [$source, $id] = explode(':', $key) + [1 => ''];

        return isset($this->connection[$source]) && ctype_digit($id) && $id !== '0' ? ['connection' => $this->connection[$source], 'account' => (int) $id] : null;
    }

    /** صفُّ ما قيل فيه وهو في هذا الجانب */
    public function row(string $side, string $key): ?object
    {
        $at = $this->at($key);
        $r = $at === null ? null : ($this->rows["{$at['connection']}:{$at['account']}"] ?? null);

        return $r !== null && $r->side === $side && KindList::known($side, (string) $r->kind) ? $r : null;
    }

    /** @return array{0: string, 1: string}|null [النوع، من قاله]، وnull غيرُ مصنَّف */
    public function kind(string $side, string $key, ?string $odooKind): ?array
    {
        if (($r = $this->row($side, $key)) !== null) return [(string) $r->kind, self::GIVEN];

        return ($k = KindList::stated($side, $odooKind)) === null ? null : [$k, self::STATED];
    }
}
