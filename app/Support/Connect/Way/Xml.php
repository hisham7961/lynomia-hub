<?php

namespace App\Support\Connect\Way;

use XMLReader;

/**
 * جوابٌ بـXML كالأشياء والقوائم التي يعنيها، ليقرأه البيانُ كغيره: القيمةُ نصّ، وعنصرٌ بلا شيءٍ لم يُقل، وما لا يحمل إلا
 * أشياءَ باسمٍ واحدٍ قائمتُها حيث كان الاسمُ `item` أو `member` أو `entry` أو تكرّر أو كان مفردَ اسمها. والسماتُ تُترك.
 *
 * لا يُجلب شيءٌ ولا يُقرأ تعريفٌ ولا يُجرى إبدال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Xml.php
 */
final class Xml
{
    private const DEEPEST = 40;

    private const OF_A_LIST = ['item', 'member', 'entry'];

    /** @return array<string, mixed>|false ما داخل الجذر، أو false حيث لا يُقرأ إلى آخره */
    public static function read(string $text): array|false
    {
        $before = libxml_use_internal_errors(true);
        $reader = new XMLReader;

        try {
            if ($text === '' || ! $reader->XML($text, null, LIBXML_NONET | LIBXML_COMPACT)) {
                return false;
            }

            while (@$reader->read()) {
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY_REF], true)) {
                    return false;
                }

                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $told = self::inside($reader);

                    // وما يقف بعد نهاية الجذر ليس جواباً أيضاً.
                    while (@$reader->read()) {
                        continue;
                    }

                    return $told === false || libxml_get_errors() !== [] ? false : (is_array($told) ? $told : []);
                }
            }

            return false;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    private static function inside(XMLReader $reader): mixed
    {
        if ($reader->isEmptyElement) {
            return null;
        }

        if ($reader->depth > self::DEEPEST) {
            return false;
        }

        [$name, $depth, $text, $things] = [$reader->localName, $reader->depth, '', []];

        while (@$reader->read()) {
            switch ($reader->nodeType) {
                case XMLReader::ENTITY_REF:
                    return false;
                case XMLReader::TEXT:
                case XMLReader::CDATA:
                    $text .= $reader->value;
                    break;
                case XMLReader::ELEMENT:
                    $of = $reader->localName;
                    $one = self::inside($reader);

                    if ($one === false) {
                        return false;
                    }

                    $things[$of][] = $one;
                    break;
                case XMLReader::END_ELEMENT:
                    if ($reader->depth === $depth) {
                        return self::meant($name, trim($text), $things);
                    }
            }
        }

        // انتهى قبل أن ينتهي هذا.
        return false;
    }

    /** @param  array<string, list<mixed>>  $things */
    private static function meant(string $name, string $text, array $things): mixed
    {
        if ($things === []) {
            return $text === '' ? null : $text;
        }

        $only = (string) array_key_first($things);

        if (count($things) === 1 && (count($things[$only]) > 1 || in_array($only, self::OF_A_LIST, true) || $name === $only.'s' || $name === $only.'List')) {
            return $things[$only];
        }

        return array_map(static fn (array $ones): mixed => count($ones) === 1 ? $ones[0] : $ones, $things);
    }
}
