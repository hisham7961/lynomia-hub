<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserCompanyGrant;
use App\Models\UserCompanyPermission;
use App\Support\Access\CompanyGrantDesk;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\SchemaCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** شركاتٌ بموعد وأفعالٌ في شركةٍ بعينها، من صفحة الحساب: يمنح ويسحب ويرفع القيد — والحكمُ كلُّه في `CompanyGrantDesk` */
class UserGrantController extends Controller
{
    /** ما لا يُجاب بخطأ حقل: لا حقَّ لصاحب المحاولة أصلاً */
    private const DOORS = ['not_yours', 'own_account', 'owner_account', 'adviser_account', 'client_account', 'only_unlimited'];

    public function store(Request $r, User $user): RedirectResponse
    {
        $this->gate();
        $d = $r->validateWithBag('grants', [
            'company_ids' => 'nullable|array', 'company_ids.*' => 'string|max:64',
            'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d',
            'reason' => 'required|string|max:500', 'narrow' => 'nullable|boolean',
        ], [], ['starts_on' => 'البداية', 'ends_on' => 'النهاية', 'reason' => 'السبب']);

        $day = fn (string $on) => Carbon::parse($on, BusinessDate::tz())->startOfDay();

        $from = filled($d['starts_on'] ?? null) ? $day($d['starts_on']) : null;

        return $this->back($user, CompanyGrantDesk::give($r->user(), $user, $d['company_ids'] ?? [], $from, $day($d['ends_on'])->endOfDay()->startOfSecond(),
            $d['reason'], (bool) ($d['narrow'] ?? false)), $from?->isFuture() ? 'حُفظت المنحة، وتُفتح الشركة يوم ' . $d['starts_on'] : 'فُتحت الشركة إلى موعدها');
    }

    public function takeBack(Request $r, User $user, string $grant): RedirectResponse
    {
        $this->gate();
        $mine = hub_company_ids($r->user());
        $g = UserCompanyGrant::query()->where('user_id', $user->id)->when($mine !== null, fn ($q) => $q->whereIn('company_id', $mine))->findOrFail($grant);

        return $this->back($user, CompanyGrantDesk::takeBack($r->user(), $g, hub_str($r->input('take_back_reason'))),
            $g->starts_at->isFuture() ? 'أُلغيت المنحة قبل أن تبدأ' : 'سُحبت المنحة، ولا يصل صاحبُها إلى الشركة من الآن');
    }

    public function lift(Request $r, User $user): RedirectResponse
    {
        $this->gate();

        return $this->back($user, CompanyGrantDesk::lift($r->user(), $user, hub_str($r->input('reason'))), 'رُفع القيد، ويرى الحسابُ كلَّ الشركات');
    }

    /** فعلٌ في شركةٍ واحدة فوق دور صاحب الحساب */
    public function allow(Request $r, User $user): RedirectResponse
    {
        $this->gate();
        abort_unless(SchemaCache::hasTable('user_company_permissions'), 404);
        $d = $r->validateWithBag('acts', [
            'co' => 'required|string|max:64', 'mod' => 'required|string|max:40', 'ops' => 'required|array|max:20', 'ops.*' => 'string|max:40',
            'ends_on' => 'nullable|date_format:Y-m-d', 'reason' => 'required|string|max:500',
        ], [], ['co' => 'الشركة', 'mod' => 'الوحدة', 'ops' => 'الأفعال', 'ends_on' => 'النهاية', 'reason' => 'السبب']);
        $until = filled($d['ends_on'] ?? null) ? Carbon::parse($d['ends_on'], BusinessDate::tz())->endOfDay()->startOfSecond() : null;

        return $this->back($user, CompanyGrantDesk::allow($r->user(), $user, $d['co'], $d['mod'], $d['ops'], $until, $d['reason']), 'زِيد له الفعلُ في الشركة', 'acts', ['co' => $d['co'], 'mod' => $d['mod']]);
    }

    public function disallow(Request $r, User $user, string $given): RedirectResponse
    {
        $this->gate();
        $mine = hub_company_ids($r->user());
        $g = UserCompanyPermission::query()->where('user_id', $user->id)->when($mine !== null, fn ($q) => $q->whereIn('company_id', $mine))->findOrFail($given);

        return $this->back($user, CompanyGrantDesk::disallow($r->user(), $g, hub_str($r->input('take_back_reason'))), 'سُحب ما زِيد له، ولا يعمل من الآن', 'acts');
    }

    private function gate(): void
    {
        abort_unless(hub_flag(auth()->user(), 'users'), 403);
    }

    /** @param array<string, string> $at ما كان مختاراً في النموذج، فيعود إليه من رُدّ */
    private function back(User $user, ?string $no, string $done, string $part = 'grants', array $at = []): RedirectResponse
    {
        if ($no === null) return redirect()->to(route('users.edit', $user) . '#' . $part)->with('ok', $done);
        [$field, $say] = CompanyGrantDesk::SAY[$no];
        abort_if(in_array($no, self::DOORS, true), 403, $say);

        return redirect()->to(route('users.edit', [$user] + $at) . '#' . $part)->withInput()->withErrors([$field => $say], $part);
    }
}
