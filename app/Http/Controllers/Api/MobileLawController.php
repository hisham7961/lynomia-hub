<?php

namespace App\Http\Controllers\Api;

use App\Models\Company;
use App\Models\GovernanceAct;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Documents\Privilege;
use App\Support\Law\EntityForm;
use App\Support\Law\EntityPage;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactForm;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\LawActions;
use App\Support\Law\Rules\RuleScope;
use App\Support\Mobile\LawShape;
use App\Support\Mobile\RuleShape;
use App\Support\Platform\Modules\ModuleGate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * الملفُّ القانونيُّ على الجوال: الكيانُ وحقائقُه ومن يصل إليه، وكلفةُ القضية، واعتمادُ المحضر، والمراسلةُ، وسريةُ الورقة. القراءةُ من صفحات
 * الويب نفسِها (`LawShape`)، والفعلُ من `LawActions`. والقضيةُ والمحضرُ والمراسلةُ نفسُها وحداتُ سجلٍّ تُكتب من نماذج الوحدات.
 *
 * وجوابُ الكتابة قولُها وحدَه: تُعاد القراءةُ بعدها، فلا يبقى في جوابٍ محفوظٍ للإعادة ما سُحب حقُّ قراءته.
 */
class MobileLawController extends MobileWorkflowController
{
    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{law: bool} */
    public static function access(User $u): array
    {
        return ['law' => EntityScope::denied($u) === null || self::readsDates($u), 'law_rules' => RuleScope::judgesAny($u), 'law_changes' => RuleScope::reads($u)];
    }

    /** من يقرأ القضايا أو المراسلاتِ في شركةٍ مفعَّلة يرى مواعيدَها، ولو لم يقرأ الملفَّ نفسَه */
    private static function readsDates(User $u): bool
    {
        foreach ([LegalCase::MODULE, LegalLetter::MODULE] as $m) if (hub_can($u, $m, 'v') && ModuleGate::isOn($u, $m)) return true;

        return false;
    }

    // ── الكيانات ──

    /** `GET ops/law` */
    public function overview(Request $r): Response
    {
        $u = $this->member($r);
        abort_unless(self::access($u)['law'], 403, EntityScope::denied($u) ?? '');

        return $this->ok(LawShape::index($u));
    }

    /** `GET ops/law/entities/{id}?on=` */
    public function entity(Request $r, string $id): Response
    {
        [$u, $e] = $this->opened($r, $id);

        return $this->ok(LawShape::entity($u, $e, FactShape::day(hub_str($r->query('on')))));
    }

    /** `GET ops/law/entities/new?company=` */
    public function fresh(Request $r): Response
    {
        return $this->ok(LawShape::form(EntityForm::fresh($this->reader($r), hub_str($r->query('company')))));
    }

    /** `GET ops/law/entities/{id}/edit` */
    public function identity(Request $r, string $id): Response
    {
        return $this->ok(LawShape::form(EntityForm::of(...$this->opened($r, $id))));
    }

    /** `POST ops/law/entities` */
    public function start(Request $r): Response
    {
        $u = $this->reader($r);

        return $this->idempotent($r, function () use ($r, $u): Response {
            [$e, $said] = LawActions::start($u, $r->all());

            return $this->ok(['said' => $said, 'id' => (string) $e->id], 201);
        });
    }

    /** `POST ops/law/entities/{id}` — `do`: save · propose · verify · unlink · give · take · discard */
    public function act(Request $r, string $id): Response
    {
        $u = $this->reader($r);

        // الكيانُ يُطلب داخلَ الإعادة: حذفُ مسودةٍ أو إنهاءُ ربطٍ أُعيد طلبُه لا يُجاب «غير موجود»
        return $this->idempotent($r, function () use ($r, $u, $id): Response {
            $e = EntityScope::find($u, $id);
            $do = hub_str($r->input('do'));
            $said = LawActions::onEntity($u, $e, $do, $r->all());

            return $this->ok(['said' => $said, 'id' => $id, 'gone' => ! EntityScope::reaches($u, $id)]);
        });
    }

    /** `GET ops/law/entities/{id}/access` */
    public function accessTo(Request $r, string $id): Response
    {
        [$u, $e] = $this->opened($r, $id);
        abort_unless(EntityScope::mayGrant($u, $e), 403, 'منحُ الوصول وسحبُه لحامل إذنه');

        return $this->ok(LawShape::access($u, $e));
    }

    /** `GET ops/law/companies/{id}?on=` — من صفحة الشركة */
    public function company(Request $r, string $id): Response
    {
        $u = $this->member($r);
        // من لا يفتح صفحةَ الشركة لا يرى لوحَها
        $p = EntityPage::companyNames($u, collect([$id])) === [] ? null : EntityPage::panel($u, $id);
        abort_if($p === null, 404, EntityScope::GONE);

        return $this->ok(LawShape::company($u, $p, FactShape::day(hub_str($r->query('on')))));
    }

    // ── القواعد ──

    /** `GET ops/law/entities/{id}/rules?on=` */
    public function verdicts(Request $r, string $id): Response
    {
        abort_unless(RuleScope::isOn(), 404, 'غير موجود');
        [$u, $e] = $this->opened($r, $id);
        abort_unless(RuleScope::judges($u, $e), 403, 'القواعدُ غيرُ مفعَّلةٍ لشركاتك من هذا الكيان');

        return $this->ok(RuleShape::verdicts($u, $e, FactShape::day(hub_str($r->query('on')))));
    }

    /** `GET ops/law/changes` */
    public function changes(Request $r): Response
    {
        abort_unless(RuleScope::isOn(), 404, 'غير موجود');
        $no = RuleScope::denied($this->member($r));
        abort_if($no !== null, 403, (string) $no);

        return $this->ok(RuleShape::changes());
    }

    // ── الحقائق ──

    /** `GET ops/law/{of}/{id}/log` */
    public function log(Request $r, string $of, string $id): Response
    {
        [$u, $x] = $this->file($r, $of, $id);

        return $this->ok(['items' => LawShape::log(EntityPage::log($u, $x, EntityScope::seesPrivateOf($u, $x)))]);
    }

    /** `GET ops/law/{of}/{id}/fact?key=&fact=&do=&what=&source=` */
    public function factForm(Request $r, string $of, string $id): Response
    {
        [$u, $x] = $this->file($r, $of, $id);

        return $this->ok(LawShape::factForm(FactForm::of($u, $x, fn (string $f) => hub_str($r->query($f)))));
    }

    /** `POST ops/law/{of}/{id}/fact` */
    public function fact(Request $r, string $of, string $id): Response
    {
        [$u, $x] = $this->file($r, $of, $id);

        return $this->idempotent($r, function () use ($r, $u, $x): Response {
            [$f, $said] = LawActions::onFact($u, $x, hub_str($r->input('do')), $r->all());

            return $this->ok(['said' => $said, 'id' => (string) $f->id]);
        });
    }

    // ── القضية والمحضر والمراسلة والورقة ──

    /** `GET ops/law/cases/{id}` */
    public function lawsuit(Request $r, string $id): Response
    {
        [$u, $c] = $this->row($r, LegalCase::class, $id);

        return $this->ok(LawShape::lawsuit($u, $c));
    }

    /** `POST ops/law/cases/{id}/cost` — `do`: add · remove */
    public function cost(Request $r, string $id): Response
    {
        [$u, $c] = $this->row($r, LegalCase::class, $id);

        return $this->idempotent($r, fn (): Response => $this->ok(['said' => LawActions::onCase($u, $c, hub_str($r->input('do')), $r->all()), 'id' => $id]));
    }

    /** `GET ops/law/acts/{id}` */
    public function minute(Request $r, string $id): Response
    {
        [$u, $a] = $this->row($r, GovernanceAct::class, $id);

        return $this->ok(LawShape::minute($u, $a));
    }

    /** `POST ops/law/acts/{id}` — `do`: ask · cancel · approve · reject · pay · unpay · whose */
    public function decide(Request $r, string $id): Response
    {
        [$u, $a] = $this->row($r, GovernanceAct::class, $id);

        return $this->idempotent($r, function () use ($r, $u, $a, $id): Response {
            $do = hub_str($r->input('do'));

            return $this->ok(['said' => LawActions::onAct($u, $a, $do, $r->all()), 'id' => $id]);
        });
    }

    /** `GET ops/law/letters/{id}` */
    public function letter(Request $r, string $id): Response
    {
        [$u, $l] = $this->row($r, LegalLetter::class, $id);

        return $this->ok(LawShape::letter($u, $l, hub_str($r->query('paper'))));
    }

    /** `GET ops/law/papers/{of}/{id}` — لحامل إذنها وحدَه */
    public function paper(Request $r, string $of, string $id): Response
    {
        return $this->ok(LawShape::paper($u = $this->member($r), Privilege::find($u, $of, $id)));
    }

    /** `POST ops/law/papers/{of}/{id}` — `do`: mark · lift */
    public function hold(Request $r, string $of, string $id): Response
    {
        $paper = Privilege::find($u = $this->member($r), $of, $id);

        return $this->idempotent($r, function () use ($r, $u, $paper, $id): Response {
            $do = hub_str($r->input('do'));

            return $this->ok(['said' => LawActions::onPaper($u, $paper, $do, $r->all()), 'id' => $id]);
        });
    }

    // ── من يفتح ──

    /** حسابُ العميل يُردّ كأن القسمَ غيرُ موجود */
    private function member(Request $r): User
    {
        $this->tagMobile($r);
        /** @var User $u */
        $u = $r->user();
        abort_if(hub_is_client($u), 404, 'غير موجود');

        return $u;
    }

    /** بابُ الملفِّ القانونيِّ نفسُه */
    private function reader(Request $r): User
    {
        $u = $this->member($r);
        $no = EntityScope::denied($u);
        abort_if($no !== null, 403, (string) $no);

        return $u;
    }

    /** @return array{0: User, 1: LegalEntity} */
    private function opened(Request $r, string $id): array
    {
        $u = $this->reader($r);

        return [$u, EntityScope::find($u, $id)];
    }

    /** @return array{0: User, 1: LegalEntity|Company} */
    private function file(Request $r, string $of, string $id): array
    {
        $u = $this->reader($r);

        return [$u, $of === 'entities' ? EntityScope::find($u, $id) : EntityScope::company($u, $id)];
    }

    /**
     * سجلُّ وحدةٍ كما تفتحه صفحتُها.
     *
     * @template T of LegalCase|GovernanceAct|LegalLetter
     *
     * @param  class-string<T>  $class
     * @return array{0: User, 1: T}
     */
    private function row(Request $r, string $class, string $id): array
    {
        $u = $this->member($r);
        abort_unless(hub_can($u, $class::MODULE, 'v'), 403, 'لا تملك صلاحية على هذه الوحدة');
        /** @var T $row */
        $row = hub_scope($class::query()->where('id', $id), $class::MODULE, $u)->firstOrFail();

        return [$u, $row];
    }
}
