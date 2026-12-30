<?php

namespace App\Support\Documents\Sealing;

use App\Models\User;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** لا يُفتح بأيِّ مفتاحٍ على هذا الخادم، أو ليس الملفَّ الذي خُتم */
final class SealBroken extends RuntimeException
{
    public const SAYS = 'تعذّر فتح الملف: خُتم بمفتاح ليس على هذا الخادم، أو تغيّر على القرص. أبلغ مسؤول النظام.';

    /** لعميلٍ أو لمن فتح رابطَ مشاركة */
    public const SAYS_OUTSIDE = 'تعذّر فتح هذا الملف. أبلغ من أرسله إليك.';

    /** لمن فتحه: ما حدث، لا «خللٌ داخليّ». والعطلُ نفسُه في مركز الأخطاء كأيِّ عطل */
    public function render(Request $r): Response
    {
        // خرج أوّلُ الملفّ ثم تغيّر على القرص وهو يُرسل: ينقطع، ولا تُكتب صفحةٌ في ذيله
        if (PHP_SAPI !== 'cli' && headers_sent()) return new Response('', 423);
        $u = $r->user();
        $e = new HttpException(423, $u instanceof User && ! $u->isClientAccount() ? self::SAYS : self::SAYS_OUTSIDE, $this);

        return Api::render($e, $r) ?? response()->view('errors.423', ['exception' => $e], 423);
    }
}
