<?php

namespace App\Support\Security\Scanning;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Scanning/ScanVerdict.php
 *
 * ما قاله الفاحصُ في ملف. «لم يُجب» ليس «نظيفاً» أضعف: لم ينظر أحدٌ فيه.
 */
final readonly class ScanVerdict
{
    public const CLEAN = 'clean';

    public const INFECTED = 'infected';

    public const SILENT = 'silent';

    public const TOO_LARGE = 'too_large';

    public const UNREADABLE = 'unreadable';

    private function __construct(public string $state, public ?string $engine = null, public ?string $version = null, public ?string $finding = null) {}

    public static function clean(string $engine, ?string $version = null): self
    {
        return new self(self::CLEAN, $engine, $version);
    }

    /** @param string $finding اسمُ ما وجده كما يسمّيه الفاحص */
    public static function infected(string $engine, string $finding, ?string $version = null): self
    {
        return new self(self::INFECTED, $engine, $version, $finding);
    }

    public static function silent(): self
    {
        return new self(self::SILENT);
    }

    public static function tooLarge(string $engine, ?string $version = null): self
    {
        return new self(self::TOO_LARGE, $engine, $version);
    }

    /** مختومٌ لا يُفتح على هذا الخادم: لم يصل إلى الفاحص، ولا يصل إلى أحد */
    public static function unreadable(): self
    {
        return new self(self::UNREADABLE);
    }

    /** نظر فيه وقال كلمةً تُحفظ */
    public function settled(): bool
    {
        return $this->state === self::CLEAN || $this->state === self::INFECTED;
    }
}
