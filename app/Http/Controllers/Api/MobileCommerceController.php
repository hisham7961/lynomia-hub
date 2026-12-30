<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\CompanyCustomersController;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CustomerFollowUp;
use App\Support\Insights\Commerce\CustomersScreen;
use App\Support\Insights\Commerce\StockFollowUp;
use App\Support\Insights\Commerce\StockScreen;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\Api;
use App\Support\Sources\MirrorAudience;
use App\Support\Sources\MirrorScope;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** المخزونُ والعملاءُ على الجوال: قارئُ الشاشة نفسُه وبابُها نفسُه، والمتابعةُ بقرار إنسان */
class MobileCommerceController extends MobileWorkflowController
{
    /** @return array{0: ?Response, 1: array<string, string>, 2: string} الردُّ إن مُنع، والشركاتُ، والمختارة */
    private function open(Request $r, string $domain, bool $body = false): array
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return [$deny, [], ''];
        $u = $r->user();
        $companies = $domain === 'supply' ? StockScreen::companies($u) : SalesScreen::companies($u);
        if ($companies === []) return [Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك'), [], ''];
        $asked = SalesScreen::word($body ? $r->all() : $r->query(), 'company');
        if ($asked !== '' && ! isset($companies[$asked])) return [Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه الشركة خارج ما يظهر لحسابك'), [], ''];

        return [null, $companies, $asked !== '' ? $asked : (string) array_key_first($companies)];
    }

    /** `GET ops/stock?company=&state=&page=` */
    public function stock(Request $r): Response
    {
        [$deny, $companies, $company] = $this->open($r, 'supply');
        if ($deny) return $deny;
        $s = StockScreen::read($r->user(), $company, SalesScreen::word($r->query(), 'state'), max(1, $r->integer('page', 1)));

        return $this->ok(['companies' => self::pairs($companies), 'company' => $company, 'states' => self::pairs(StockScreen::filters()),
            'items' => $s['rows']->items(), 'count' => $s['rows']->total(), 'page' => $s['rows']->currentPage(), 'pages' => $s['rows']->lastPage(),
            'followup' => MobileOperationsController::followUpShape((new StockFollowUp())->state($r->user(), $company), $company)] + array_diff_key($s, ['rows' => 1]));
    }

    /** `GET ops/stock/item?company=&item=` */
    public function stockItem(Request $r): Response
    {
        [$deny, , $company] = $this->open($r, 'supply');
        if ($deny) return $deny;
        $i = StockScreen::item($r->user(), $company, SalesScreen::word($r->query(), 'item'));

        return $i === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذا الصنف ليس في مخزون الشركة') : $this->ok(['company' => $company, 'state_label' => StockBook::STATES[$i['state']]] + $i);
    }

    /** `GET ops/customers?company=` */
    public function customers(Request $r): Response
    {
        [$deny, $companies, $company] = $this->open($r, 'sales');
        if ($deny) return $deny;
        $s = CustomersScreen::read($r->user(), $company);
        $label = fn (array $x) => ['currency_label' => ($x['currency'] ?? null) === null ? null : CurrencyCode::label($x['currency'])] + $x;

        return $this->ok(['companies' => self::pairs($companies), 'company' => $company, 'lists' => self::pairs(CustomersScreen::lists()), 'names_visible' => $s['names'], 'as_of' => $s['as_of'], 'notes' => $s['notes'],
            'segments' => $label($s['segments']), 'lapsed' => $label($s['lapsed']), 'subscriptions' => $label($s['subscriptions']),
            'followup' => MobileOperationsController::followUpShape((new CustomerFollowUp())->state($r->user(), $company), $company)]);
    }

    /** `GET ops/customers/list?company=&list=&page=` */
    public function customerList(Request $r): Response
    {
        [$deny, , $company] = $this->open($r, 'sales');
        if ($deny) return $deny;
        try {
            $p = CustomersScreen::page($r->user(), $company, SalesScreen::word($r->query(), 'list'), max(1, $r->integer('page', 1)));
        } catch (\InvalidArgumentException) {
            $p = null;
        }
        if ($p === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'هذه القائمة غيرُ متاحةٍ لحسابك');

        return $this->ok(['company' => $company, 'items' => $p['rows']->items(), 'count' => $p['rows']->total(), 'page' => $p['rows']->currentPage(), 'pages' => $p['rows']->lastPage(),
            'names_visible' => $p['names'], 'currency_label' => $p['currency'] === null ? null : CurrencyCode::label($p['currency'])] + array_diff_key($p, ['rows' => 1, 'names' => 1]));
    }

    public function stockFollowUp(Request $r): Response
    {
        return $this->decide($r, new StockFollowUp(), false);
    }

    public function stockFollowUpReject(Request $r): Response
    {
        return $this->decide($r, new StockFollowUp(), true);
    }

    public function customersFollowUp(Request $r): Response
    {
        return $this->decide($r, new CustomerFollowUp(), false);
    }

    public function customersFollowUpReject(Request $r): Response
    {
        return $this->decide($r, new CustomerFollowUp(), true);
    }

    /** مهمّةٌ واحدةٌ بقرار إنسان، أو رفضٌ بسبب. والإعادةُ على شبكةٍ ضعيفةٍ تعيد الجوابَ نفسَه */
    private function decide(Request $r, CaseFollowUp $f, bool $reject): Response
    {
        [$deny] = $this->open($r, $domain = $f->watch()->domain(), true);
        if ($deny) return $deny;

        return $this->idempotent($r, function () use ($r, $f, $reject, $domain): Response {
            $u = $r->user();
            $d = $r->validate($reject ? CompanyCustomersController::REJECT : CompanyCustomersController::RULES);
            if (MirrorAudience::companies($domain, $u, [$d['company']]) === []) return Api::error(Api::FORBIDDEN, 403, 'هذه المتابعة خارج صلاحيتك');
            $res = $reject ? $f->reject($u, $d['company'], $d['reason']) : $f->open($u, $d['company'], $d);
            if (! $res['ok']) {
                return $f->mayDecide($u, $d['company']) ? Api::error(Api::VALIDATION_FAILED, 422, ($reject ? 'لم يُرفض: ' : 'لم تُنشأ المهمّة: ') . $res['why']) : Api::error(Api::FORBIDDEN, 403, (string) $res['why']);
            }

            return $reject ? $this->ok(['rejected' => true])
                : $this->ok(['created' => $res['created']] + MobileOperationsController::followUpShape($f->state($u, $d['company']), $d['company']), $res['created'] ? 201 : 200);
        });
    }

    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{stock: bool, customers: bool} */
    public static function access($u): array
    {
        return ['stock' => MirrorScope::areaCompanies('stock', $u) !== [], 'customers' => MirrorScope::hubCompanies($u) !== []];
    }

    /** @param array<string, string> $of @return list<array{key: string, label: string}> */
    private static function pairs(array $of): array
    {
        return array_map(fn ($k, $n) => ['key' => (string) $k, 'label' => $n], array_keys($of), $of);
    }
}
