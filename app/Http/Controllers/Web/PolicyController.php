<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Platform\Modules\FieldMask;

/**
 * مركز السياسات والإقرارات: **من قرأ ومن لم يقرأ** بالأسماء لا بالعدد.
 * كانت السياسة نصّاً يُحفظ ثم يُنسى — لا إبلاغ ولا إقرار ولا أثر لتحديث نسخة.
 */
class PolicyController extends Controller
{
    public function index()
    {
        abort_unless(hub_can(auth()->user(), 'policies', 'v'), 403, 'لا تملك عرض السياسات');

        // من أقرّ ومن لم يقرّ من سجلّ الإقرارات، والنسخةُ والتواريخُ من السياسة: كلٌّ بحقول القارئ
        $me = (string) auth()->user()->name;
        $noAcks = FieldMask::hidden('policyacks', ['policyId', 'status', 'ver']);
        $duty = [];   // وحدةٌ حُجب عنه «يلزمه إقرار» فيها: يرى ما ينتظر إقرارَه هو وحدَه
        foreach (hub_ack_modules() as $mk => $spec) {
            if (in_array($spec['col'], FieldMask::columns($mk), true)) $duty[$mk] = $spec['label'];
        }
        $board = [];
        foreach (hub_ack_board() as $b) {
            $b['mine'] = collect($b['state']['pendingRows'])->contains('user', $me);
            if (isset($duty[$b['module']]) && ! $b['mine']) continue;
            FieldMask::rows($b['module'], $b['row']);
            $board[] = $b;
        }
        // والترتيبُ بنسبة الإقرار قولٌ عنها
        if ($noAcks) usort($board, fn ($a, $b) => (string) $a['row']->id <=> (string) $b['row']->id);

        return view('policies.index', ['board' => $board, 'noAcks' => $noAcks, 'duty' => $duty,
            'noNames' => FieldMask::hidden('policyacks', 'userId'), 'noAt' => FieldMask::hidden('policyacks', 'ackAt')]);
    }

    /** إعلان السجل على من يعنيهم — إشعارٌ وإقرارٌ معلّق لكل مُخاطَب */
    public function announce(string $module, string $id)
    {
        abort_unless(isset(hub_ack_modules()[$module]), 404);
        abort_unless(hub_can(auth()->user(), $module, 'e'), 403);
        // السجل بالنطاق أولاً: خارجُه 404 صريحة لا «أُبلغ 0 مستخدماً» الموهمة
        $class = '\\App\\Models\\' . hub_mod($module)['model'];
        hub_scope($class::query(), $module)->findOrFail($id);

        $n = hub_ack_announce($module, $id);
        hub_audit('إعلان للإقرار', $module, $id, $n . ' مخاطَباً');

        return back()->with('ok', "أُبلغ {$n} مستخدماً، وفُتح لكلٍّ إقرارٌ معلّق باسمه");
    }

    /** إقرار المستخدم الحالي — بدليله: وقتٌ وعنوانٌ وجهاز */
    public function ack(string $module, string $id)
    {
        abort_unless(isset(hub_ack_modules()[$module]), 404);
        abort_unless(hub_can(auth()->user(), $module, 'v'), 403);

        $ack = hub_ack_do($module, $id);
        abort_unless($ack, 404, 'السجل غير موجود');

        return back()->with('ok', 'سُجّل إقرارك بالنسخة ' . $ack->ver . ' — ووقتُه وجهازك محفوظان دليلاً');
    }
}
