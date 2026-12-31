<?php

namespace App\Support\Ai\Verify\Checks;

/**
 * كلُّ رقمٍ فيه ورد فيما قُرئ له. ومرجعُ كلِّ قولٍ في مسودة الموظف الرقميّ يفحصه `Mind` في موضعه من النصّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Quality/Checks/{HasItsSources,WordsKeepToTheFigures}.php
 */
final class HasItsSources implements Check
{
    public function look(Made $made): ?array
    {
        $strange = $made->strange();
        if ($strange === []) return null;
        $some = CheckList::some($strange, 8);

        return ['tell' => 'في مسودتك أرقام لم ترد فيما قرأت: ' . $some . '. أعد كتابتها بما قرأته وحده.', 'note' => 'أرقام لم نجدها فيما قُرئ: ' . $some . '.'];
    }
}
