<?php

namespace App\Support\Connect\Files\Written;

/**
 * يسمع كلَّ يومٍ وكلَّ مبلغٍ في الجدول وهو يُنظر فيه، ويقول أالطريقةُ التي تُقرأ بها هي الوحيدة. الأسطرُ الأولى تحسم ما
 * يُقترح، وما يُظهره سطرٌ بعدها يُسمع أيضاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Written/Heard.php
 */
final class Heard
{
    /** خلايا تقول الشيءَ نفسَه تُسمع مرّةً ما دامت تُذكر */
    private const REMEMBERED = 20_000;

    private readonly WaysOf $days;

    private readonly WaysOf $amounts;

    /** @var array<string, true> */
    private array $met = [];

    /**
     * @param  list<string>  $ofDays  الأعمدةُ التي تُقرأ منها أيّام
     * @param  list<string>  $ofAmounts
     */
    public function __construct(private readonly array $ofDays, private readonly array $ofAmounts)
    {
        [$this->days, $this->amounts] = [WrittenDays::ways(), Amounts::ways()];
    }

    /** @param  array<string, string>  $cells */
    public function hear(array $cells): void
    {
        foreach ([[$this->ofDays, $this->days, 'd'], [$this->ofAmounts, $this->amounts, 'a']] as [$columns, $ways, $mark]) {
            foreach ($columns as $column) {
                $said = $cells[$column] ?? '';
                if ($said === '' || isset($this->met[$mark . $said])) continue;
                $ways->hear($said);
                if (count($this->met) < self::REMEMBERED) $this->met[$mark . $said] = true;
            }
        }
    }

    /** @return array{state: string, example: ?string, is_odd: bool} */
    public function days(?string $way): array
    {
        return $this->days->against($way);
    }

    /** @return array{state: string, example: ?string, is_odd: bool} */
    public function amounts(?string $way): array
    {
        return $this->amounts->against($way);
    }
}
