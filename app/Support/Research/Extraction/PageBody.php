<?php

namespace App\Support\Research\Extraction;

/**
 * **الصفحةُ كما يراها زائرُها:** سطورُها، وأيُّها مشطوب. وما أخفته عنه لا سطرَ له.
 *
 * وبين رقمين كتبتهما الصفحةُ في وسمين فراغٌ هنا، ولو التصقا في نصِّها: «١٢» و«٥٠٠» مرفوعةٌ بعدها ليست اثني عشر ألفاً.
 */
final class PageBody
{
    /** ما بعدها لا يُقرأ */
    private const MOST = 5000;

    private const BLOCKS = ['address', 'article', 'aside', 'blockquote', 'body', 'button', 'caption', 'dd', 'details', 'dialog', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'legend', 'li', 'main', 'nav', 'ol', 'option', 'p', 'pre', 'section', 'select', 'summary', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul'];

    private const SKIP = ['head', 'script', 'style', 'noscript', 'svg', 'template', 'iframe', 'textarea', 'datalist', 'title'];

    /** اسمُ صنفٍ في CSS يقول إن السعرَ قديم */
    private const OLD = '~(?:^|[\s_-])(?:old|was|before|previous|original|compare(?:d)?(?:[_-]at)?|strike(?:d|through|out)?|line-through|crossed(?:-out)?)(?:$|[\s_-])~i';

    /** @var list<array{text: string, old: bool}> */
    public array $lines = [];

    private string $now = '';

    private bool $old = false;

    private bool $edge = false;

    /** @var array<string, true> أصنافُ CSS التي تشطبها الصفحةُ في أنماطها */
    private array $struck = [];

    private function __construct()
    {
    }

    public static function of(string $html): self
    {
        $s = new self;
        preg_match_all('~<style\b[^>]*>(.*?)</style>~is', $html, $css);
        preg_match_all('~([^{}]+)\{[^{}]*line-through~i', implode("\n", $css[1]), $rules);
        foreach ($rules[1] as $r) if (preg_match_all('~\.([\w-]+)(?=\s*(?:,|$))~', $r, $m)) $s->struck += array_fill_keys($m[1], true);
        $body = self::dom($html)?->getElementsByTagName('body')->item(0);
        if ($body !== null) $s->walk($body, false);
        $s->flush();

        return $s;
    }

    public static function dom(string $html): ?\DOMDocument
    {
        $d = new \DOMDocument;
        $was = libxml_use_internal_errors(true);
        $ok = @$d->loadHTML('<?xml encoding="UTF-8">' . mb_scrub($html), LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($was);

        return $ok ? $d : null;
    }

    public function text(): string
    {
        return implode("\n", array_column($this->lines, 'text'));
    }

    private function walk(\DOMNode $n, bool $old): void
    {
        foreach ($n->childNodes as $c) {
            if (count($this->lines) >= self::MOST) return;
            if ($c instanceof \DOMText) {
                $this->say($c->data, $old);
                continue;
            }
            if (! $c instanceof \DOMElement) continue;
            $tag = strtolower($c->tagName);
            if ($tag === 'br') {
                $this->flush();
                continue;
            }
            if (in_array($tag, self::SKIP, true) || self::hidden($c)) continue;
            $mine = $old || in_array($tag, ['del', 's', 'strike'], true) || $this->isStruck($c);
            $this->edge = true;
            if (self::isBlock($c, $tag)) {
                $this->flush();
                $this->walk($c, $mine);
                $this->flush();
            } else {
                $this->walk($c, $mine);
            }
            $this->edge = true;
        }
    }

    private static function isBlock(\DOMElement $e, string $tag): bool
    {
        if (in_array($tag, self::BLOCKS, true)) return true;
        foreach ($e->childNodes as $c) if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), self::BLOCKS, true)) return true;

        return false;
    }

    private static function hidden(\DOMElement $e): bool
    {
        return $e->hasAttribute('hidden') || preg_match('~(?:display\s*:\s*none|visibility\s*:\s*hidden)~i', $e->getAttribute('style')) === 1;
    }

    private function isStruck(\DOMElement $e): bool
    {
        if (preg_match('~line-through~i', $e->getAttribute('style')) === 1) return true;
        $class = $e->getAttribute('class');
        // الصندوقُ كلُّه لا يُعدّ قديماً لاسمه: ما قصُر وحدَه
        if ($class === '' || mb_strlen(trim($e->textContent)) > 60) return false;
        foreach (preg_split('/\s+/', $class) ?: [] as $one) if (isset($this->struck[$one])) return true;

        return preg_match(self::OLD, (string) preg_replace('/([a-z])([A-Z])/', '$1-$2', $class)) === 1;
    }

    private function say(string $t, bool $old): void
    {
        $t = self::flat($t);
        if (trim($t) === '') {
            if ($t !== '') $this->now .= ' ';

            return;
        }
        if ($this->edge && preg_match('/[\p{L}\p{N}]$/u', $this->now) && preg_match('/^[\p{L}\p{N}]/u', $t) && (preg_match('/\p{N}$/u', $this->now) || preg_match('/^\p{N}/u', $t))) $this->now .= ' ';
        $this->edge = false;
        $this->now .= $t;
        if ($old && preg_match('/\p{N}/u', $t)) $this->old = true;
    }

    private function flush(): void
    {
        $t = trim(self::flat($this->now));
        if ($t !== '' && count($this->lines) < self::MOST) $this->lines[] = ['text' => $t, 'old' => $this->old];
        $this->now = '';
        $this->old = false;
    }

    private static function flat(string $s): string
    {
        return (string) preg_replace(['/[\p{Cf}\p{Co}\x{0000}-\x{0008}]+/u', '/\s+/u'], ['', ' '], $s);
    }
}
