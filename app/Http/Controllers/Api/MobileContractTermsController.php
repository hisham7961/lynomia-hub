<?php

namespace App\Http\Controllers\Api;

use App\Models\Contract;
use App\Models\User;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Law\Terms\TermDesk;
use App\Support\Law\Terms\TermScope;
use App\Support\Law\Terms\TermScreen;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** بنودُ العقود على الجوال: قارئُ شاشة الويب وبابُها وكاتبُها نفسُها */
class MobileContractTermsController extends MobileWorkflowController
{
    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{contract_terms: bool} */
    public static function access(User $u): array
    {
        return ['contract_terms' => TermScope::companies($u) !== []];
    }

    /** `GET ops/contract-terms?company=&page=` */
    public function contracts(Request $r): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $all = TermScope::companies($r->user());
        if ($all === []) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $pick = SalesScreen::word($r->query(), 'company') ?: (string) array_key_first($all);
        if (! isset($all[$pick])) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'لا شيءَ بهذه الاختيارات');
        $s = TermScreen::contracts($r->user(), $pick, max(1, (int) hub_str($r->query('page'))));

        return $this->ok(['company' => $pick, 'companies' => array_map(fn ($k, $v) => ['key' => (string) $k, 'label' => $v], array_keys($all), $all), 'items' => $s['rows'], 'count' => $s['count'], 'page' => $s['page'], 'pages' => $s['pages']]);
    }

    /** `GET ops/contract-terms/{id}` */
    public function terms(Request $r, string $id): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $c = TermScope::contract($r->user(), $id);

        return $c === null ? Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود') : $this->ok(self::sheet($r->user(), $c));
    }

    /** `POST ops/contract-terms/{id}` — وجوابُه قولُه وحدَه: تُعاد القراءةُ بعدَه */
    public function actTerm(Request $r, string $id): Response
    {
        if ($deny = $this->door($r)) return $deny;
        $c = TermScope::contract($r->user(), $id);
        if ($c === null) return Api::error(Api::RESOURCE_NOT_FOUND, 404, 'غير موجود');
        if (! TermScope::mayWrite($r->user(), (string) $c->company_id)) return Api::error(Api::FORBIDDEN, 403, 'بنودُ العقد يكتبها من يعدّل العقدَ ومبلغَه');
        $in = $r->validate(TermDesk::rules());

        return $this->idempotent($r, fn (): Response => $this->ok(['message' => TermDesk::act($r->user(), $c, $in['do'], $in)]));
    }

    private function door(Request $r): ?Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;

        return ($why = TermScope::denied($r->user())) === null ? null : Api::error(Api::FORBIDDEN, 403, $why);
    }

    /** بلا روابط الويب @return array<string, mixed> */
    private static function sheet(User $u, Contract $c): array
    {
        $s = TermScreen::contract($u, $c);
        $bare = fn (?array $d) => $d === null ? null : array_diff_key($d, ['url' => 1]);

        return ['links' => array_map(fn (array $l) => ['doc' => $bare($l['doc'])] + $l, $s['links']), 'offered' => array_map($bare, $s['offered'])] + $s;
    }
}
