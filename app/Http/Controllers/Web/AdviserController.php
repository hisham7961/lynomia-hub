<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AdviserQuestion;
use App\Models\User;
use App\Support\Law\Advisers\AdviserRoom;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** ما يفتحه المستشارُ من خارج المنشأة، وهو كلُّ ما يفتحه. البابُ `PortalGuard`، والقراءةُ كلُّها من `AdviserRoom` */
class AdviserController extends Controller
{
    public function home(Request $r)
    {
        return view('adviser.home', AdviserRoom::home($this->who($r)));
    }

    public function show(Request $r, string $id)
    {
        $e = AdviserRoom::engagement($this->who($r), $id);
        $all = $e->questions()->get()->whereNull('withdrawn_at');

        return view('adviser.show', ['e' => $e, 'company' => (string) $e->company?->name_ar, 'papers' => AdviserRoom::papers($e),
            'questions' => $all->filter(fn (AdviserQuestion $q) => $q->kind === 'question')->values(), 'opinions' => $all->filter(fn (AdviserQuestion $q) => $q->kind === 'opinion')->values()]);
    }

    public function read(Request $r, string $id, string $share)
    {
        return $this->give(AdviserRoom::open($this->who($r), $id, $share, AdviserRoom::READ), HeaderUtils::DISPOSITION_INLINE);
    }

    public function download(Request $r, string $id, string $share)
    {
        return $this->give(AdviserRoom::open($this->who($r), $id, $share, AdviserRoom::DOWNLOAD), HeaderUtils::DISPOSITION_ATTACHMENT);
    }

    public function answer(Request $r, string $id, string $question)
    {
        AdviserRoom::answer($this->who($r), $id, $question, hub_str($r->input('answer')));

        return redirect()->route('adviser.show', $id)->with('ok', 'وصل جوابُك.');
    }

    public function opinion(Request $r, string $id)
    {
        $u = $this->who($r);
        AdviserRoom::engagement($u, $id);
        $r->validate(['file' => ['required', 'file', 'max:' . hub_upload_cap()['kb']], 'note' => ['nullable', 'string', 'max:4000']], [], ['file' => 'الملف', 'note' => 'الملاحظة']);
        AdviserRoom::opine($u, $id, $r->file('file'), hub_str($r->input('note')));

        return redirect()->route('adviser.show', $id)->with('ok', 'وصل رأيُك.');
    }

    private function who(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless($u->isAdviser(), 404);

        return $u;
    }

    /** @param array{bytes: string, mime: string, name: string} $f */
    private function give(array $f, string $as)
    {
        $plain = preg_replace('/[^\x20-\x7e]|[%\/\\\\"]/', '_', $f['name']);

        return response($f['bytes'], 200, ['Content-Type' => $as === HeaderUtils::DISPOSITION_INLINE ? $f['mime'] : 'application/octet-stream', 'Content-Disposition' => HeaderUtils::makeDisposition($as, strtr($f['name'], ['/' => '-', '\\' => '-']), (string) $plain),
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex', 'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; object-src 'self'"]);
    }
}
