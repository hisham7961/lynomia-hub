<?php

namespace Tests\Concerns;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;

/** يملأ استمارةً على صفحةٍ كما يملؤها متصفّح: ما عليها كما هو، وما يكتبه الشخصُ فوقه. فلا يُختبَر بابٌ بما لا ترسله صفحتُه. */
trait FillsAForm
{
    /**
     * @param  array<string, string|list<string>|null>  $fill  باسم الحقل كما هو على الصفحة. وnull لا يُرسَل
     * @return array<string, mixed>
     */
    private static function filled(TestResponse $page, string $action, array $fill = []): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">' . $page->getContent());
        $xpath = new DOMXPath($dom);
        $forms = $xpath->query('//form[@action="' . $action . '"]');
        self::assertNotFalse($forms);
        self::assertGreaterThan(0, $forms->length, "لا استمارةَ على الصفحة إلى {$action}");
        $form = $forms->item(0);
        self::assertInstanceOf(DOMElement::class, $form);

        $its = [];
        $id = $form->getAttribute('id');
        foreach ($xpath->query('.//input|.//select|.//textarea', $form) ?: [] as $one) $its[] = $one;
        if ($id !== '') foreach ($xpath->query("//input[@form='{$id}']|//select[@form='{$id}']") ?: [] as $one) $its[] = $one;

        $pairs = [];
        foreach ($its as $one) {
            if (! $one instanceof DOMElement || $one->hasAttribute('disabled') || $one->getAttribute('name') === '') continue;
            [$name, $type] = [$one->getAttribute('name'), $one->getAttribute('type')];
            if (in_array($type, ['file', 'submit'], true) || (in_array($type, ['checkbox', 'radio'], true) && ! $one->hasAttribute('checked'))) continue;
            if ($one->nodeName !== 'select') {
                $pairs[] = [$name, $one->nodeName === 'textarea' ? $one->textContent : $one->getAttribute('value')];

                continue;
            }
            $options = $xpath->query('.//option', $one) ?: [];
            $chosen = null;
            foreach ($options as $option) if ($option instanceof DOMElement && ($chosen === null || $option->hasAttribute('selected'))) $chosen = $option->getAttribute('value');
            if ($chosen !== null) $pairs[] = [$name, $chosen];
        }

        foreach ($fill as $name => $value) {
            $at = array_keys(array_filter($pairs, static fn (array $one): bool => $one[0] === $name));
            if (is_string($value) && str_ends_with($name, '[]') && $at !== []) {
                $pairs[$at[0]][1] = $value;

                continue;
            }
            foreach ($at as $one) unset($pairs[$one]);
            foreach ($value === null ? [] : (array) $value as $one) $pairs[] = [$name, $one];
        }

        $sent = [];
        parse_str(implode('&', array_map(static fn (array $one): string => rawurlencode($one[0]) . '=' . rawurlencode($one[1]), $pairs)), $sent);
        unset($sent['_token']);

        return $sent;
    }

    /** @return list<string> ما يُسأل عن تأكيده على الصفحة */
    private static function ticks(TestResponse $page): array
    {
        preg_match_all('/<input type="checkbox" name="acknowledged\[\]" value="([a-z_]+)"/', (string) $page->getContent(), $all);

        return $all[1];
    }
}
