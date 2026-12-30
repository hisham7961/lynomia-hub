<?php

namespace App\Support\Insights\Strategy;

use App\Models\Strategy\PlanPart;
use App\Models\Strategy\PlanVersion;

/** بصمةُ النسخة بكلِّ ما فيها: يحملها نموذجُ الاعتماد، فيُرفض اعتمادُ ما لم يُعرض على صاحبه */
final class PlanPrint
{
    /** أجزاءُ النسخة كما حُمِّلت للعرض، فالبصمةُ بصمةُ ما عُرض لا ما كُتب بعد فتح الصفحة */
    public static function of(PlanVersion $v): string
    {
        $out = [array_diff_key($v->getAttributes(), array_flip(['state', 'writers', 'submitted_by', 'submitted_at', 'decided_by', 'decided_at', 'decided_note', 'created_at', 'updated_at'])), $v->plan->name];
        foreach (array_keys(PlanDesk::PARTS) as $part) {
            $v->loadMissing($part);
            foreach ($v->getRelation($part) as $row) {
                /** @var PlanPart $row */
                $out[] = array_diff_key($row->getAttributes(), ['id' => 1, 'created_at' => 1, 'updated_at' => 1]);
            }
        }

        return hash('sha256', self::json($out));
    }

    /** نصٌّ واحد للقيمة نفسِها: MySQL يعيد ترتيبَ مفاتيح الكائن في عمود JSON */
    public static function json(mixed $x): string
    {
        $sort = function (mixed $x) use (&$sort) {
            if (! is_array($x)) return $x;
            if (! array_is_list($x)) ksort($x);

            return array_map($sort, $x);
        };

        return json_encode($sort($x), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
