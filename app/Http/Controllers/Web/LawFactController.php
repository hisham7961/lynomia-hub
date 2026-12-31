<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Law\EntityPage;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactForm;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\LawActions;
use Illuminate\Http\Request;

/** حقائقُ الكيان وحقائقُ الشركة: صفحةٌ واحدةٌ للكتابة، ولكلِّ فعلٍ نموذجُه. الصفحةُ من `FactForm`، والكتابةُ كلُّها في `FactBook` */
class LawFactController extends Controller
{
    /** ملفُّ الشركة المؤرَّخ */
    public function company(Request $r, string $id)
    {
        [$u, $c] = $this->open($r, 'company', $id);

        return view('law.company', EntityPage::company($u, $c, FactShape::day(hub_str($r->query('on')))) + ['log' => $r->boolean('log') ? EntityPage::log($u, $c, EntityScope::seesPrivateOf($u, $c)) : null]);
    }

    public function form(Request $r, string $of, string $id)
    {
        [$u, $x] = $this->open($r, $of, $id);

        return view('law.fact', FactForm::of($u, $x, fn (string $f) => hub_str($r->query($f))));
    }

    public function save(Request $r, string $of, string $id)
    {
        [$u, $x] = $this->open($r, $of, $id);
        [$f, $said] = LawActions::onFact($u, $x, hub_str($r->input('do')), $r->all());

        return redirect()->to(route($of === 'entity' ? 'law.entity' : 'law.company', $x->getKey()) . '#' . $f->subject())->with('ok', $said);
    }

    /** @return array{0: User, 1: LegalEntity|Company} */
    private function open(Request $r, string $of, string $id): array
    {
        /** @var User $u */
        $u = $r->user();
        abort_unless(EntityScope::isOn(), 404);
        $no = EntityScope::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return [$u, $of === 'entity' ? EntityScope::find($u, $id) : EntityScope::company($u, $id)];
    }
}
