<?php

namespace App\Support\Metrics\Commerce;

use App\Models\User;
use App\Support\Platform\SchemaCache;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** الحدُّ الأدنى لكلِّ صنفٍ كما كتبه إنسان (C-033): المتاحُ والقادمُ لا ينزلان عنه. صفرٌ حدٌّ مكتوب، وغيابُ الصفِّ لم يُكتب */
final class StockMinimums
{
    public const SET = 'حدّ أدنى لصنف';

    private const TABLE = 'stock_minimums';

    /** @param list<string> $connections @return array<string, BigDecimal> مفتاحُ الصنف ⇒ حدُّه */
    public static function of(string $companyId, array $connections): array
    {
        if (! SchemaCache::hasTable(self::TABLE)) return [];
        $out = [];
        foreach (DB::table(self::TABLE)->where('company_id', $companyId)->whereIn('connection_id', $connections)->orderBy('id')->get(['connection_id', 'product_odoo_id', 'quantity']) as $r) {
            $out["p:{$r->connection_id}:{$r->product_odoo_id}"] = BigDecimal::of((string) $r->quantity);
        }

        return $out;
    }

    public static function ready(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    /** يكتبه من يعدّل المخزون، لصنفٍ يراه في مخزون الشركة (يفحصهما المتحكّم). null يمحوه. والأثرُ بما كان وما صار */
    public static function put(User $u, string $companyId, string $key, string $name, ?string $quantity): void
    {
        [, $connection, $id] = explode(':', $key);
        $at = ['company_id' => $companyId, 'connection_id' => $connection, 'product_odoo_id' => (int) $id];
        DB::transaction(function () use ($u, $at, $companyId, $name, $quantity) {
            $was = DB::table(self::TABLE)->where($at)->lockForUpdate()->value('quantity');
            $plain = fn (mixed $v) => $v === null ? null : StockBook::plain(BigDecimal::of((string) $v));
            if ($plain($was) === $plain($quantity)) return;
            $quantity === null ? DB::table(self::TABLE)->where($at)->delete()
                : DB::table(self::TABLE)->upsert([$at + ['quantity' => $quantity, 'set_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]], array_keys($at), ['quantity', 'set_by', 'updated_at']);
            hub_audit(self::SET, 'stock', null, $name, ['before' => ['minimum' => $plain($was)], 'after' => ['minimum' => $plain($quantity), 'company_id' => $companyId]]);
        });
    }
}
