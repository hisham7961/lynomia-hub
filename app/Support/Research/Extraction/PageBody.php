<?php

namespace App\Support\Research\Extraction;

/**
 * **الصفحةُ كما يراها زائرُها:** سطورُها. وما أخفته عنه لا سطرَ له.
 *
 * وبين رقمين كتبتهما الصفحةُ في وسمين فراغٌ هنا، ولو التصقا في نصِّها: «١٢» و«٥٠٠» مرفوعةٌ بعدها ليست اثني عشر ألفاً.
 */
final class PageBody
{
    /** ما بعدها لا يُقرأ */
    private const MOST = 5000;

    private const BLOCKS = ['address', 'article', 'aside', 'blockquote', 'body', 'button', 'caption', 'dd', 'details', 'dialog', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'legend', 'li', 'main', 'nav', 'ol', 'option', 'p', 'pre', 'section', 'select', 'summary', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul'];

    private const SKIP = ['head', 'script', 'style', 'noscript', 'svg', 'template', 'iframe', 'textarea', 'datalist', 'title'];

    /** @var list<string> */
    public array $lines = [];

    private string $now = '';

    private bool $edge = false;

    private function __construct()
    {
    }

    public static function of(string $html): self
    {
        $s = new self;
        $body = self::dom($html)?->getElementsByTagName('body')->item(0);
        if ($body !== null) $s->walk($body);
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
        return implode("\n", $this->lines);
    }

    private function walk(\DOMNode $n): void
    {
        foreach ($n->childNodes as $c) {
            if (count($this->lines) >= self::MOST) return;
            if ($c instanceof \DOMText) {
                $this->say($c->data);
                continue;
            }
            if (! $c instanceof \DOMElement) continue;
            $tag = strtolower($c->tagName);
            if ($tag === 'br') {
                $this->flush();
                continue;
            }
            if (in_array($tag, self::SKIP, true) || self::hidden($c)) continue;
            $this->edge = true;
            if (self::isBlock($c, $tag)) {
                $this->flush();
                $this->walk($c);
                $this->flush();
            } else {
                $this->walk($c);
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

    private function say(string $t): void
    {
        $t = self::flat($t);
        if (trim($t) === '') {
            if ($t !== '') $this->now .= ' ';

            return;
        }
        if ($this->edge && preg_match('/[\p{L}\p{N}]$/u', $this->now) && preg_match('/^[\p{L}\p{N}]/u', $t) && (preg_match('/\p{N}$/u', $this->now) || preg_match('/^\p{N}/u', $t))) $this->now .= ' ';
        $this->edge = false;
        $this->now .= $t;
    }

    private function flush(): void
    {
        $t = trim(self::flat($this->now));
        if ($t !== '' && count($this->lines) < self::MOST) $this->lines[] = $t;
        $this->now = '';
    }

    private static function flat(string $s): string
    {
        return (string) preg_replace(['/[\p{Cf}\p{Co}\x{0000}-\x{0008}]+/u', '/\s+/u'], ['', ' '], $s);
    }
}
