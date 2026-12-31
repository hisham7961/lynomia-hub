<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Contracts\ReadsAFile;
use ZipArchive;

/**
 * أنواعُ الملفات التي تُقرأ، وأيُّها ملفٌّ ممّا فيه. واسمُه عليه أن يوافق ذلك فقط.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Format.php
 */
final class Format
{
    public const CSV = 'csv';

    public const XLSX = 'xlsx';

    public const OFX = 'ofx';

    public const MT940 = 'mt940';

    public const CAMT = 'camt';

    public const JSON = 'json';

    /** تُكتب بجانب كلِّ حالةٍ جاءت من ملفّ، ليُعرف ما قرأها */
    public const VERSION = 1;

    public const ALL = [self::CSV, self::XLSX, self::OFX, self::MT940, self::CAMT, self::JSON];

    /** ما هو كشفُ بنكٍ بنفسه. والباقي جداولُ يقول شخصٌ معنى أعمدتها */
    public const STATEMENTS = [self::OFX, self::MT940, self::CAMT];

    /** الأسماءُ التي يأتي بها كلُّ نوع */
    public const NAMES = [
        self::CSV => ['csv', 'tsv', 'txt'], self::XLSX => ['xlsx'], self::OFX => ['ofx', 'qfx', 'xml'], self::MT940 => ['mt940', '940', 'sta', 'swi', 'txt'],
        self::CAMT => ['xml', 'camt'], self::JSON => ['json', 'jsonl'],
    ];

    /** كم يُنظر فيه من النصّ ليُعرف ما هو */
    private const LOOKED_AT = 65_536;

    /** @throws FileRefused */
    public static function of(string $path, string $extension, ?string $letters): string
    {
        $format = self::recognise($path, $letters);

        return in_array(strtolower($extension), self::NAMES[$format], true) ? $format : throw new FileRefused(FileRefused::NOT_WHAT_IT_SAYS);
    }

    public static function isAStatement(string $format): bool
    {
        return in_array($format, self::STATEMENTS, true);
    }

    /** @return list<string> كلُّ نهايةِ اسمٍ تُقبل */
    public static function extensions(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::NAMES))));
    }

    /**
     * أسماءُ أعمدة الجدول وأين تقف فيه.
     *
     * @param  array<string, mixed>  $told  كما يأخذه {@see self::reader()}
     * @return array{line: ?int, sheet: ?int, headings: list<string>}
     */
    public static function head(string $format, string $path, array $told = []): array
    {
        return $format === self::JSON ? ['line' => null, 'sheet' => null, 'headings' => (new Json)->headings($path)] : self::table($format, $told)->headings($path);
    }

    /**
     * الأوراقُ الأخرى في المصنَّف التي فيها جدول، من واحد. ولا شيءَ حيث قال شخصٌ أيُّها هي.
     *
     * @param  array<string, mixed>  $told
     * @return list<int>
     */
    public static function otherSheets(string $format, string $path, array $told, ?int $chosen): array
    {
        return $format !== self::XLSX || $chosen === null ? [] : self::table($format, ['sheet' => $told['sheet'] ?? null])->otherSheets($path, $chosen);
    }

    /** @param  array<string, mixed>  $told  ما قاله شخصٌ عن جدول: `headings_at`، `sheet` */
    public static function reader(string $format, array $told = []): ReadsAFile
    {
        return match ($format) {
            self::OFX => new Ofx,
            self::MT940 => new Mt940,
            self::CAMT => new Camt,
            self::JSON => new Json,
            default => self::table($format, $told),
        };
    }

    /** @param  array<string, mixed>  $told */
    private static function table(string $format, array $told): Table
    {
        return new Table($format, isset($told['headings_at']) ? (int) $told['headings_at'] : null, isset($told['sheet']) ? (int) $told['sheet'] : null);
    }

    private static function recognise(string $path, ?string $letters): string
    {
        $head = (string) file_get_contents($path, false, null, 0, self::LOOKED_AT);
        if ($head === '') throw new FileRefused(FileRefused::EMPTY);
        if (str_starts_with($head, "PK\x03\x04")) return self::workbook($path);
        if ($letters === null) throw new FileRefused(FileRefused::NOT_KNOWN);

        $said = ltrim(CharacterSet::decode(strlen($head) % 2 === 1 ? substr($head, 0, -1) : $head, $letters));

        return match (true) {
            $said === '' => throw new FileRefused(FileRefused::EMPTY),
            // قائمةُ إبدالٍ تقف قبل أوّل عنصر: تُلقى هنا أو عند القارئ نفسِه
            preg_match('/^OFXHEADER\s*:|^(?:<\?xml[^>]*\?>\s*)?(?:<\?OFX\b|<OFX>)/i', $said) === 1 => self::OFX,
            preg_match('/<!(?:DOCTYPE|ENTITY)/i', $said) === 1 && str_starts_with($said, '<') => throw new FileRefused(FileRefused::ENTITIES),
            preg_match('/^<[^>]*>?.*urn:iso:std:iso:20022:tech:xsd:camt\.05[234]\./s', $said) === 1 => self::CAMT,
            str_starts_with($said, '<') => throw new FileRefused(FileRefused::NOT_KNOWN),
            preg_match('/^:60[FM]:/m', $said) === 1 && preg_match('/^(?:\{4:\s*)?:20:/m', $said) === 1 => self::MT940,
            preg_match('/^:34F:/m', $said) === 1 && preg_match('/^:20:/m', $said) === 1 => throw new FileRefused(FileRefused::INTERIM),
            str_starts_with($said, '{1:') || preg_match('/^:20:/', $said) === 1 => throw new FileRefused(preg_match('/^:28C?:/m', $said) === 1 ? FileRefused::CUT_OFF : FileRefused::NOT_KNOWN),
            preg_match('/^[\[{]\s*(?:["{\[\]}]|$)/', $said) === 1 => self::JSON,
            str_starts_with($said, '%PDF') => throw new FileRefused(FileRefused::NOT_KNOWN),
            default => self::CSV,
        };
    }

    private static function workbook(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) throw new FileRefused(FileRefused::CUT_OFF);

        try {
            [$isAWorkbook, $holdsAMacro] = [$zip->locateName('xl/workbook.xml') !== false, false];
            for ($at = 0; $at < $zip->numFiles; $at++) $holdsAMacro = $holdsAMacro || preg_match('/vbaProject|macrosheets\/|activeX\//i', (string) $zip->getNameIndex($at)) === 1;
        } finally {
            $zip->close();
        }

        return match (true) {
            $holdsAMacro => throw new FileRefused(FileRefused::MACRO),
            ! $isAWorkbook => throw new FileRefused(FileRefused::NOT_KNOWN),
            default => self::XLSX,
        };
    }
}
