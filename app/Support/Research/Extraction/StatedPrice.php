<?php

namespace App\Support\Research\Extraction;

/**
 * ما **تعلنه الصفحةُ بياناً لا كلاماً** عن الأسعار: schema.org (JSON-LD أو microdata)، ووسوم `product:*` و`og:price:*`. يُعرض كما كُتب
 * ولا يُحكم عليه: قد يكون قديماً أو لقسطٍ أو لصنفٍ آخر، والقارئُ يراه بجانب نصِّ الصفحة ويكتب السعرَ بنفسه.
 */
final class StatedPrice
{
    public const WHY = ['broken' => 'في الصفحة بياناتُ أسعارٍ لم نقدر على قراءتها', 'more' => 'وفي بياناتها أسعارٌ أكثرُ مما عُرض'];

    /** كم بياناً يُحفظ من الصفحة */
    public const SHOWN = 20;

    private const LONG = 500;

    private const PRICED = ['price', 'lowprice', 'highprice', 'pricespecification'];

    private const NUMBERS = ['price', 'lowprice', 'highprice'];

    /** ما حول السعر ولا يقول عنه شيئاً، أو فيه ثمنُ غيره كالتوصيل */
    private const ASIDE = ['@context', '@id', 'url', 'image', 'seller', 'offeredby', 'hasmerchantreturnpolicy', 'shippingdetails', 'offers'];

    private const MOST = 2000;

    /** @var array<string, array{text: string, numbers: list<string>, currencies: list<string>}> */
    private array $said = [];

    private int $n = 0;

    private bool $broken = false;

    /** @return array{said: list<array{text: string, numbers: list<string>, currencies: list<string>}>, why: array<string, int>} */
    public static function of(string $html): array
    {
        $s = new self;
        $s->read($html);
        $all = array_values($s->said);
        $more = count($all) - self::SHOWN;

        return ['said' => array_slice($all, 0, self::SHOWN), 'why' => ($s->broken || $s->n >= self::MOST ? ['broken' => 1] : []) + ($more > 0 ? ['more' => $more] : [])];
    }

    private function read(string $html): void
    {
        $d = PageBody::dom($html);
        if ($d === null) return;
        $x = new \DOMXPath($d);
        foreach ($x->query('//script') ?: [] as $s) {
            if (! $s instanceof \DOMElement || stripos($s->getAttribute('type'), 'application/ld+json') === false) continue;
            $raw = trim((string) preg_replace('~^\s*(?:<!--|//<!\[CDATA\[)|(?:-->|//\]\]>)\s*$~', '', $s->textContent));
            // «12.500» رقماً لا تبقى أصفارُه بعد القراءة، فيُقرأ نصّاً كما كُتب
            $data = json_decode((string) preg_replace('~("(?:price|lowPrice|highPrice)"\s*:\s*)(-?\d+(?:\.\d+)?)(?=\s*[,}\]])~i', '$1"$2"', $raw), true, 64);
            if (is_array($data)) $this->walk($data, []);
            elseif (stripos($raw, 'price') !== false) $this->broken = true;
        }
        foreach ($x->query('//*[@itemscope and not(@itemprop)]') ?: [] as $e) if ($e instanceof \DOMElement) $this->walk($this->item($e, 0), []);
        $this->meta($x);
    }

    /** كلُّ وصفٍ فيه سعرٌ بيانٌ واحد، ومعه اسمُ ما هو له @param array<mixed> $v @param list<string> $of */
    private function walk(array $v, array $of): void
    {
        if (++$this->n >= self::MOST) return;
        $isPriced = false;
        if (! array_is_list($v)) {
            $keys = array_change_key_case($v);
            $isPriced = array_intersect(self::PRICED, array_keys($keys)) !== [];
            if ($isPriced) $this->say([...$of, ...self::leaves($v)], self::numbers($v), self::numbers($v, ['pricecurrency']));
            $mine = [];
            foreach (['name', 'category', 'description'] as $k) if (is_string($keys[$k] ?? null) && $keys[$k] !== '') $mine[] = "{$k}: " . hub_fit(self::words($keys[$k]), 120);
            if ($mine !== []) $of = $mine;
        }
        foreach ($v as $k => $in) if (is_array($in) && ! ($isPriced && strtolower((string) $k) === 'pricespecification')) $this->walk($in, $of);
    }

    /** @param list<string> $parts @param list<string> $numbers @param list<string> $currencies */
    private function say(array $parts, array $numbers, array $currencies): void
    {
        $text = hub_fit(implode(' · ', $parts), self::LONG);
        if ($text !== '') $this->said[$text] ??= ['text' => $text, 'numbers' => array_slice(array_values(array_unique($numbers)), 0, 20), 'currencies' => array_slice(array_values(array_unique($currencies)), 0, 20)];
    }

    /** خاصيّاتُه وقيمُها كما كتبتها الصفحة @param array<mixed> $v @return list<string> */
    private static function leaves(array $v): array
    {
        $out = [];
        foreach ($v as $k => $x) {
            if (in_array(strtolower((string) $k), self::ASIDE, true)) continue;
            foreach (is_array($x) && array_is_list($x) ? $x : [$x] as $one) {
                if (is_array($one)) $out = [...$out, ...self::leaves($one)];
                elseif (is_scalar($one) && ($w = self::words(is_bool($one) ? ($one ? 'true' : 'false') : (string) $one)) !== '') $out[] = "{$k}: " . hub_fit($w, 120);
            }
        }

        return $out;
    }

    /** المبالغُ كما كُتبت، أو قيمُ خاصيّاتٍ أخرى معها @param array<mixed> $v @param list<string> $keys @return list<string> */
    private static function numbers(array $v, array $keys = self::NUMBERS): array
    {
        $out = [];
        foreach ($v as $k => $x) {
            $k = strtolower((string) $k);
            foreach (is_array($x) && array_is_list($x) ? $x : [$x] as $one) {
                if (is_array($one) && $k === 'pricespecification') $out = [...$out, ...self::numbers($one, $keys)];
                elseif (is_scalar($one) && in_array($k, $keys, true)) $out[] = hub_fit(self::words((string) $one), 60);
            }
        }

        return $out;
    }

    private function meta(\DOMXPath $x): void
    {
        $tags = $numbers = $currencies = $title = [];
        foreach ($x->query('//meta[@content]') ?: [] as $m) {
            if (! $m instanceof \DOMElement) continue;
            $k = trim($m->getAttribute('property') ?: $m->getAttribute('name'));
            $v = self::words($m->getAttribute('content'));
            if ($v === '') continue;
            if (strcasecmp($k, 'og:title') === 0) $title[] = "{$k}: " . hub_fit($v, 120);
            if (preg_match('/^(?:product|og:price)(?::|$)/i', $k) !== 1) continue;
            $tags[] = "{$k}: " . hub_fit($v, 120);
            if (preg_match('/price.*amount$/i', $k) === 1) $numbers[] = hub_fit($v, 60);
            if (preg_match('/price.*currency$/i', $k) === 1) $currencies[] = hub_fit($v, 60);
        }
        if ($numbers !== []) $this->say([...$title, ...$tags], $numbers, $currencies);
    }

    private static function words(string $s): string
    {
        return trim((string) preg_replace('/[\s\p{Cf}]+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** microdata بشكل JSON-LD نفسِه @return array<string, mixed> */
    private function item(\DOMElement $e, int $deep): array
    {
        if ($deep > 12 || ++$this->n >= self::MOST) return [];
        if ($e->hasAttribute('itemref')) $this->broken = true;
        $type = trim((string) preg_replace('~\S*[/#]~', '', $e->getAttribute('itemtype')));
        $out = $type === '' ? [] : ['@type' => $type];
        $add = static function (string $names, mixed $v) use (&$out): void {
            foreach (array_filter(preg_split('/\s+/', trim($names)) ?: []) as $n) $out[$n] = ! array_key_exists($n, $out) ? $v : [...(is_array($out[$n]) && array_is_list($out[$n]) ? $out[$n] : [$out[$n]]), $v];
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
