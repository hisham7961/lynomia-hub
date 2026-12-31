<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\CompanyCustomersController;
use App\Http\Controllers\Web\ComplianceController;
use App\Models\ContinuityExercise;
use App\Models\Policy;
use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyFollowUp;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\DutyScreen;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Duties\PlanFollowUp;
use App\Support\Insights\Duties\Proof;
use App\Support\Insights\Duties\RiskBook;
use App\Support\Insights\Duties\RiskClosure;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Platform\Api;
use App\Support\Platform\RecordCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** الامتثالُ والاستمراريةُ على الجوال: قراءةٌ بقارئ الشاشة نفسِه، وإرفاقُ دليلٍ وتسجيلُ تمرين. والكتابةُ والاعتمادُ للنسخ على الويب */
class MobileDutiesController extends MobileWorkflowController
{
    private const PER = 50;

    /** @param array<string, string> $companies @return array{0: ?Response, 1: string} الردُّ إن مُنع، والمختارة */
    private function pick(Request $r, array $companies, mixed $asked): array
    {
        if ($companies === []) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), ''];
        $asked = is_string($asked) ? $asked : '';
        if ($asked !== '' && ! isset($companies[$asked])) return [Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك'), ''];

        return [null, $asked !== '' ? $asked : (string) array_key_first($companies)];
    }

    /** `GET ops/compliance?company=&state=&page=` — ما يحتاج قراراً هذا الأسبوع، والالتزاماتُ بحالتها، والمخاطر */
    public function compliance(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $u = $r->user();
        $companies = DutyScreen::companies($u);
        [$deny, $company] = $this->pick($r, $companies, $r->query('company'));
        if ($deny) return $deny;
        $s = DutyScreen::read($u, $company);
        $state = SalesScreen::word($r->query(), 'state');
        $rows = isset(DutyJudge::STATES[$state]) ? array_values(array_filter($s['duties'], fn (array $d) => $d['state'] === $state)) : $s['duties'];
        $page = max(1, $r->integer('page', 1));
        $name = fn (array $x) => ['owner' => $x['owner_id'] === null ? null : ($s['people'][$x['owner_id']] ?? null)] + array_diff_key($x, ['key' => 1, 'owner_id' => 1, 'near' => 1, 'urgent' => 1]);
        $duty = fn (array $d) => ['state_label' => DutyJudge::STATES[$d['state']]] + $name($d);

        return $this->ok(['companies' => self::pairs($companies), 'company' => $company, 'sections' => array_keys(DutyScreen::tabs($u, $company)), 'states' => self::pairs(DutyJudge::STATES), 'counts' => (object) $s['counts'],
            // مواعيدُ الملف القانوني في `ops/law`: لا سجلَّ امتثالٍ وراءها يُفتح من هنا
            'week' => array_map(fn (array $w) => array_diff_key($name($w), ['url' => 1, 'do' => 1, 'rank' => 1]), array_values(array_filter($s['week'], fn (array $w) => $w['kind'] !== 'law'))), 'items' => array_map($duty, array_slice($rows, ($page - 1) * self::PER, self::PER)), 'count' => count($rows), 'page' => $page,
            'pages' => max(1, (int) ceil(count($rows) / self::PER)), 'risks' => array_map($name, array_slice($s['risks'], 0, self::PER)), 'risks_count' => count($s['risks']), 'exposure' => ['known' => (object) $s['totals']['known'], 'unknown' => $s['totals']['unknown']],
            'followup' => DutyBook::companies($u, [$company]) === [] ? null : MobileOperationsController::followUpShape((new DutyFollowUp())->state($u, $company), $company)]);
    }

    /** `GET ops/compliance/{module}/{id}` — سجلٌّ واحدٌ بحكمه وأدلّته كما يراها هذا القارئ */
    public function record(Request $r, string $module, string $id): Response
    {
        [$deny, $row] = $this->found($r, $module, $id);

        return $deny ?? $this->ok($this->recordShape($r->user(), $module, $row));
    }

    /** `POST ops/compliance/{module}/{id}/evidence` (multipart) */
    public function evidence(Request $r, string $module, string $id): Response
    {
        [$deny, $row] = $this->found($r, $module, $id);
        if ($deny) return $deny;
        $u = $r->user();
        if (! Proof::mayAttach($u, $module, $row)) return Api::error(Api::FORBIDDEN, 403, 'إسنادُ الدليل يحتاج تعديلَ السجلّ أو صلاحيةَ «إرفاق الملفات»');

        return $this->idempotent($r, function () use ($r, $u, $module, $row): Response {
            $in = $r->validate(['file' => ['required', 'file', 'max:' . hub_upload_cap()['kb']]] + ComplianceController::PROOF, [], ComplianceController::NAMES);
            if (filled($in['next_due'] ?? null) && ! Proof::mayMove($u, $module, $row)) return Api::error(Api::FORBIDDEN, 403, 'نقلُ الموعد يحتاج تعديلَ السجلّ');
            Proof::upload($u, $module, $row, $r->file('file'), $in);

            return $this->ok($this->recordShape($u, $module, $row->refresh()), 201);
        });
    }

    /** `GET ops/continuity?company=` */
    public function continuity(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $u = $r->user();
        $companies = self::named(PlanBook::companies($u));
        [$deny, $company] = $this->pick($r, $companies, $r->query('company'));
        if ($deny) return $deny;

        return $this->ok(['companies' => self::pairs($companies), 'company' => $company, 'items' => array_map(fn (array $p) => $this->plan($p), PlanBook::forReader($u, $company)),
            'followup' => MobileOperationsController::followUpShape((new PlanFollowUp())->state($u, $company), $company)]);
    }

    /** `GET ops/continuity/{id}` — الخطّةُ وتمارينُها وما يُسجَّل به تمرين */
    public function planShow(Request $r, string $id): Response
    {
        [$deny, $p] = $this->planned($r, $id);

        return $deny ?? $this->ok($this->planShape($r->user(), $p));
    }

    /** `POST ops/continuity/{id}/exercises` */
    public function exercise(Request $r, string $id): Response
    {
        [$deny, $p] = $this->planned($r, $id);
        if ($deny) return $deny;
        if (! PlanBook::mayRecord($r->user(), $p)) return Api::error(Api::FORBIDDEN, 403, 'تسجيلُ التمرين لمن يملك تعديلَ الخطّة');

        return $this->idempotent($r, function () use ($r, $p): Response {
            $res = PlanBook::record($r->user(), $p, $r->validate(ComplianceController::EXERCISE, [], ComplianceController::NAMES));

            return $this->ok(['exercise_id' => (string) $res['exercise']->id, 'task_id' => $res['task'] === null ? null : (string) $res['task']->id] + $this->planShape($r->user(), $p), 201);
        });
    }

    public function followUp(Request $r, string $what): Response
    {
        return $this->decide($r, $what, false);
    }

    public function followUpReject(Request $r, string $what): Response
    {
        return $this->decide($r, $what, true);
    }

    private function decide(Request $r, string $what, bool $reject): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        $u = $r->user();
        [$deny] = $this->pick($r, self::named($what === 'continuity' ? PlanBook::companies($u) : DutyBook::companies($u)), $r->input('company'));
        if ($deny) return $deny;
        $f = $what === 'continuity' ? new PlanFollowUp() : new DutyFollowUp();

        return $this->idempotent($r, function () use ($r, $u, $f, $reject): Response {
            $d = $r->validate($reject ? CompanyCustomersController::REJECT : CompanyCustomersController::RULES);
            $res = $reject ? $f->reject($u, $d['company'], $d['reason']) : $f->open($u, $d['company'], $d);
            if (! $res['ok']) {
                return $f->mayDecide($u, $d['company']) ? Api::error(Api::VALIDATION_FAILED, 422, ($reject ? 'لم يُرفض: ' : 'لم تُنشأ المهمّة: ') . $res['why']) : Api::error(Api::FORBIDDEN, 403, (string) $res['why']);
            }

            return $reject ? $this->ok(['rejected' => true]) : $this->ok(['created' => $res['created']] + MobileOperationsController::followUpShape($f->state($u, $d['company']), $d['company']), $res['created'] ? 201 : 200);
        });
    }

    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{compliance: bool, continuity: bool} */
    public static function access(User $u): array
    {
        return ['compliance' => DutyScreen::companies($u) !== [], 'continuity' => PlanBook::companies($u) !== []];
    }

    /** @return array{0: ?Response, 1: ?Model} */
    private function found(Request $r, string $module, string $id): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, null];
        $u = $r->user();
        $gone = [Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود'), null];
        if (! in_array($module, Proof::MODULES, true)) return $gone;
        if (! hub_can($u, $module, 'v')) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), null];
        $class = '\\App\\Models\\' . hub_mod($module)['model'];
        $row = hub_scope($class::query(), $module, $u)->find($id);
        if ($row === null) return $gone;
        $company = (string) RecordCompany::of($module, $row);
        $on = $module === 'issues' ? $row->kind === RiskClosure::RISK && $company !== '' && RiskBook::companies($u, [$company]) !== [] : DutyBook::one($u, $module, $row) !== null;

        return $on ? [null, $row] : $gone;
    }

    /** @return array<string, mixed> */
    private function recordShape(User $u, string $module, Model $row): array
    {
        $ev = Proof::read($u, $module, $row);
        $duty = $module === 'issues' ? null : DutyBook::one($u, $module, $row);
        $risk = $module !== 'issues' ? null : collect(RiskBook::forReader($u, (string) RecordCompany::of($module, $row)))->firstWhere('id', (string) $row->getKey());
        $clean = fn (?array $x) => $x === null ? null : array_diff_key($x, ['key' => 1, 'near' => 1, 'urgent' => 1]);

        return ['module' => $module, 'id' => (string) $row->getKey(), 'duty' => $duty === null ? null : ['state_label' => DutyJudge::STATES[$duty['state']]] + (array) $clean($duty), 'risk' => $clean($risk),
            'evidence' => $ev['rows']->map(fn (array $e) => ['id' => (string) $e['id'], 'kind' => $e['kind'], 'label' => $e['label'] ?? Evidence::kindLabel($e['kind']), 'statement' => $e['statement'], 'dated' => $e['seen_on']?->toDateString(),
                'added' => $e['added_at']->toDateString(), 'valid_until' => $e['valid_until']?->toDateString(), 'stale' => $e['stale']])->all(),
            'evidence_withheld' => $ev['withheld'], 'can_attach' => Proof::mayAttach($u, $module, $row), 'can_move_due' => Proof::mayMove($u, $module, $row)];
    }

    /** @return array{0: ?Response, 1: ?Policy} */
    private function planned(Request $r, string $id): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, null];
        $p = hub_can($r->user(), 'policies', 'v') ? hub_scope(Policy::query(), 'policies', $r->user())->find($id) : null;

        return $p instanceof Policy && PlanBook::one($r->user(), $p) !== null ? [null, $p] : [Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود'), null];
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function plan(array $p): array
    {
        return ['state_label' => PlanBook::STATES[$p['state']]] + array_diff_key($p, ['key' => 1, 'owner_id' => 1]);
    }

    /** @return array<string, mixed> */
    private function planShape(User $u, Policy $p): array
    {
        $plan = (array) PlanBook::one($u, $p);
        $may = PlanBook::mayRecord($u, $p);
        $people = $may && hub_can($u, 'tasks', 'a') ? SalesFollowUp::assignable((string) $p->company_id) : [];
        $words = hub_field_mode($u, 'policies', 'body') !== 'hide';

        return ['plan' => $this->plan($plan), 'exercises' => ContinuityExercise::where('policy_id', $p->getKey())->orderByDesc('day')->orderByDesc('created_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn (ContinuityExercise $e) => PlanBook::shape($e, $plan['rto_hours'], $words))->all(), 'can_record' => $may, 'can_open_task' => $may && hub_can($u, 'tasks', 'a'),
            'kinds' => self::pairs(PlanBook::KINDS), 'outcomes' => self::pairs(PlanBook::OUTCOMES), 'assignees' => array_map(fn ($i, $n) => ['id' => (string) $i, 'name' => $n], array_keys($people), $people)];
    }

    /** @param list<string> $ids @return array<string, string> */
    private static function named(array $ids): array
    {
        return \App\Models\Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map(fn ($n) => trim((string) $n))->all();
    }

    /** @param array<string, string> $of @return list<array{key: string, label: string}> */
    private static function pairs(array $of): array
    {
        return array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => $n], array_keys($of), $of);
    }
}
