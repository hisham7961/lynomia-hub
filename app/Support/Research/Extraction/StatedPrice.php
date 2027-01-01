<?php

namespace App\Support\Research\Extraction;

use Brick\Math\BigDecimal;

/**
 * السعرُ الذي **تعلنه الصفحةُ بياناً لا كلاماً**: schema.org Product/Offer (JSON-LD أو microdata)، أو `product:price:amount/currency`.
 *
 * يُعرض للقبول حين يكون صنفاً واحداً بمبلغٍ واحدٍ ورمزِ عملة، ثمناً للشيء كلِّه مرّةً واحدة. وكلُّ خاصيّةٍ في العرض لا نعرف أنها لا
 * تغيّر معنى السعر (`OFFER`) تردّه: مدّةٌ أو وحدةٌ أو كميّةٌ أو نوعُ سعر. وما خالفه نصُّ الصفحة لا يُعرض.
 */
final class StatedPrice
{
    public const WHY = [
        'broken' => 'في الصفحة بياناتُ أسعارٍ لا تُقرأ',
        'many' => 'بياناتُ الصفحة عن أكثر من صنف',
        'two' => 'بياناتُ الصفحة تقول أكثر من سعر',
        'range' => 'بياناتُ الصفحة تقول مدى أسعارٍ لا سعراً',
        'unit' => 'السعرُ في بيانات الصفحة لمدّةٍ أو وحدةٍ أو بشرط',
        'late' => 'السعرُ في بيانات الصفحة انتهى يومُه أو لم يبدأ',
        'currency' => 'بياناتُ الصفحة لا تقول عملةً نسجّلها',
        'amount' => 'المبلغُ في بيانات الصفحة يُقرأ بأكثر من وجه',
        'name' => 'بياناتُ الصفحة لا تقول لأيِّ صنفٍ السعر',
        'apart' => 'بياناتُ الصفحة ونصُّها لا يتّفقان على السعر',
    ];

    /** خاصيّاتٌ لا تغيّر ما السعرُ له */
    private const OFFER = ['@type', '@id', '@context', 'name', 'url', 'price', 'pricecurrency', 'availability', 'itemcondition', 'pricevaliduntil', 'validfrom', 'validthrough', 'seller', 'offeredby', 'sku', 'mpn', 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'image', 'description', 'category',
        'hasmerchantreturnpolicy', 'shippingdetails', 'itemoffered', 'areaserved', 'pricespecification', 'acceptedpaymentmethod', 'availabledeliverymethod', 'inventorylevel', 'mainentityofpage', 'deliveryleadtime', 'warranty'];

    private const SPEC = ['@type', '@id', 'price', 'pricecurrency', 'valueaddedtaxincluded', 'validfrom', 'validthrough'];

    private const PRODUCTS = ['product', 'productgroup', 'productmodel', 'individualproduct', 'someproducts', 'vehicle', 'car', 'motorcycle'];

    private const PRICED = ['price', 'lowprice', 'highprice', 'pricespecification'];

    private const MOST = 2000;

    /** كلُّ وصفٍ له نوعٌ في الصفحة @var list<array<string, mixed>> */
    private array $nodes = [];

    private int $n = 0;

    private bool $broken = false;

    /**
     * @return array{price: ?array{name: string, amount: string, currency: string, passage: string}, why: ?string} `why` لماذا لم يُعرض ما أعلنته، و`null` إن لم تعلن شيئاً
     */
    public static function of(string $html, PageBody $body): array
    {
        $said = (new self)->read($html);
        if ($said === null || is_string($said)) return ['price' => null, 'why' => $said];
        $why = PriceLines::against($body, $said['amount'], $said['currency'], $said['name']);

        return ['price' => $why ? null : $said, 'why' => $why ? 'apart' : null];
    }

    /** @return array{name: string, amount: string, currency: string, passage: string}|string|null السعر، أو سببُ تركه، أو لا شيء */
    private function read(string $html): array|string|null
    {
        $d = PageBody::dom($html);
        if ($d === null) return null;
        $x = new \DOMXPath($d);
        foreach ($x->query('//script') ?: [] as $s) {
            if (! $s instanceof \DOMElement || stripos($s->getAttribute('type'), 'application/ld+json') === false) continue;
            $raw = trim((string) preg_replace('~^\s*(?:<!--|//<!\[CDATA\[)|(?:-->|//\]\]>)\s*$~', '', $s->textContent));
            $data = json_decode($raw, true, 64);
            if (is_array($data)) {
                if (stripos($raw, 'schema.org') !== false) $this->walk($data);
            } elseif (stripos($raw, 'price') !== false) $this->broken = true;
        }
        foreach ($x->query('//*[@itemscope and not(@itemprop)]') ?: [] as $e) if ($e instanceof \DOMElement && ($item = $this->item($e, 0)) !== []) $this->walk($item);
        $meta = self::meta($x);
        if ($this->broken || $this->n >= self::MOST) return 'broken';
        $data = $this->data();
        if (is_string($data) || is_string($meta)) return is_string($data) ? $data : $meta;
        if ($data === null || $meta === null) return $data ?? $meta;

        return $meta['amount'] === $data['amount'] && $meta['currency'] === $data['currency'] ? $data : 'two';
    }

    /** @return array{name: string, amount: string, currency: string, passage: string}|string|null */
    private function data(): array|string|null
    {
        $products = array_values(array_filter($this->nodes, static fn (array $n) => array_intersect(self::types($n), self::PRODUCTS) !== []));
        $priced = array_values(array_filter($this->nodes, static fn (array $n) => self::isPriced($n)));
        if ($priced === []) return null;
        // ما يُقال في عرضٍ بلا صنفٍ سعرُ خدمةٍ أو باقةٍ لا نعرف ما هي
        $names = [];
        foreach ($products as $p) $names[is_string($n = $p['name'] ?? null) ? hub_ar_norm(self::words($n)) : ''] = true;
        if (count($names) > 1) return 'many';
        if ($products === [] || isset($names['']) || ! in_array('product', self::types($products[0]), true)) return 'name';
        $name = self::words($products[0]['name']);
        $offers = [];
        $owned = 0;
        foreach ($products as $p) foreach (self::many($p['offers'] ?? []) as $o) {
            if (is_array($o) && array_keys($o) === ['@id']) $o = array_values(array_filter($priced, static fn (array $n) => ($n['@id'] ?? null) === $o['@id']))[0] ?? $o;
            $got = self::offer($o, $name);
            if (is_string($got)) return $got;
            $owned += 1 + (is_array($o) && is_array($o['pricespecification'] ?? null) ? count(self::many($o['pricespecification'])) : 0);
            $offers["{$got['amount']} {$got['currency']}"] = $got;
        }
        if (count($offers) > 1) return 'two';
        // في الصفحة سعرٌ ليس لهذا الصنف
        if ($offers === [] || $owned < count($priced)) return 'many';
        $got = array_values($offers)[0];
        $passage = (string) json_encode(['@type' => 'Product', 'name' => $products[0]['name'], 'offers' => ['@type' => 'Offer'] + $got['said']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return self::fits($name, $passage) ? ['name' => $name, 'amount' => $got['amount'], 'currency' => $got['currency'], 'passage' => $passage] : 'name';
    }

    /** @return array{amount: string, currency: string, said: array<string, mixed>}|string */
    private static function offer(mixed $o, string $name): array|string
    {
        if (! is_array($o)) return 'broken';
        if (array_intersect(self::types($o), ['aggregateoffer']) !== [] || isset($o['lowprice']) || isset($o['highprice']) || isset($o['offercount'])) return 'range';
        if (self::types($o) !== ['offer'] || array_diff(array_keys($o), self::OFFER) !== []) return 'unit';
        foreach ([$o['name'] ?? null, is_array($o['itemoffered'] ?? null) ? $o['itemoffered']['name'] ?? null : null] as $n) if ($n !== null && (! is_string($n) || hub_ar_norm(self::words($n)) !== hub_ar_norm($name))) return 'name';
        if (isset($o['description']) && (! is_string($o['description']) || PriceLines::isPartOfPrice($o['description']))) return 'unit';
        $said = array_filter(['price' => $o['price'] ?? null, 'priceCurrency' => $o['pricecurrency'] ?? null, 'priceValidUntil' => $o['pricevaliduntil'] ?? null], static fn ($v) => $v !== null);
        $all = [$o];
        foreach (self::many($o['pricespecification'] ?? []) as $s) {
            if (! is_array($s) || array_diff(array_keys($s), self::SPEC) !== [] || array_diff(self::types($s), ['pricespecification', 'unitpricespecification']) !== []) return 'unit';
            $all[] = $s;
            $said['priceSpecification'][] = array_filter(['price' => $s['price'] ?? null, 'priceCurrency' => $s['pricecurrency'] ?? null], static fn ($v) => $v !== null);
        }
        $ways = [];
        foreach ($all as $s) {
            foreach (['pricevaliduntil' => 1, 'validthrough' => 1, 'validfrom' => -1] as $k => $to) {
                if (! isset($s[$k])) continue;
                if (! is_string($s[$k]) || preg_match('/^\d{4}-\d\d-\d\d/', $s[$k]) !== 1) return 'late';
                if ((substr($s[$k], 0, 10) <=> now()->toDateString()) === -$to) return 'late';
            }
            if (! isset($s['price']) && $s === $o && count($all) > 1) continue;
            $a = self::amount($s['price'] ?? null, $c = is_string($s['pricecurrency'] ?? null) ? strtoupper(trim($s['pricecurrency'])) : '');
            if (! in_array($c, PriceLines::CODES, true)) return 'currency';
            if ($a === null) return 'amount';
            $ways["{$a} {$c}"] = [$a, $c];
        }
        if (count($ways) !== 1) return 'two';
        [$a, $c] = array_values($ways)[0];

        return ['amount' => $a, 'currency' => $c, 'said' => $said];
    }

    /** @return array{name: string, amount: string, currency: string, passage: string}|string|null */
    private static function meta(\DOMXPath $x): array|string|null
    {
        $of = $tags = [];
        foreach ($x->query('//meta[@content]') ?: [] as $m) {
            if (! $m instanceof \DOMElement) continue;
            $k = strtolower(trim($m->getAttribute('property') ?: $m->getAttribute('name')));
            if (! str_starts_with($k, 'product:') && ! in_array($k, ['og:title', 'og:type', 'og:price:amount', 'og:price:currency'], true)) continue;
            $v = trim($m->getAttribute('content'));
            if (! in_array($v, $of[$k] ?? [], true)) $of[$k][] = $v;
            if (in_array($k, ['og:title', 'product:price:amount', 'product:price:currency'], true)) $tags[$k] = (string) $m->ownerDocument?->saveHTML($m);
        }
        if (! isset($of['product:price:amount'])) return null;
        $amounts = [];
        foreach ($of as $k => $vs) if (preg_match('/^(?:product:(?:[a-z_]*price[a-z_]*)|og:price):amount$/', $k)) $amounts = [...$amounts, ...$vs];
        if (count(array_unique($amounts)) > 1) return 'two';
        $c = $of['product:price:currency'] ?? [];
        if (count($c) !== 1 || ! in_array($code = strtoupper($c[0]), PriceLines::CODES, true)) return 'currency';
        if (($a = self::amount($amounts[0], $code)) === null) return 'amount';
        foreach (array_keys($of) as $k) if (preg_match('/^product:.*(?:unit|period|duration|subscription|interval)/', $k)) return 'unit';
        $name = self::words($of['og:title'][0] ?? '');
        if (count($of['og:title'] ?? []) !== 1 || $name === '' || (isset($of['og:type']) && preg_match('/^(?:og:)?product(?:\.item)?$/i', $of['og:type'][0]) !== 1)) return 'name';
        $passage = implode(' ', $tags);

        return self::fits($name, $passage) ? ['name' => $name, 'amount' => $a, 'currency' => $code, 'passage' => $passage] : 'name';
    }

    private static function fits(string $name, string $passage): bool
    {
        return mb_strlen($name) <= 200 && mb_strlen($passage) <= 600;
    }

    /** النقطةُ فاصلةُ الكسر (schema.org). و«1.200» بعملةٍ كسرُها خانتان: ألفٌ ومئتان أم واحدٌ وخُمس؟ */
    private static function amount(mixed $v, string $currency): ?string
    {
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) return null;
        if (preg_match('/^\d{1,12}(?:\.(\d{1,6}))?$/', $v = trim((string) $v), $m) !== 1) return null;
        if (strlen($m[1] ?? '') === 3 && ! in_array($currency, PriceLines::THREE, true)) return null;
        if (strlen(rtrim($m[1] ?? '', '0')) > 3) return null;
        $a = BigDecimal::of($v);

        return $a->isZero() ? null : (string) $a->toScale(3, \Brick\Math\RoundingMode::UNNECESSARY);
    }

    /** يجمع كلَّ وصفٍ له نوعٌ أو سعر، بأسماء خاصيّاته صغيرةَ الأحرف */
    private function walk(mixed $v): void
    {
        if (! is_array($v) || ++$this->n >= self::MOST) return;
        if (! array_is_list($v)) {
            $v = array_change_key_case($v);
            if (isset($v['@type']) || self::isPriced($v)) $this->nodes[] = self::low($v);
        }
        foreach ($v as $in) $this->walk($in);
    }

    /** @param array<mixed> $v @return array<mixed> */
    private static function low(array $v): array
    {
        return array_map(static fn ($x) => is_array($x) ? self::low($x) : $x, array_is_list($v) ? $v : array_change_key_case($v));
    }

    /** @param array<mixed> $n */
    private static function isPriced(array $n): bool
    {
        return array_intersect(self::PRICED, array_keys($n)) !== [];
    }

    /** @param array<mixed> $n @return list<string> */
    private static function types(array $n): array
    {
        return array_values(array_unique(array_map(static fn ($t) => is_string($t) ? strtolower((string) preg_replace('~^.*[/#:]~', '', rtrim($t, '/'))) : '?', self::many($n['@type'] ?? []))));
    }

    /** @return list<mixed> */
    private static function many(mixed $v): array
    {
        return is_array($v) && array_is_list($v) ? $v : [$v];
    }

    private static function words(mixed $s): string
    {
        return is_string($s) ? trim((string) preg_replace('/[\s\p{Cf}]+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : '';
    }

    /** microdata بشكل JSON-LD نفسِه، فيُحكم عليهما حكمٌ واحد @return array<string, mixed> */
    private function item(\DOMElement $e, int $deep): array
    {
        if ($deep > 12 || ++$this->n >= self::MOST) return [];
        $type = trim($e->getAttribute('itemtype'));
        if ($e->hasAttribute('itemref')) $this->broken = true;
        $out = $type === '' || stripos($type, 'schema.org') !== false ? ['@type' => preg_split('/\s+/', $type) ?: []] : [];
        $add = static function (string $names, mixed $v) use (&$out): void {
            foreach (array_filter(preg_split('/\s+/', strtolower(trim($names))) ?: []) as $n) $out[$n] = array_key_exists($n, $out) ? [...self::many($out[$n]), $v] : $v;
        };
        $in = function (\DOMElement $at) use (&$in, $add, $deep): void {
            foreach ($at->childNodes as $c) {
                if (! $c instanceof \DOMElement) continue;
                if ($c->hasAttribute('itemscope')) {
                    if ($c->hasAttribute('itemprop')) $add($c->getAttribute('itemprop'), $this->item($c, $deep + 1));
                    continue;
                }
                if ($c->hasAttribute('itemprop')) $add($c->getAttribute('itemprop'), trim($c->hasAttribute('content') ? $c->getAttribute('content') : ($c->getAttribute('datetime') ?: ($c->getAttribute('href') ?: $c->textContent))));
                $in($c);
            }
        };
        $in($e);

        return $out;
    }
}
