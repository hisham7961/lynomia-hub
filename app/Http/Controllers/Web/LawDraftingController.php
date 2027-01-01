<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\User;
use App\Support\Ai\Research\Law\ChangeExplainer;
use App\Support\Ai\Research\Law\ClauseWriter;
use App\Support\Ai\Research\Law\LawDrafting;
use App\Support\Ai\Research\Law\RuleDrafter;
use App\Support\Law\Rules\RuleScope;
use Illuminate\Http\Request;

/** المساعدةُ في الصياغة: مسوداتٌ وأوصافٌ يقرؤها إنسان. البابُ والتحقّقُ في `App\Support\Ai\Research\Law` */
class LawDraftingController extends Controller
{
    public function show(Request $r)
    {
        $this->writer($r);
        $s = ($id = hub_str($r->query('source'))) === '' ? null : LawSource::with('pack')->findOr($id, fn () => abort(404));

        return $this->page(['source' => $s]);
    }

    public function act(Request $r)
    {
        $u = $this->writer($r);
        $in = fn (string $f): string => hub_str($r->input($f));
        switch ($in('do')) {
            case 'rules':
                $s = LawSource::findOr($in('source'), fn () => abort(404));
                $res = RuleDrafter::draft($u, $s, $in('about'), max(0, (int) $in('part')));

                return $res['ok'] ? redirect()->route(...(count($res['made']) === 1 ? ['law.rules.version', $res['made'][0]] : ['law.rules.pack', $s->pack_id]))->with('ok', $res['message'])
                    : redirect()->route('law.rules.drafting', ['source' => $s->id])->withInput()->withErrors(['about' => $res['message']]);
            case 'change':
                $c = LawSourceChange::findOr($in('change'), fn () => abort(404));

                return $this->page(['change' => $c, 'said' => ChangeExplainer::explain($u, $c), 'source' => LawSource::with('pack')->findOrFail($c->source_id)]);
            case 'clause': return $this->page(['clause' => ClauseWriter::word($u, $in('contract'), $in('heading'), $in('says')), 'typed' => ['contract' => $in('contract'), 'heading' => $in('heading'), 'says' => $in('says')]]);
            default: abort(422, 'لا فعلَ بهذا الاسم هنا');
        }
    }

    /** @param array<string, mixed> $with */
    private function page(array $with)
    {
        $s = $with['source'] ?? null;

        return view('law.rules.drafting', $with + ['source' => null, 'change' => null, 'said' => null, 'clause' => null, 'typed' => [], 'text' => $s instanceof LawSource ? RuleDrafter::text($s) : null]);
    }

    private function writer(Request $r): User
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(RuleScope::isOn(), 404);
        abort_if(($no = LawDrafting::denied($u)) !== null, 403, (string) $no);

        return $u;
    }
}
