<?php

namespace Tests\Concerns;

/** يأخذ من الصفحة ما يرسله نموذجُها، فيُختبر ما عُرض لا ما نعرفه نحن */
trait ReadsAPage
{
    /** النماذجُ التي ترسل إلى هذا العنوان، بحقولها المخفيّة وأزرارها @return list<array<string, string|list<string>>> */
    protected static function forms(string $html, string $action): array
    {
        $page = new \DOMDocument;
        @$page->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $its = [];
        foreach ($page->getElementsByTagName('form') as $form) {
            if (strtok($form->getAttribute('action'), '#') !== $action || strtoupper($form->getAttribute('method')) !== 'POST') continue;
            $fields = [];
            foreach ($form->getElementsByTagName('input') as $one) {
                $name = $one->getAttribute('name');
                if ($name === '' || $name === '_token' || $one->getAttribute('type') !== 'hidden') continue;
                if (str_ends_with($name, '[]')) $fields[substr($name, 0, -2)][] = $one->getAttribute('value');
                else $fields[$name] = $one->getAttribute('value');
            }
            $its[] = $fields;
        }

        return $its;
    }

    /** ما يراه القارئُ من الصفحة: نصُّها بلا وسوم */
    protected static function words(string $html): string
    {
        $main = preg_match('#<main\b.*?</main>#su', $html, $its) === 1 ? $its[0] : $html;
        $main = (string) preg_replace('#<(script|style|svg)\b.*?</\1>#su', ' ', $main);

        $words = html_entity_decode(strip_tags((string) preg_replace('/<[^>]+>/', ' $0', $main)), ENT_QUOTES, 'UTF-8');

        return trim((string) preg_replace(['/\s+/u', '/ (?=[:،.؛؟])/u'], [' ', ''], $words));
    }
}
