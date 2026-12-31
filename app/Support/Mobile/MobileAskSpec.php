<?php

namespace App\Support\Mobile;

use App\Support\Ai\Ask\AskBlocks;
use App\Support\Ai\Ask\AskFailures;

/** وصفُ ما يعرضه الخادمُ مع جواب «اسأل» في عقد الجوال (C-021) */
final class MobileAskSpec
{
    /** لماذا لم يُجب. والقيمُ من الخادم نفسِه: ما يُضاف يظهر هنا @return array<string, mixed> */
    public static function failure(): array
    {
        return ['type' => 'string', 'nullable' => true, 'enum' => [...AskFailures::CODES, null],
            'description' => 'فارغٌ حين أُجيب. و`message` نصُّه للقارئ. وقيمةٌ لا يعرفها العميلُ تُعرض برسالتها'];
    }

    /** @return array<string, mixed> */
    public static function block(): array
    {
        $s = ['type' => 'string'];
        $n = ['type' => 'string', 'nullable' => true];

        return ['type' => 'object', 'required' => ['kind', 'source', 'title', 'module', 'note'], 'properties' => [
            'kind' => $s + ['enum' => AskBlocks::KINDS, 'description' => '`figure` رقمٌ واحد، و`table` صفوفٌ بأعمدتها'],
            'source' => ['type' => 'integer', 'description' => 'رقمُ مصدره في `sources`'],
            'title' => $s, 'module' => $s,
            'value' => $n + ['description' => 'في `figure` وحدَه: العددُ من عدّ الخادم، نصّاً'],
            'note' => $s + ['description' => 'ما الذي عُدّ أو عُرض، وبأيّ ترشيح. يُعرض تحته'],
            'columns' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => $s, 'label' => $s, 'type' => $s,
                'money' => ['type' => 'boolean', 'description' => 'خليّتُه نصٌّ يُعرض كما هو: مبلغٌ تليه عملةُ صفِّه، أو أنّها غيرُ معروفة. لا يُحلَّل رقماً ولا يُجمع']]], 'description' => 'في `table` وحدَه'],
            'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => $s + ['description' => 'السجلُّ يُفتح بـ`module` وهذا المعرّف'],
                'cells' => ['type' => 'array', 'items' => $n, 'description' => 'بترتيب `columns`. و`null` = لا قيمة، لا صفر']]]],
        ]];
    }
}
