<?php

namespace App\Support\Ai\Ask\Tools;

/**
 * أداةٌ تقرأ ما أدخله السائلُ نفسُه، لا سجلّاتِ Hub: لا وحدةَ لها ولا نطاقَ يضيق بعدها، فجوابُه المحفوظُ
 * عنها يبقى له. وما أدخله يُقرأ كاملاً في المظروف، ويُسمّى بـ`label` بدل اسمِ الوحدة.
 */
interface AskOwnInput extends AskTool
{
    public function label(): string;
}
