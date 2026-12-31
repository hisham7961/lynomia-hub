<?php

namespace App\Support\Insights\Books\Audit;

/**
 * جوابُ فحصٍ واحدٍ عن مدّةٍ واحدة: لم يجد شيئاً، أو وجد، أو **لم يُفحص** وسببُه. والثالثُ ليس سلامةً ولا يُعدّ معها.
 * و`notes` سجلاتٌ قابلها ولم يحكم فيها، بعددها وسببها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/CheckResult.php
 */
final readonly class AuditAnswer
{
    public const CLEAN = 'clean';
    public const FOUND = 'found';
    public const NOT_CHECKED = 'not_checked';

    /** لا سجلَّ من هذا الصنف في المدّة */
    public const NOTHING = 'nothing_to_examine';

    /** ما بعده لا يُقرأ: دفترٌ فيه هذا العددُ من صنفٍ واحدٍ عيبُه عادةٌ لا سجلات */
    public const MOST = 2000;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $notes
     */
    private function __construct(public string $status, public ?string $code, public ?string $said, public int $examined, public array $rows, public array $notes)
    {
    }

    /** @param list<array<string, mixed>> $rows @param list<string> $notes */
    public static function of(int $examined, array $rows, array $notes = []): self
    {
        if ($examined === 0 && $rows === []) return new self(self::NOT_CHECKED, self::NOTHING, 'لا سجلَّ من هذا الصنف في المدّة', 0, [], $notes);

        return new self($rows === [] ? self::CLEAN : self::FOUND, null, null, $examined, $rows, $notes);
    }

    public static function skipped(string $code, string $said): self
    {
        return new self(self::NOT_CHECKED, $code, $said, 0, [], []);
    }

    /** ملاحظةٌ تُقال حين يكون لها عدد @return list<string> */
    public static function note(int $n, string $words): array
    {
        return $n === 0 ? [] : [str_replace('{n}', (string) $n, $words)];
    }

    /** أقُرئ كلُّ ما في المدّة، فما غاب عن الجواب زال؟ */
    public function whole(): bool
    {
        return ($this->status !== self::NOT_CHECKED || $this->code === self::NOTHING) && count($this->rows) < self::MOST;
    }
}
