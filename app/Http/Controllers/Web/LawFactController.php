<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\LegalEntityFact;
use App\Models\User;
use App\Support\Law\Countries;
use App\Support\Law\EntityPage;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\Facts\FactKey;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\Facts\FactSource;
use Illuminate\Http\Request;

/** حقائقُ الكيان وحقائقُ الشركة: صفحةٌ واحدةٌ للكتابة، ولكلِّ فعلٍ نموذجُه. الكتابةُ كلُّها في `FactBook` */
class LawFactController extends Controller
{
    /** ما يُفعل بصفٍّ مكتوب ⇒ ما يعنيه */
    private const DOES = [
        'new' => ['اكتبها', 'إن لم تعرف يومَ بدايتها بدقّة فاكتب أوّلَ يومٍ تعرف أنها كانت صحيحةً فيه.'],
        'change' => ['تغيّرت', 'تنتهي الحاليةُ ليلةَ اليوم الذي تكتبه، وتبقى لمن يقرأ يوماً مضى.'],
        'correct' => ['كانت خطأً', 'تحلّ هذه محلَّها في كلِّ أيّامها. القديمةُ تبقى في السجل بسبب تصحيحها، ولا تُقرأ في يوم.'],
        'end' => ['انتهت', 'غادر المدير أو أُغلق الفرع، ولا شيءَ بعدها.'],
        'withdraw' => ['اسحبها', 'لم تكن صحيحةً قطّ. تخرج من كلِّ يومٍ مضى، ويعود ما كانت قد حلّت محلَّه.'],
        'verify' => ['تحقَّق منها', 'قابلتَها بمصدرها ووجدتَها كما كُتبت. يُكتب اسمُك بجانب اسم من كتبها.'],
    ];

    /** ملفُّ الشركة المؤرَّخ */
    public function company(Request $r, string $id)
    {
        [$u, $c] = $this->open($r, 'company', $id);
        $day = FactShape::isDay($d = hub_str($r->query('on'))) && $d < today()->toDateString() ? $d : today()->toDateString();

        return view('law.company', EntityPage::company($u, $c, $day) + ['log' => $r->boolean('log') ? EntityPage::log($u, $c, EntityScope::seesPrivateOf($u, $c)) : null]);
    }

    public function form(Request $r, string $of, string $id)
    {
        [$u, $x] = $this->open($r, $of, $id);
        abort_unless(EntityScope::writesOf($u, $x), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        $private = EntityScope::seesPrivateOf($u, $x);
        $row = ($fact = hub_str($r->query('fact'))) === '' ? null : FactBook::find($x, $fact, $private);
        $key = $row === null ? hub_str($r->query('key')) : $row->fact_key;
        abort_unless((FactKey::KEYS[$key]['of'] ?? null) === $of && ($private || ! FactKey::isPrivate($key)), 404);
        $does = match (true) {
            $row === null => ['new'],
            $row->withdrawn_at !== null => [],
            $row->provenance === LegalEntityFact::PROPOSED => ['new', 'withdraw'],
            // ما تلاه غيرُه لا يتغيّر ولا ينتهي مرّةً أخرى، وقد يكون مكتوباً خطأً
            $row->superseded_by_id !== null => ['correct', 'verify', 'withdraw'],
            default => array_values(array_diff(['change', 'correct', 'end', 'verify', 'withdraw'], in_array($key, FactKey::NONE, true) ? ['change'] : [])),
        };
        abort_if($does === [], 404);
        $do = in_array($d = hub_str($r->query('do')), $does, true) ? $d : $does[0];
        $writes = in_array($do, ['new', 'change', 'correct'], true);

        return view('law.fact', ['x' => $x, 'of' => $of, 'do' => $do, 'does' => array_intersect_key(self::DOES, array_flip($does)), 'key' => $key, 'kind' => FactKey::KEYS[$key], 'row' => $row, 'said' => $row?->said() ?? $this->start($x, $key, $r),
            'src' => $row === null ? null : FactSource::said($u, [$row])[(string) $row->id], 'by' => $row === null ? null : EntityPage::people([$row->created_by])[$row->created_by] ?? null, 'why' => $do === 'verify' && $row !== null ? FactBook::unverifiable($u, $row) : null,
            'name' => $x instanceof LegalEntity ? EntityScope::name($u, $x) : (EntityPage::companyNames($u, collect([(string) $x->id]))[(string) $x->id] ?? 'الشركة'),
            'sources' => $writes ? FactSource::options($u, $x) : [], 'countries' => $writes ? Countries::NAMES : [], 'entities' => $writes && $key === 'shareholder' ? $this->others($u, $x) : []]);
    }

    public function save(Request $r, string $of, string $id)
    {
        [$u, $x] = $this->open($r, $of, $id);
        $s = fn (string $f) => hub_str($r->input($f));
        $do = $s('do');
        $said = ['from' => $s('from'), 'to' => $s('to'), 'source' => $s('source'), 'note' => $s('note')];
        $value = (array) $r->input('value', []);
        [$f, $ok] = match ($do) {
            // مقترحُ الذكاء يُكتب من صفِّه، فيُطوى الاقتراحُ به
            'new' => [FactBook::record($u, $x, $s('key'), $value, $said, $s('fact') ?: null), 'كُتبت الحقيقة'],
            'change' => [FactBook::record($u, $x, $s('key'), $value, $said, $s('fact')), 'كُتب التغيير، وانتهت التي قبلها ليلةَ بدايته'],
            'correct' => [FactBook::record($u, $x, $s('key'), $value, $said, $s('fact'), true, $s('reason')), 'صُحِّحت، والقديمةُ باقيةٌ في السجل'],
            'end' => [FactBook::end($u, $x, $s('fact'), $s('last_day'), $s('note') ?: null), 'انتهت في يومها'],
            'withdraw' => [FactBook::withdraw($u, $x, $s('fact'), $s('reason')), 'سُحبت، وبقي سببُها في السجل'],
            'verify' => [FactBook::verify($u, $x, $s('fact')), 'تُحقِّق منها'],
            default => abort(422),
        };

        return redirect()->to(route($of === 'entity' ? 'law.entity' : 'law.company', $x->getKey()) . '#' . $f->subject())->with('ok', $ok);
    }

    /** ما يُملأ من نفسه: عملةُ الكيان لرأس ماله، ودولتُه لعنوانه، وما جاء في الرابط @return array<string, string> */
    private function start(LegalEntity|Company $x, string $key, Request $r): array
    {
        $out = [];
        if ($x instanceof LegalEntity && isset(FactKey::KEYS[$key]['fields']['currency'])) $out['currency'] = (string) $x->currency;
        if ($x instanceof LegalEntity && in_array($key, ['registered_address', 'branch', 'bank_account'], true)) $out['country'] = $x->country;
        if (in_array($key, FactKey::NONE, true)) $out['what'] = hub_str($r->query('what'));

        return array_filter($out);
    }

    /** @return array<string, string> كياناتٌ عندنا قد تكون هي المالك */
    private function others(User $u, LegalEntity|Company $x): array
    {
        return EntityScope::query($u)->whereKeyNot($x->getKey())->orderBy('created_at')->orderBy('id')->get()->mapWithKeys(fn (LegalEntity $e) => [(string) $e->id => EntityScope::name($u, $e)])->sort()->all();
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
