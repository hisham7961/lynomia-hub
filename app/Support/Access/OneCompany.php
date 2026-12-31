<?php

namespace App\Support\Access;

use App\Http\Middleware\MobileContext;
use App\Models\Company;
use App\Models\User;
use App\Support\Platform\RecordCompany;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/ScopeSelection.php
 *
 * **من لا يجمع بين الشركات يقرأ شركةً واحدةً في كلِّ طلب.**
 *
 * الحكمُ في `hub_company_ids` نفسِها لا في كلِّ تقرير: كلُّ قارئٍ يسألها، فتجيب صاحبَ الجلسة الذي سُحبت منه رايةُ
 * `combine` بشركةٍ واحدة. فلا رقمَ يجمع اثنتين من أيِّ باب، وُجد اليومَ أو يُبنى غداً. والشركةُ بالترتيب: شركةُ
 * السجلِّ المفتوح، ثم ما سمّاه الطلب، ثم المختارةُ في الشريط أو ترويسة الجوال. ولا تُخمَّن: من لم يختر يُسأل
 * (`App\Http\Middleware\AsksForOneCompany`)، وإلى أن يختار لا يُقرأ له شيء.
 *
 * والرايةُ ثلاثُ حالات: `1` يجمع، `0` سُحبت، وغائبةٌ دورٌ كُتب قبلها فيبقى كما كان (كودٌ سبق ترحيلَه، ونسخةٌ
 * احتياطيةٌ أقدم). وكلُّ دورٍ يُحفظ من شاشة الأدوار يكتبها صراحةً.
 */
final class OneCompany
{
    public const FLAG = 'combine';

    public const WHY = 'دورُك يعرض شركةً واحدةً في كلِّ مرّة، ولا يجمع أرقامَ شركتين. اختر الشركة.';

    private ?Request $request = null;

    /** @var array<string, array{on: bool, company: ?string}> */
    private array $seen = [];

    /** ما يُحسب الآن يُقرأ لشركةٍ واحدةٍ أيّاً كان الباب */
    private bool $strict = false;

    /** أيجمع هذا الحسابُ بين شركاته؟ */
    public static function combines(?User $u): bool
    {
        if ($u === null || ! $u->exists || hub_is_owner($u) || hub_is_client($u)) return true;

        return (bool) (((array) ($u->role->flags ?? []))[self::FLAG] ?? true);
    }

    /**
     * نطاقُه في هذا الطلب: شركاتُه كلُّها، أو الواحدةُ التي يقرؤها.
     *
     * @param  list<string>|null  $reach
     * @return list<string>|null
     */
    public static function of(mixed $u, ?array $reach): ?array
    {
        if (! $u instanceof User || self::combines($u) || ! $u->is(auth()->user())) return $reach;
        $me = app(self::class)->here($u, $reach);

        return ! $me['on'] ? $reach : ($me['company'] === null ? [] : [$me['company']]);
    }

    /** نطاقُه كلُّه، أيّاً كانت الشركةُ المقروءة: لمن يختار منه، ولبصمةِ حقٍّ تُقابَل في طلبٍ آخر @return list<string>|null */
    public static function reach(?User $u): ?array
    {
        return $u === null || hub_is_owner($u) ? null : CompanyGrants::listed($u);
    }

    /** الشركةُ الواحدةُ المقروءةُ الآن، و`null` لمن يجمع أو لم يختر */
    public static function company(): ?string
    {
        $u = auth()->user();
        $mine = $u instanceof User && ! self::combines($u) ? app(self::class)->here($u, self::reach($u)) : null;

        return $mine !== null && $mine['on'] ? $mine['company'] : null;
    }

    /**
     * رقمٌ يظهر على كلِّ صفحة (شارةُ «بوابتي» والانتهاءات) لا يجمع ولو كانت الصفحةُ ممّا لا يُسأل صاحبُه عن شركته: يُحسب
     * للمختارة، ومن لم يختر فلا شيء.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    public static function strictly(\Closure $read): mixed
    {
        $me = app(self::class);
        [$was, $me->strict] = [$me->strict, true];
        try {
            return $read();
        } finally {
            $me->strict = $was;
        }
    }

    /** أينتظر هذا الحسابُ أن يختار شركةً ليُقرأ له ما ينتظره؟ */
    public static function unpicked(): bool
    {
        $u = auth()->user();

        return $u instanceof User && ! self::combines($u) && self::strictly(fn () => app(self::class)->here($u, self::reach($u))) === ['on' => true, 'company' => null];
    }

    /** ما يقوله خيارُ «كل الشركات» في مرشّحات الشاشات: لمن لا يجمع هو شركتُه المقروءة باسمها */
    public static function all(): string
    {
        return ($on = self::company()) === null ? 'كل الشركات' : (string) Company::query()->whereKey($on)->value('name_ar');
    }

    /** لمَ لا يُجاب هذا الطلب؟ `null` يُجاب */
    public static function refuses(Request $r): ?string
    {
        $u = $r->user();
        if (! $u instanceof User || self::combines($u) || self::listed($r, 'free') || self::listed($r, 'own')) return null;
        $me = app(self::class)->here($u, self::reach($u));
        if (! $me['on']) return null;

        return $me['company'] === null || self::several($r) ? self::WHY : null;
    }

    /** ما يختار منه @return array<string, string> */
    public static function choices(User $u): array
    {
        $reach = self::reach($u);

        return Company::query()->when($reach !== null, fn ($q) => $q->whereIn('id', $reach))->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();
    }

    /** يدخل في مفتاح كلِّ محفوظٍ يتبع الصلاحية: ما حُسب لشركةٍ لا يُعرض باسم أخرى */
    public static function key(): string
    {
        return ($on = self::company()) === null ? '' : ':1' . substr(hash('sha256', $on), 0, 10);
    }

    // ── الداخل ──

    /** @param list<string>|null $reach @return array{on: bool, company: ?string} `on` = الطلبُ مقصورٌ على شركة */
    private function here(User $u, ?array $reach): array
    {
        $r = request();
        if ($this->request !== $r) [$this->request, $this->seen] = [$r, []];
        $id = $u->getKey() . '|' . ($reach === null ? '*' : implode(',', $reach)) . '|' . $r->route()?->uri() . '|' . self::picked($r) . '|' . (int) $this->strict;

        return $this->seen[$id] ??= $this->decide($r, $reach);
    }

    /** @param list<string>|null $reach @return array{on: bool, company: ?string} */
    private function decide(Request $r, ?array $reach): array
    {
        $all = $reach ?? array_map('strval', Company::query()->orderBy('id')->limit(2)->pluck('id')->all());
        if (count($all) < 2 || (! $this->strict && self::listed($r, 'free'))) return ['on' => false, 'company' => null];
        foreach ([self::record($r), self::named($r), self::picked($r)] as $id) {
            if ($id !== null && $id !== '' && ($reach === null ? Company::query()->whereKey($id)->exists() : in_array($id, $reach, true))) return ['on' => true, 'company' => $id];
        }

        return ['on' => true, 'company' => null];
    }

    /** أهذا البابُ في `free` أو `own` من `config/hub_one_company.php`؟ */
    private static function listed(Request $r, string $which): bool
    {
        $route = $r->route();
        if (! $route instanceof Route) return false;
        $name = $route->getName() ?? $r->getMethod() . ' ' . $route->uri();
        foreach ((array) config('hub_one_company.' . $which, []) as $p) if ($name === $p || (str_ends_with($p, '*') && str_starts_with($name, substr($p, 0, -1)))) return true;

        return false;
    }

    private static function record(Request $r): ?string
    {
        $route = $r->route();
        if (! $route instanceof Route) return null;
        [$module, $param] = config('hub_one_company.records', [])[(string) $route->getName()] ?? [null, 'id'];
        $module ??= hub_str($route->parameter('module'));
        $id = $route->parameter($param);
        $id = is_object($id) ? (string) ($id->id ?? '') : hub_str($id);

        return $module === '' || $id === '' ? null : RecordCompany::of($module, $id);
    }

    private static function named(Request $r): ?string
    {
        $v = $r->isMethod('GET') ? $r->query('company') : null;

        return is_string($v) ? $v : null;
    }

    private static function picked(Request $r): ?string
    {
        // `mobile.context` يتجاهل ترويسةً خارج النطاق، وهو يعمل بعد هذا السؤال أو قبله: تُقرأ منها نفسِها
        if ($r->is('api/*')) return trim((string) $r->header('X-Lynomia-Company')) ?: MobileContext::company($r);

        return $r->hasSession() ? hub_str($r->session()->get('hub.company')) : null;
    }

    /** أَسمّى الطلبُ أكثرَ من شركة، أو «الكلّ»؟ */
    private static function several(Request $r): bool
    {
        if (! $r->isMethod('GET')) return false;
        foreach (['company', 'companies'] as $k) {
            $v = $r->query($k);
            $v = array_filter(is_array($v) ? $v : explode(',', (string) $v), fn ($x) => is_string($x) && trim($x) !== '');
            if (count(array_unique($v)) > 1 || in_array('all', $v, true)) return true;
        }

        return false;
    }
}
