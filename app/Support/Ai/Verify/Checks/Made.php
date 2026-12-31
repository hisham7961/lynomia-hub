<?php

namespace App\Support\Ai\Verify\Checks;

use App\Support\Ai\Verify\AnswerFigures;
use App\Support\Ai\Verify\FigureCheck;
use App\Support\Ai\Verify\WordsThatGive;
use App\Support\Ai\Workforce\OfficeKnowledge;

/** نصٌّ كتبه نموذجٌ ومعه ما قُرئ له وما لم يُقرأ */
final class Made
{
    private ?AnswerFigures $figures = null;

    /**
     * @param  list<array<string, mixed>>  $readings  بشكل `AskContext::readings()`
     * @param  list<string>  $gaps  ما لم يُقرأ أو قُرئ بعضُه، كما يُقال للناس
     * @param  bool  $cites  أيذكر مصادرَه بـ`[#رقم]`؟
     */
    public function __construct(public readonly string $text, public readonly array $readings, public readonly array $gaps = [], public readonly bool $cites = true) {}

    /** ما أُعطيه النموذجُ بياناتٍ لا نتيجةَ أداة: كلُّ قائمةٍ فيه تُعدّ وتُجمع كصفوف قراءةٍ مكتملة @param array<array-key, mixed> $payload @param list<string> $gaps */
    public static function from(string $text, array $payload, array $gaps = []): self
    {
        $readings = [];
        $read = function (array $part) use (&$read, &$readings): void {
            $list = array_is_list($part);
            $rows = $list ? array_map(fn ($v) => is_array($v) ? $v : ['value' => $v], $part) : [$part];
            $readings[] = ['tool' => 'hub_list', 'module' => null, 'complete' => $list, 'count' => null, 'rows' => array_map(fn (array $r) => array_filter($r, 'is_scalar'), $rows)];
            foreach ($rows as $row) foreach ($row as $v) if (is_array($v)) $read($v);
        };
        $read($payload);

        return new self($text, $readings, $gaps, false);
    }

    /** أرقامٌ في النصّ لا مقيسَ لها @return list<string> */
    public function strange(): array
    {
        return $this->strangeIn($this->text);
    }

    /** @return list<string> */
    public function strangeIn(string $text): array
    {
        // «قُرئ أول 30 من 120»: من ذكر النقصَ بأرقامه أصاب
        $gaps = array_map(fn (string $n) => ['value' => $n], FigureCheck::numbersIn(implode(' · ', $this->gaps)));
        $this->figures ??= new AnswerFigures([...$this->readings, ['tool' => '', 'complete' => true, 'rows' => [], 'measured' => $gaps]]);

        return $this->figures->unsupported($text);
    }

    /**
     * ما قُرئ صفّاً صفّاً ليُسأل أوقع فيه فعل، بلا خاناته الفارغة والصفريّة: «أُغلقت في: فارغ» ليست إغلاقاً.
     * وسياسةٌ معتمدةٌ تقول كيف يُعمل لا ما وقع، وأمرٌ مدسوسٌ في نصٍّ مقروءٍ ليس خبراً.
     *
     * @return list<string>
     */
    public function rows(): array
    {
        $out = [];
        foreach ($this->readings as $r) {
            if (($r['tool'] ?? null) === OfficeKnowledge::SKILL) continue;
            $measured = array_filter((array) ($r['measured'] ?? []), fn ($m) => is_array($m) && (float) ($m['value'] ?? 0) !== 0.0);
            foreach ([...(array) ($r['rows'] ?? []), ...$measured, ['note' => $r['note'] ?? null]] as $row) {
                $row = (array) $row;
                array_walk_recursive($row, function (&$v) { if (is_string($v)) $v = WordsThatGive::without($v); });
                $out[] = (string) preg_replace(['/"[^"]*":(?:null|false|0|"0?(?:\.0+)?"|\[\]|\{\})(?=[,}])/u', '/(?<=[a-z])(?=[A-Z][a-z]*":)/'], ['', '_'],
                    (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }

        return $out;
    }
}
