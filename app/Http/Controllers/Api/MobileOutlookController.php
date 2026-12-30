<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\CompanyCustomersController;
use App\Support\Insights\Planning\BudgetFollowUp;
use App\Support\Insights\Planning\CashFollowUp;
use App\Support\Insights\Planning\Outlook;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Planning\Basis;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** «إلى أين نتجه» على الجوال: قراءةٌ وتجربةٌ بقارئ شاشة الويب وبابها، والمتابعةُ بقرار إنسان. وكتابةُ الموازنة واعتمادُها والحدُّ من الويب */
class MobileOutlookController extends MobileWorkflowController
{
    /** `GET ops/outlook?company=&basis=&sales=&price=&delay=&expense=&once=` */
    public function outlook(Request $r): Response
    {
        [$deny, $companies, $company] = $this->open($r, $r->query());
        if ($deny) return $deny;
        $u = $r->user();
        $o = Outlook::read($u, $company, $r->query());
        if ($o === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذا الرقم خارج ما يظهر لحسابك');
        $list = fn (array $of) => array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => (string) $n], array_keys($of), array_values($of));
        $trial = $o['cash_trial'];
        if ($trial !== null) $trial = ['verdict' => Outlook::cashVerdict($trial)] + array_intersect_key($trial, array_flip(['weeks', 'days', 'recorded', 'expected', 'notes']));
        $follow = fn (CashFollowUp|BudgetFollowUp $f) => MobileOperationsController::followUpShape($f->state($u, $company), $company);

        return $this->ok(['companies' => $list($companies), 'bases' => $list($o['bases']), 'cash_trial' => $trial,
            'followup' => ['cash' => $o['forecast_on'] ? $follow(new CashFollowUp([$company => $o['cash']])) : null, 'budget' => $o['budgets_on'] && $o['basis'] === Basis::EXPENSE ? $follow(new BudgetFollowUp()) : null]] + $o);
    }

    public function followUp(Request $r): Response
    {
        return $this->decide($r, false);
    }

    public function followUpReject(Request $r): Response
    {
        return $this->decide($r, true);
    }

    private function decide(Request $r, bool $reject): Response
    {
        [$deny] = $this->open($r, $r->all());
        if ($deny) return $deny;

        return $this->idempotent($r, function () use ($r, $reject): Response {
            $u = $r->user();
            $d = $r->validate(['of' => ['required', 'in:cash,budget']] + ($reject ? CompanyCustomersController::REJECT : CompanyCustomersController::RULES));
            $f = $d['of'] === 'budget' ? new BudgetFollowUp() : new CashFollowUp();
            $res = $reject ? $f->reject($u, $d['company'], $d['reason']) : $f->open($u, $d['company'], $d);
            if (! $res['ok']) {
                return $f->mayDecide($u, $d['company']) ? Api::error(Api::VALIDATION_FAILED, 422, ($reject ? 'لم يُرفض: ' : 'لم تُنشأ المهمّة: ') . $res['why']) : Api::error(Api::FORBIDDEN, 403, (string) $res['why']);
            }

            return $reject ? $this->ok(['rejected' => true]) : $this->ok(['created' => $res['created']] + MobileOperationsController::followUpShape($f->state($u, $d['company']), $d['company']), $res['created'] ? 201 : 200);
        });
    }

    /** @param array<string, mixed> $in @return array{0: ?Response, 1: array<string, string>, 2: string} */
    private function open(Request $r, array $in): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, [], ''];
        $companies = Outlook::companies($r->user());
        if ($companies === []) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), [], ''];
        $asked = SalesScreen::word($in, 'company');
        if ($asked !== '' && ! isset($companies[$asked])) return [Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك'), [], ''];

        return [null, $companies, $asked !== '' ? $asked : (string) array_key_first($companies)];
    }
}
