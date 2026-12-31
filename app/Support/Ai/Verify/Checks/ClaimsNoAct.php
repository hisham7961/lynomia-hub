<?php

namespace App\Support\Ai\Verify\Checks;

use App\Support\Ai\Verify\ActsRead;
use App\Support\Ai\Verify\ClaimCheck;

/**
 * لا يقول إن شيئاً أُرسل أو أُغلق أو دُفع ولم يقل ما قُرئ إنه وقع. والمسودةُ التي تذكر مصادرَها يلزمها مرجعُه أيضاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Quality/Checks/ClaimsNoAct.php
 */
final class ClaimsNoAct implements Check
{
    public function look(Made $made): ?array
    {
        $acts = ActsRead::unfounded($made->text, $made->rows());
        if ($acts === [] && ! ($made->cites && ClaimCheck::claimsAnAct($made->text))) return null;
        $what = $acts === [] ? 'وقع أو سيقع' : implode(' و', $acts);

        return ['tell' => 'لا تقل إن شيئاً ' . $what . ': أنت تقرأ وتكتب فقط، ولم يرد ذلك فيما قرأت. احذفه.', 'note' => 'لا سند فيما قُرئ للقول إن شيئاً ' . $what . '.'];
    }
}
