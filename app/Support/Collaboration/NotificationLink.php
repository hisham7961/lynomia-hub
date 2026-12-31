<?php

namespace App\Support\Collaboration;

use App\Models\HubNotification;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Law\EntityScope;
use App\Support\Platform\Once;
use App\Support\Platform\RecordCompany;

/**
 * **محلِّلُ وجهةِ الإشعار** — المصدرُ الواحدُ لخريطة «إشعار ⇐ أين يفتح»
 * (Mobile Readiness · الطور E · E.2 · INVENTORY §4c).
 *
 * **لماذا مُستخرَجٌ:** كانت خريطةُ الوجهة مدفونةً في `NotificationController::go`
 * (تُنتِج **رابطَ ويبٍ**). الجوالُ يحتاج الوجهةَ **القانونيّة** `{module,id,action}`
 * لا رابطَ ويبٍ صلباً (spec §Deep links). فالمنطقُ هنا مرّةً واحدة: الويبُ يأخذ
 * منه رابطَه (`webUrl` — سلوكٌ **غيرُ متغيّر**، نفسُ الرابط)، والجوالُ يأخذ الوجهةَ
 * القانونيّة (`target`). سكّةٌ واحدةٌ لا تفرّعان يفترقان.
 *
 * الخريطةُ نفسُها التي كان `go` يطبّقها حرفيّاً: إشعارٌ على سجلِّ وحدةٍ مسجَّلةٍ
 * (`module`+`record_id`+`hub_mod`) ⇒ وجهةُ ذلك السجل؛ وإلّا ⇒ لا وجهة (يعود
 * التطبيقُ/الويبُ إلى مركز الإشعارات). إشعارُ الـDM (module فارغٌ) ⇒ لا وجهةَ
 * سجلٍّ (نظيرُ الويب تماماً — يعود إلى القائمة).
 */
class NotificationLink
{
    /** ما يُقال للمرء عن نفسه: عهدتُه وإجازتُه وحضورُه، ولو كانت لشركةٍ ليست من شركاته */
    private const ABOUT_THEM = ['custody', 'leave', 'daily_report_missing'];

    /** شاشاتُ أرقامٍ لا سجلَّ وراءها: مسارُها ⇒ اسمُها في الجوال وما يُنقل من رابطها */
    private const SCREENS = [
        'companysales.index' => ['sales', ['company', 'metric', 'period', 'from', 'to', 'span', 'compare', 'by']],
        'companystock.index' => ['stock', ['company', 'state']],
        'companystock.item' => ['stock_item', ['company', 'item']],
        'compliance.board' => ['compliance', ['company', 'tab']],
        'companycustomers.index' => ['customers', ['company', 'segment']],
        'companyoutlook.index' => ['outlook', ['company', 'basis', 'part', 'sales', 'price', 'delay', 'expense', 'once']],
        'connect.index' => ['connect', ['company']],
        'storesales.index' => ['store_sales', ['company', 'period', 'from', 'to', 'source']],
        'sourcereview.index' => ['source_review', ['company', 'tab', 'kind', 'show']],
        'market.index' => ['market', ['company']],
        'market.pages' => ['market_pages', ['company']],
        'markets.index' => ['markets', ['company']],
        'presence.index' => ['presence', ['company']],
        'value.index' => ['value', ['company']],
        'processes.index' => ['processes', ['company']],
        'sources.quality' => ['sources', ['company']],
        'companychanges.index' => ['changes', ['company']],
        'companychanges.show' => ['change', ['company', 'what', 'of']],
    ];

    /** شاشةُ تقريرٍ من الكتالوج (`reportcenter.show`) */
    private const REPORT = 'report';

    /** بابُ كلِّ شاشة (`MirrorAudience`): إشعارٌ يسمّي عميلاً لا يُقرأ بباب المبيعات وحدَه */
    private const AUDIENCE = ['sales' => 'sales', 'stock' => 'supply', 'stock_item' => 'supply', 'customers' => 'customers', 'books' => 'books', 'connect' => 'connect', 'store_sales' => 'fabric', 'source_review' => 'fabric', 'market' => 'market', 'market_pages' => 'market', 'rival' => 'market', 'markets' => 'market', 'market_entry' => 'market', 'presence' => 'presence', 'value' => 'value', 'improvement' => 'value', 'processes' => 'value', 'process' => 'value'];

    /** شاشاتُ ما له شركةٌ واحدةٌ في صفِّه، ومعرّفُه في رابطه */
    private const OWNED = ['plan' => \App\Models\Strategy\Plan::class, 'workforce' => \App\Models\AiDeployment::class];

    /**
     * الوجهةُ القانونيّة للجوال `{module, id, action}` — أو `null` (يعود التطبيقُ
     * إلى قائمة الإشعارات). **لا رابطَ ويبٍ صلبٌ ولا اسمُ شاشةِ جوال** (spec).
     */
    public static function target(HubNotification $n): ?array
    {
        if ($n->module && $n->record_id && hub_mod((string) $n->module)) {
            return [
                'module' => (string) $n->module,
                'id'     => (string) $n->record_id,
                'action' => 'show',
            ];
        }

        return null;
    }

    /**
     * شاشةُ الجوال لإشعارٍ لا سجلَّ وراءه (تنبيهُ شركةٍ وفترة): اسمٌ وقيمُه، أو `null`.
     * حقلٌ مستقلٌّ عن `target` كي لا يفتح تطبيقٌ أقدمُ سجلّاً غيرَ المقصود.
     *
     * @return array{name: string, params: array<string, string>}|null
     */
    public static function screen(HubNotification $n): ?array
    {
        return self::screenOf((string) $n->link);
    }

    /** الشاشةُ من رابطٍ داخليّ — مسارٌ أو رابطٌ كاملٌ على نطاقنا @return array{name: string, params: array<string, string>}|null */
    public static function screenOf(string $link): ?array
    {
        $url = parse_url($link);
        if (! is_array($url) || (isset($url['host']) && $url['host'] !== parse_url(url('/'), PHP_URL_HOST))) return null;
        parse_str($url['query'] ?? '', $q);
        if (($books = self::booksScreen((string) ($url['path'] ?? ''), $q)) !== null) return $books;
        if (preg_match('#^' . preg_quote((string) parse_url(route('reportcenter.index'), PHP_URL_PATH), '#') . '/([a-z_]+)$#', (string) ($url['path'] ?? ''), $m) === 1) {
            return ['name' => self::REPORT, 'params' => ['report' => $m[1]] + array_filter(array_intersect_key($q, array_flip(['company', 'period', 'from', 'to', 'span', 'compare', 'by', 'state'])), 'is_string')];
        }
        // صفحةُ خطةٍ استراتيجية: معرّفُها في المسار
        if (preg_match('#^' . preg_quote((string) parse_url(route('strategy.index'), PHP_URL_PATH), '#') . '/([0-9a-f-]{36})$#', (string) ($url['path'] ?? ''), $m)) return ['name' => 'plan', 'params' => ['id' => $m[1]]];
        // وحسابٌ في «الموصلات» أو مصدرٌ منه
        if (preg_match('#^' . preg_quote((string) parse_url(route('connect.index'), PHP_URL_PATH), '#') . '/(account|source)s/([0-9a-f-]{36})$#', (string) ($url['path'] ?? ''), $m)) return ['name' => "connect_{$m[1]}", 'params' => ['id' => $m[2]]];
        // وصفحةُ موظفٍ رقمي (شروطُه التي تنتظر الموافقة)
        if (preg_match('#^' . preg_quote((string) parse_url(route('ai.workforce'), PHP_URL_PATH), '#') . '/([0-9a-f-]{36})$#', (string) ($url['path'] ?? ''), $m)) return ['name' => 'workforce', 'params' => ['id' => $m[1]]];
        // صفحةُ منافسٍ أو سوقٍ أو تحسين: معرّفُه في المسار، والشركةُ في الرابط
        foreach (['rival' => ['market.index', '/rivals'], 'market_entry' => ['markets.index', ''], 'improvement' => ['value.index', '']] as $name => [$route, $under]) {
            if (preg_match('#^' . preg_quote(parse_url(route($route), PHP_URL_PATH) . $under, '#') . '/([0-9a-f-]{36})$#', (string) ($url['path'] ?? ''), $m)) return ['name' => $name, 'params' => ['id' => $m[1]] + array_filter(array_intersect_key($q, ['company' => 1]), 'is_string')];
        }
        // عمليةٌ واحدة: وحدتُها في المسار
        if (preg_match('#^' . preg_quote((string) parse_url(route('processes.index'), PHP_URL_PATH), '#') . '/([a-z]+)$#', (string) ($url['path'] ?? ''), $m)) return ['name' => 'process', 'params' => ['module' => $m[1]] + array_filter(array_intersect_key($q, ['company' => 1]), 'is_string')];
        // وصفحةُ كيانٍ قانونيّ
        if (preg_match('#^' . preg_quote((string) parse_url(route('law.index'), PHP_URL_PATH), '#') . '/entities/([0-9a-f-]{36})$#', (string) ($url['path'] ?? ''), $m)) return ['name' => 'law_entity', 'params' => ['id' => $m[1]]];
        foreach (self::SCREENS as $route => [$name, $keys]) {
            if (($url['path'] ?? '') !== parse_url(route($route), PHP_URL_PATH)) continue;

            return ['name' => $name, 'params' => array_filter(array_intersect_key($q, array_flip($keys)), 'is_string')];
        }

        return null;
    }

    /** شاشاتُ الدفاتر: الاسمُ `books`، و`view` أيُّها @param array<string, mixed> $q @return array{name: string, params: array<string, string>}|null */
    private static function booksScreen(string $path, array $q): ?array
    {
        $root = (string) parse_url(route('companybooks.index'), PHP_URL_PATH);
        if ($path !== $root && ! str_starts_with($path, $root . '/')) return null;
        $view = trim(substr($path, strlen($root)), '/') ?: 'index';

        return ['name' => 'books', 'params' => ['view' => $view] + array_filter(array_intersect_key($q, array_flip(['company', 'side', 'day', 'bucket', 'account', 'section', 'cash', 'period', 'from', 'to', 'span', 'compare'])), 'is_string')];
    }

    /** ما يُقال مكانَ نصِّه اليوم، أو null إن كان يُقرأ كما كُتب @param Once $once `together` لقائمة */
    public static function masked(?User $u, mixed $n, Once $once = new Once): ?string
    {
        $on = fn (string $k): string => (string) (is_array($n) ? ($n[$k] ?? '') : ($n->{$k} ?? ''));
        // وثيقةٌ وُسمت سريةً مهنياً بعد أن أُشعر عنها أو عن طلبٍ عليها: كما لو حُذفت، ولا يُقال غيرُ ذلك
        if ($on('record_id') !== '' && ! DocumentPolicy::opensPrivileged($u)
            && isset($once->of('privileged.papers', fn () => Privilege::named())[$on('record_id')])) return '🔒 إشعارٌ عن سجلٍّ لم يعد متاحاً لك';

        // وسجلٌّ أُطفئت قدرةُ وحدته لشركته، أو خرجت شركتُه من شركات قارئه بعد أن أُشعر
        if ($u !== null && ! in_array($on('kind'), self::ABOUT_THEM, true) && self::strayed($u, $on('module'), $on('record_id'), $once)) return '🔒 إشعارٌ عن سجلٍّ لم يعد متاحاً لك';

        return self::withheld($u, $n, $once) ? '🔒 إشعارٌ عن أرقامٍ لم تعد تملك رؤيتَها' : null;
    }

    /** يُسأل عن سجلّات الوحدة في القائمة كلِّها مرّة */
    private static function strayed(User $u, string $module, string $id, Once $once): bool
    {
        if ($id === '' || hub_mod($module) === null) return false;
        $all = $once->of('records', fn () => [])[$module] ?? [];
        [$key, $ids] = in_array($id, $all, true) ? [$module, $all] : ["{$module}:{$id}", [$id]];

        return isset($once->of("strayed.{$u->id}.{$key}", fn () => RecordCompany::strayed($u, $module, $ids))[$id]);
    }

    /** @param mixed $n نموذجٌ أو مصفوفة */
    private static function linkOf(mixed $n): string
    {
        return (string) (is_array($n) ? ($n['link'] ?? '') : ($n->link ?? ''));
    }

    /**
     * ما يلزم `withheld` لدفعةٍ معاً: شركةُ كلِّ خطةٍ وموظفٍ رقميٍّ تسمّيه، باستعلامٍ لكلِّ نوع. وحقُّ القارئ في كلِّ شاشةٍ وشركةٍ يُسأل عنه بعدها مرّة.
     *
     * @param  iterable<mixed>  $all
     */
    public static function together(iterable $all): Once
    {
        $ids = $records = [];
        foreach ($all as $n) {
            [$module, $record] = is_array($n) ? [$n['module'] ?? '', $n['record_id'] ?? ''] : [$n->module ?? '', $n->record_id ?? ''];
            if ($module && $record) $records[(string) $module][] = (string) $record;
            $s = self::screenOf(self::linkOf($n));
            if ($s !== null && isset(self::OWNED[$s['name']])) $ids[$s['name']][] = $s['params']['id'];
        }
        $known = ['records' => $records];
        foreach ($ids as $name => $of) {
            $company = (self::OWNED[$name])::query()->tap(fn ($q) => $q->whereIn('id', array_unique($of)))->pluck('company_id', 'id');
            foreach ($of as $id) $known["{$name}:{$id}"] = $company[$id] ?? null;
        }

        return new Once($known);
    }

    /** أيُحجب نصُّه اليوم؟ إشعارُ أرقامِ شركةٍ يُقرأ ما دام قارئُه يفتح شاشتَها: شركتُه ومبالغُه وتفعيلُها @param Once $once `together` لقائمة */
    public static function withheld(?\App\Models\User $u, mixed $n, Once $once = new Once): bool
    {
        $link = self::linkOf($n);
        // ومطابقةُ المصدر: تسمّي الشركةَ وما اختلف من دفاترها
        if (($path = parse_url($link, PHP_URL_PATH)) && $path === parse_url(route('sources.quality'), PHP_URL_PATH)) {
            parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
            $only = is_string($q['company'] ?? null) ? [$q['company']] : null;
            $area = is_string($q['area'] ?? null) && isset(\App\Support\Sources\MirrorScope::AREAS[$q['area']]) ? $q['area'] : null;

            return $once->of("quality:{$area}:" . implode($only ?? []), fn () => ($area === null ? \App\Support\Sources\MirrorScope::hubCompanies($u, $only) : \App\Support\Sources\MirrorScope::areaCompanies($area, $u, $only)) === []);
        }
        $s = self::screenOf($link);
        // تقريرٌ أُرسل يومَ كان يفتحه، وما قيل لصاحب الجدولة عنه: يُسأل الكتالوجُ عنهما الآن، مرّةً لكلِّ إشعارات الصفحة
        $of = $s['params'] ?? [];
        if ($s === null && $path === parse_url(route('reportcenter.index'), PHP_URL_PATH)) parse_str((string) parse_url($link, PHP_URL_QUERY), $of);
        if (($s === null || $s['name'] === self::REPORT) && is_string($of['report'] ?? null)) {
            return $u === null || ! isset(\App\Support\Reports\ReportCatalogue::readable($u)[$of['report']][is_string($of['company'] ?? null) ? $of['company'] : '']);
        }
        if ($s === null) return false;
        $company = $s['params']['company'] ?? null;
        if (isset(self::OWNED[$s['name']])) {
            $id = $s['params']['id'];
            $company = $once->of("{$s['name']}:{$id}", fn () => (self::OWNED[$s['name']])::query()->whereKey($id)->value('company_id'));
            if ($company === null) return true;

            // وموظفٌ رقميٌّ يُسمّى لمن له شركتُه. ومن رفض شروطَه يبقى يقرأ ما قيل له عنها
            return $once->of("{$s['name']}>{$company}", fn () => ! ($s['name'] === 'plan' ? \App\Support\Insights\Strategy\PlanAccess::mayRead($u, (string) $company)
                : $u !== null && \App\Support\Ai\Workforce\Acting::inCompany($u, (string) $company)));
        }
        // ما كُتب عن الخاصّ من ملفِّ الكيان (نهايةُ ولاية) لمن يقرأ الخاصَّ اليوم
        if ($s['name'] === 'law_entity') return ! in_array($s['params']['id'], $once->of('law.private', fn () => EntityScope::privateIds($u)), true);
        if (str_starts_with($s['name'], 'connect_')) return ! \App\Support\Connect\Life\Keepers::mayRead($u, substr($s['name'], 8), $s['params']['id']);
        if ($s['name'] === 'compliance') return $company !== null && ! isset($once->of('compliance', fn () => \App\Support\Insights\Duties\DutyScreen::companies($u))[$company]);
        // وخبرُ سعر منافسٍ لا يقرؤه من حُجبت عنه أسعارُهم بعد أن أُبلغ
        if ($s['name'] === 'rival' && ! \App\Support\Insights\Strategy\Market\RivalBook::seesPrices($u)) return true;
        if ($s['name'] === 'presence' && hub_field_mode($u, 'websites', 'name') === 'hide') return true;   // يسمّي الموقع
        // وتحسينٌ عُلِّق بسجلٍّ لم يعد يقرؤه، وعمليةٌ لم يعد يقرأ وحدتَها أو حالَها
        if ($s['name'] === 'improvement' && ($u === null || ($i = \App\Models\Strategy\Improvement::query()->find($s['params']['id'])) === null || ! \App\Support\Insights\Strategy\Worth\WorthBook::sees($u, $i))) return true;
        if ($s['name'] === 'process') return $u === null || ! in_array($s['params']['module'], \App\Support\Insights\Strategy\Flow\FlowBook::open($u, (string) $company), true);
        // وما كُتب عن رصيد نقدٍ لا يقرؤه من حُجب عنه رصيدُ البنوك
        if ($s['name'] === 'books' && ! $once->of('cash', fn () => \App\Support\Metrics\Books\Books::seesCash($u)) && \App\Support\Metrics\Books\LedgerEvidence::onCash($s['params'])) return true;

        // «ما تغيّر»: لكلِّ كاشفٍ بابُ مصدره، والشاشةُ كلُّها بأوسع أبوابها
        if ($s['name'] === 'change' || $s['name'] === 'changes') {
            $domain = $s['name'] === 'changes' ? 'change_sales' : \App\Support\Insights\Changes\ChangeCatalogue::domain((string) ($s['params']['what'] ?? ''));

            return $domain === null || \App\Support\Sources\MirrorAudience::companies($domain, $u, $company === null ? null : [$company]) === [];
        }

        // «إلى أين نتجه» شاشةٌ لها بابان: ما كُتب عن النقد لا يُقرأ بباب الموازنة
        $domain = $s['name'] !== 'outlook' ? self::AUDIENCE[$s['name']] : (($s['params']['part'] ?? '') === 'budget' ? 'budget_ahead' : 'cash_ahead');

        return $once->of("{$domain}>{$company}", fn () => \App\Support\Sources\MirrorAudience::companies($domain, $u, $company === null ? null : [$company]) === []);
    }

    /**
     * رابطُ الويب — **الخريطةُ نفسُها التي كان `NotificationController::go` يطبّقها**
     * (سلوكٌ غيرُ متغيّر): وجهةٌ ⇒ `route('m.show', …)`؛ لا وجهةَ ⇒ مركزُ الإشعارات.
     */
    public static function webUrl(HubNotification $n): string
    {
        /*
         * إشعارُ العهدة لمن **لا يملك وحدةَ الأصول** يفتح «عهدتي» لا شاشةَ الوحدة:
         * كان «سُجّلت باسمك عهدة» يقود حاملَها إلى m.show فيصطدم بـ404/403
         * (الجولة 1 · وكيل 10) — الحيازةُ خدمةٌ ذاتيّةٌ سطحُها بوّابةُ الموظّف.
         * من يملك الوحدةَ يبقى على شاشتِها الكاملة.
         */
        if ((string) $n->kind === 'custody'
            && ($u = auth()->user()) && ! hub_can($u, 'assets', 'v')) {
            return route('portal.custody');
        }

        // المتابِع: السؤالُ يفتح «متابعاتي» حيث يُجاب بنقرة، والتصعيدُ يفتح «متابعات فريقي»
        if ((string) $n->kind === 'followup') return route('followups.mine');
        if ((string) $n->kind === 'followup_team') return route('followups.team');
        if ((string) $n->kind === 'exec_brief') return route('ai.brief');

        // رابطٌ داخليٌّ كتبه المُرسل (تنبيهُ شركةٍ أو فترةٍ لا سجلَّ وراءه) — مسارٌ لا نطاق
        if (preg_match('#^/(?![/\\\\])#', (string) $n->link)) return url((string) $n->link);

        // طلبُ موافقةٍ لا تُفتح صفحتُه لقارئه (صاحبُه المقيَّدُ بشركة): يُقرأ نصُّه هنا ولا يُساق إلى «غير موجود»
        if ((string) $n->module === 'approvals' && $n->record_id && ($u = auth()->user())
            && \App\Support\Platform\Approvals\ApprovalLife::opens($u, [(string) $n->record_id]) === []) {
            return route('notifications.index', ['n' => $n->id]);
        }

        return ($n->module && $n->record_id && hub_mod((string) $n->module))
            ? route('m.show', [$n->module, $n->record_id])
            : route('notifications.index');
    }
}
