<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\User;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Modules\ModuleTenancy;
use Illuminate\Support\Facades\DB;

/**
 * ما نبيعه نحن كما في سجله اليوم: خدمةٌ بسعرها في `services`، أو منتجٌ في `products`. سجلُّ المنتجات بلا سعر، فسعرُه
 * سعرُ البيع في المخزون للباركود نفسه في الشركة نفسها. وما لا سعرَ له يقول لماذا، ولا يُقدَّر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Rivals/{OurOffer,OurOffers}.php
 */
final readonly class OurOffer
{
    public const MODULES = ['services' => 'خدمة', 'products' => 'منتج'];

    private const CYCLES = ['شهري' => 'month', 'ربع سنوي' => 'quarter', 'سنوي' => 'year', 'مرة واحدة' => 'once'];

    /** @param 'services'|'products' $module @param array{0: string, 1: string} $priceField السجلُّ والحقلُ اللذان منهما السعر */
    private function __construct(public string $module, public string $id, public string $name, public ?Money $price, public ?string $why, public ?string $period, public ?string $per, public array $priceField, public ?string $ownerId)
    {
    }

    /** أيقرأ مدّةَ سعره ووحدتَه؟ المقارنةُ تقولهما، فلا تُعرض على من حُجبا عنه */
    public function termsReadableBy(User $u): bool
    {
        return $this->module !== 'services' || (hub_field_mode($u, 'services', 'cycle') !== 'hide' && hub_field_mode($u, 'services', 'unit') !== 'hide');
    }

    /** ما يعرّف الصنفَ لمن يربطه: إن تغيّر بعد الربط يُؤكَّد الربطُ من جديد */
    public function print(): array
    {
        return [$this->module, $this->id, $this->name, $this->period, $this->per];
    }

    /**
     * أصنافُ شركةٍ بمفاتيحها `module:id`، بثلاثة استعلاماتٍ مهما كثرت
     *
     * @param  list<string>|null  $keys  null = كلُّها
     * @return array<string, self>
     */
    public static function of(string $companyId, ?array $keys = null): array
    {
        $ids = ['services' => null, 'products' => null];
        if ($keys !== null) {
            $ids = ['services' => [], 'products' => []];
            foreach ($keys as $k) {
                [$m, $id] = explode(':', $k, 2) + [1 => ''];
                if (isset($ids[$m])) $ids[$m][] = $id;
            }
        }
        $out = [];
        foreach (self::rows('services', $companyId, $ids['services'], ['id', 'name', 'price', 'currency', 'cycle', 'unit', 'owner_id']) as $r) {
            [$price, $why] = self::money($r->price, $r->currency, 'لم يُكتب سعرُها في سجل الخدمات');
            $out['services:' . $r->id] = new self('services', (string) $r->id, (string) $r->name, $price, $why, self::CYCLES[$r->cycle ?? ''] ?? null, filled($r->unit) ? (string) $r->unit : null, ['services', 'price'], $r->owner_id);
        }
        $products = self::rows('products', $companyId, $ids['products'], ['id', 'name', 'barcode']);
        $codes = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) $r->barcode), $products))));
        $asked = [];
        foreach ($codes === [] ? [] : self::rows('stock', $companyId, null, ['barcode', 'price'], fn ($q) => $q->whereIn('barcode', $codes)->whereNotNull('price')->where('price', '>', 0)) as $r) {
            $asked[trim((string) $r->barcode)][(string) Money::of((string) $r->price, 'KWD')->amount] = (string) $r->price;
        }
        foreach ($products as $r) {
            $mine = $asked[trim((string) $r->barcode)] ?? [];
            [$price, $why] = count($mine) === 1 ? self::money(reset($mine), null, '')
                : [null, $mine === [] ? 'لا سعرَ بيعٍ له في المخزون بالباركود نفسه' : 'له في المخزون أكثرُ من سعر بيعٍ بالباركود نفسه'];
            $out['products:' . $r->id] = new self('products', (string) $r->id, (string) $r->name, $price, $why, 'once', null, ['stock', 'price'], null);
        }

        return $out;
    }

    public static function one(string $companyId, ?string $module, ?string $id): ?self
    {
        return $module === null || $id === null ? null : self::of($companyId, ["$module:$id"])["$module:$id"] ?? null;
    }

    /** ما يقرؤه هذا الشخصُ من سجلاتنا ليربط به، باسمه @return array<string, string> */
    public static function options(User $u, string $companyId): array
    {
        $out = [];
        foreach (self::MODULES as $module => $label) {
            if (hub_field_mode($u, $module, 'name') === 'hide' || ($q = hub_read($module, $u)) === null) continue;
            foreach (ModuleTenancy::within($q, $module, [$companyId])->orderBy('name')->orderBy('id')->pluck('name', 'id') as $id => $name) $out["$module:$id"] = "$name ($label)";
        }

        return $out;
    }

    /** أيقرأ السعر؟ يتبع السجلَّ الذي جاء منه */
    public function priceReadableBy(User $u): bool
    {
        return hub_can($u, $this->priceField[0], 'v') && hub_field_mode($u, ...$this->priceField) !== 'hide';
    }

    /** @return array{0: ?Money, 1: ?string} */
    private static function money(mixed $amount, ?string $currency, string $missing): array
    {
        if ($amount === null || $amount === '') return [null, $missing];
        $iso = CurrencyCode::iso(filled($currency) ? $currency : (string) setting('app.currency', 'د.ك'));
        if ($iso === null) return [null, "عملةُ سعرنا «{$currency}» لا تقول أيَّ عملةٍ هي"];
        $money = Money::of((string) $amount, $iso);

        return $money->amount->isPositive() ? [$money, null] : [null, 'سعرُنا المسجل صفر'];
    }

    /** @param list<string>|null $ids @param list<string> $cols @return list<object> */
    private static function rows(string $module, string $companyId, ?array $ids, array $cols, ?callable $more = null): array
    {
        if ($ids === []) return [];
        $q = ModuleTenancy::within(DB::table(hub_mod($module)['table'])->whereNull('deleted_at'), $module, [$companyId]);
        if ($ids !== null) $q->whereIn('id', $ids);
        if ($more !== null) $more($q);

        return $q->orderBy('id')->get($cols)->all();
    }
}
