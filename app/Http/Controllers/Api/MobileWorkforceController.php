<?php

namespace App\Http\Controllers\Api;

use App\Models\AiHold;
use App\Models\AiRun;
use App\Support\Ai\Workforce\Board;
use App\Support\Ai\Workforce\Door;
use App\Support\Ai\Workforce\Drafts;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Staff;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** الموظفون الرقميون على الجوال: يقرأ ما تعرضه الشاشة (`Board`)، ويوقف، ويقبل الناتج أو يعيده. الشروطُ تُكتب وتُعتمد على الويب */
class MobileWorkforceController extends MobileWorkflowController
{
    private function door(Request $r, bool $section = true): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return ! $section || Door::open($r->user()) ? null : Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
    }

    private static function gone(): Response
    {
        return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');
    }

    /** `GET ops/workforce` */
    public function overview(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->ok(Board::overview($r->user()) + ['not_working' => Judge::modelWhyNot()]);
    }

    /** `GET ops/workforce/{deployment}` */
    public function employee(Request $r, string $deployment): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $u = $r->user();
        $d = Staff::find($u, $deployment);
        if ($d === null) return self::gone();

        return $this->ok(['employee' => Board::card($u, $d), 'terms' => $d->version === null ? null : Board::terms($d->version), 'not_working' => Judge::modelWhyNot(),
            'runs' => AiRun::query()->where('deployment_id', $d->id)->latest('created_at')->latest('id')->tap(fn ($q) => $q->limit(20))->get()->map(fn (AiRun $x) => Board::brief($u, $x))->values()->all()]);
    }

    /** `GET ops/workforce/tasks/{task}` — جولاتُه على مهمّةٍ يراها القارئ. بابُها المهمّةُ لا القسم */
    public function task(Request $r, string $task): Response
    {
        if ($deny = $this->door($r, false)) return $deny;
        $u = $r->user();
        $t = Drafts::task($u, $task);

        return $t === null ? self::gone() : $this->ok(['task' => ['id' => (string) $t->id, 'title' => (string) $t->title, 'status' => (string) $t->status, 'digital' => $t->assignee_deployment_id !== null],
            'rounds' => array_map(self::round(...), Board::ofTask($u, $task))]);
    }

    /** بلا روابطِ شاشاتِ الويب @param array<string, mixed> $x @return array<string, mixed> */
    private static function round(array $x): array
    {
        return ['sources' => array_map(fn (array $s) => ['n' => $s['n'], 'label' => $s['label']], $x['sources'])] + $x;
    }

    /** `POST ops/workforce/holds` {scope, deployment|company, why} */
    public function hold(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r): Response {
            $u = $r->user();
            $in = $r->validate(['scope' => ['required', 'string', 'in:' . implode(',', array_keys(HoldBook::SCOPES))], 'deployment' => ['nullable', 'required_if:scope,deployment', 'string', 'max:36'],
                'company' => ['nullable', 'required_if:scope,company', 'string', 'max:36'], 'why' => ['required', 'string', 'max:300']]);
            $d = $in['scope'] === 'deployment' ? Staff::find($u, $in['deployment']) : null;
            if ($in['scope'] === 'deployment' && $d === null) return self::gone();
            if (! HoldBook::mayPlace($u, $in['scope'], $in['company'] ?? null, $d)) return Api::error(Api::FORBIDDEN, 403, 'لا تملك هذا الإيقاف');
            $res = HoldBook::place($u, $in['scope'], $in['why'], $in['company'] ?? null, $d);

            return $res['ok'] && isset($res['hold']) ? $this->ok(['hold' => Board::hold($u, $res['hold']->fresh())], 201) : Api::error(Api::VALIDATION_FAILED, 422, (string) ($res['why'] ?? ''));
        });
    }

    /** `POST ops/workforce/holds/{hold}/lift` {why} */
    public function lift(Request $r, string $hold): Response
    {
        if ($deny = $this->door($r)) return $deny;

        return $this->idempotent($r, function () use ($r, $hold): Response {
            $u = $r->user();
            $h = AiHold::query()->find($hold);
            if ($h === null || ! HoldBook::mayLift($u, $h)) return self::gone();
            $res = HoldBook::lift($u, $h, (string) $r->validate(['why' => ['required', 'string', 'max:300']])['why']);

            return $res['ok'] ? $this->ok(['lifted' => true]) : Api::error(Api::VALIDATION_FAILED, 422, (string) ($res['why'] ?? ''));
        });
    }

    /** `POST ops/workforce/runs/{run}/accept` */
    public function accept(Request $r, string $run): Response
    {
        return $this->decide($r, $run, fn ($u, AiRun $x) => Orders::accept($u, $x));
    }

    /** `POST ops/workforce/runs/{run}/return` {why} */
    public function giveBack(Request $r, string $run): Response
    {
        return $this->decide($r, $run, fn ($u, AiRun $x) => Orders::giveBack($u, $x, (string) $r->validate(['why' => ['required', 'string', 'max:1000']])['why']));
    }

    /** @param \Closure(\App\Models\User, AiRun): array{ok:bool, why?:string} $do */
    private function decide(Request $r, string $run, \Closure $do): Response
    {
        if ($deny = $this->door($r, false)) return $deny;

        return $this->idempotent($r, function () use ($r, $run, $do): Response {
            $u = $r->user();
            $x = AiRun::query()->with('deployment')->find($run);
            if ($x === null || ! Drafts::readable($u, $x)) return self::gone();   // لا فرقَ بين ما ليس له وما لا وجودَ له
            if (Drafts::cannotDecide($u, $x) !== null) return Api::error(Api::FORBIDDEN, 403, (string) Drafts::cannotDecide($u, $x));
            $res = $do($u, $x);

            return $res['ok'] ? $this->ok(['round' => self::round(Board::run($u, $x->fresh(['deployment'])))]) : Api::error(Api::VALIDATION_FAILED, 422, (string) ($res['why'] ?? ''));
        });
    }
}
