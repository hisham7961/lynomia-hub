<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Document;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use Illuminate\Http\Request;

/** السريةُ المهنية على وثيقةٍ أو مرفقٍ من صفحة سجلِّه: وضعُها ورفعُها. والمنطقُ في `App\Support\Documents\Privilege` */
class LawPaperController extends Controller
{
    public function act(Request $r, string $of, string $id)
    {
        /** @var User $u */
        $u = $r->user();
        // بلا إذنها لا بابَ هنا، ولا يُقال إن كانت الورقةُ سرية
        abort_unless(DocumentPolicy::opensPrivileged($u), 403, 'السريةُ المهنية لحامل إذنها');
        $paper = self::paper($u, $of, $id);
        [$module, $record] = $paper instanceof Document ? [Document::MODULE, (string) $paper->id] : [(string) $paper->module, (string) $paper->record_id];
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['mark', 'lift'], true), 422);
        $back = fn (bool $full = true): string => route('m.show', [$module, $record], $full) . ($paper instanceof Document ? '#privilege' : '#attachments');

        if ($do === 'mark') {
            Privilege::mark($u, $paper, hub_str($r->input('reason')), hub_str($r->input('case')) ?: null);

            return redirect()->to($back())->with('ok', 'صارت الورقةُ سريةً مهنياً، فلا يعرف بها إلا حاملُ إذنها');
        }
        abort_unless(Privilege::mayLift($u, $module, $record), 403, 'رفعُ السرية المهنية لحامل إذنها على ما يعدّله');
        if ($stop = hub_require_stepup($back(false))) return $stop;
        Privilege::lift($u, $paper, hub_str($r->input('reason')));

        return redirect()->to($back())->with('ok', 'رُفعت السريةُ المهنية، فيرى الورقةَ كلُّ من يرى سجلَّها');
    }

    private static function paper(User $u, string $of, string $id): Document|Attachment
    {
        if ($of === 'document') {
            abort_unless(hub_can($u, Document::MODULE, 'v'), 403, 'لا تملك صلاحية على هذه الوحدة');

            return hub_scope(Document::where('id', $id), Document::MODULE, $u)->firstOrFail();
        }
        $a = DocumentPolicy::find($id);
        abort_unless(DocumentPolicy::listable($u, $a), 404);

        return $a;
    }
}
