<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Files\Bank\Section;
use App\Support\Connect\Files\Bank\Statements;
use App\Support\Connect\Files\Shapes\Shaper;
use Closure;
use Generator;

/**
 * ملفٌّ واحدٌ مفتوح، يُقرأ على ما هو: كشوفُ بنكٍ، أو جدولٌ بشكله.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Reading.php
 */
final readonly class Reading
{
    /**
     * @param  (Closure(): iterable<int, array<string, string>>)|null  $lines  أسطرُ جدول
     * @param  (Closure(): Shaper)|null  $shaper
     */
    private function __construct(private Numbered $numbered, private ?Statements $statements, private ?Closure $lines, private ?Closure $shaper, private ?string $account) {}

    public static function ofStatements(Numbered $numbered, Statements $statements, ?string $account): self
    {
        return new self($numbered, $statements, null, null, $account);
    }

    /**
     * @param  Closure(): iterable<int, array<string, string>>  $lines
     * @param  Closure(): Shaper  $shaper  واحدٌ جديدٌ لكلِّ قراءة: يذكر ما لقيه
     */
    public static function ofTable(Numbered $numbered, Closure $lines, Closure $shaper): self
    {
        return new self($numbered, null, $lines, $shaper, null);
    }

    /** @return list<Section> كشوفُه، ولا شيءَ لجدول */
    public function sections(): array
    {
        return $this->statements?->sections() ?? [];
    }

    /** @return list<Section> كشوفُ الحساب المختار، حيث في الملفّ حساباتٌ عدّة */
    public function chosen(): array
    {
        return array_values(array_filter($this->sections(), fn (Section $one): bool => $this->account === null || $one->digest === $this->account));
    }

    /**
     * @param  (Closure(array<string, string>, int): void)|null  $hears  كلُّ سطرٍ من جدولٍ كما هو
     * @return Generator<int, Found>
     */
    public function rows(?Closure $hears = null): Generator
    {
        if ($this->statements !== null) return $this->numbered->settle($this->statements->rows($this->account));

        $lines = $this->lines === null ? [] : ($hears === null ? ($this->lines)() : $this->heard(($this->lines)(), $hears));

        return $this->numbered->settle($this->shaper === null ? [] : ($this->shaper)()->rows($lines));
    }

    /** كلامٌ عن الملفّ ولم يبقَ من أرقام حساباته فيه إلا آخرُها */
    public function without(string $said): string
    {
        return $this->statements?->without($said) ?? $said;
    }

    /** كم حركةً وقفت في أكثرَ من كشفٍ في الملفّ، متى قيلت صفوفُه */
    public function repeated(): int
    {
        return $this->statements?->repeated() ?? 0;
    }

    /** @return array{rows: int, line: ?int} حركاتٌ أرقامُها لغيرها ممّا دخل قبله، متى قيلت الصفوف */
    public function numberedAgain(): array
    {
        return $this->numbered->again();
    }

    /** @return array{rows: int, line: ?int} حركاتٌ برقم أخرى ومبلغِها في يومٍ قريب، متى قيلت الصفوف */
    public function numberedNear(): array
    {
        return $this->numbered->near();
    }

    /** @return array<string, int> أسطرٌ عاد رصيدُها إلى ما كان فلا يُعرف أيُّ القائمات هي، بيومها، متى قيلت الصفوف */
    public function unsure(): array
    {
        return $this->numbered->unsure();
    }

    /** @return array{rows: int, line: ?int} حركاتٌ هي بالرقم والمبلغ واليوم ما دخل قبلها، ويقول الرصيدُ غيرَ ذلك، متى قيلت الصفوف */
    public function numberedApart(): array
    {
        return $this->numbered->apart();
    }

    /**
     * @param  iterable<int, array<string, string>>  $lines
     * @param  Closure(array<string, string>, int): void  $hears
     * @return Generator<int, array<string, string>>
     */
    private function heard(iterable $lines, Closure $hears): Generator
    {
        foreach ($lines as $line => $cells) {
            $hears($cells, $line);

            yield $line => $cells;
        }
    }
}
