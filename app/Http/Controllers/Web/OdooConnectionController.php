<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\OdooConnection;
use App\Support\Ops\ConnectionProbe;
use App\Support\Ops\Integrations;
use App\Support\Ops\Odoo;
use App\Support\Platform\Redactor;
use App\Support\Platform\Settings;
use App\Support\Sources\Odoo\ConnectionData;
use App\Support\Sources\Odoo\ConnectionHealth;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\ConnectionTest;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\KeyLife;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\OdooAddress;
use App\Support\Sources\Odoo\PrivateRoute;
use App\Support\Sources\Odoo\SourceStatus;
use App\Support\Sources\RemovedSource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * **خوادم أودو** — إدارة الاتصالات المتعددة من مركز التكاملات.
 *
 * الاتصالُ الافتراضي يبقى في الإعدادات (odoo.*)، وهنا تُدار الخوادمُ
 * الإضافية: بعضُ المشاريع لها أودو خاص. للمالك وحده — كسائر المركز.
 *
 * والرابطُ الجديد يُحكم عليه عند حفظه ({@see OdooAddress}): داخليٌّ بلا إذنٍ يُرفض، وhttp إلى الإنترنت يُرفض.
 * والقائمُ لا يُعاد الحكمُ عليه ما لم يتبدّل. وما يلزمه تأكيدُ الهوية (الإذنُ بوجهةٍ خاصة، ومسحُ ما استُورد)
 * في {@see OdooAccessController}.
 */
class OdooConnectionController extends Controller
{
    public const AUDIT_ADD = 'إضافة اتصال أودو';
    public const AUDIT_EDIT = 'تعديل اتصال أودو';
    public const AUDIT_ON = 'تفعيل اتصال أودو';
    public const AUDIT_OFF = 'تعطيل اتصال أودو';
    public const AUDIT_DELETE = 'حذف اتصال أودو';

    private const DATE_FORGOTTEN = '. ومُحي تاريخُ انتهاء المفتاح السابق: اكتب تاريخَ الجديد إن عرفته';

    /** تفاصيلُ الاتصال: على صفّه، وللافتراضيّ على صفّه المُتبنّى */
    private const DETAILS = ['protocol', 'key_ends_on', 'page_size', 'timeout_seconds'];

    /** الاتصالُ لا يخصّ شركة: قيدُه بلا شركة، لا بالمختارة في أعلى الشاشة فيقرأه مدقّقُها */
    private const NO_COMPANY = ['company_id' => null];

    protected function gate(): void
    {
        abort_unless(hub_is_owner(), 403, 'إدارة اتصالات أودو للمالكين فقط');
    }

    /** و`?allow=` و`?purge=` (معرّفُ خادمٍ أو `default`) يفتحان نموذجَ الإذن أو المسح في بطاقة الاتصال */
    public function index(Request $r)
    {
        $this->gate();
        [$allow, $purge] = [hub_str($r->query('allow')), hub_str($r->query('purge'))];
        // قبل فتح النموذج لا بعد إرساله: ما كُتب فيه لا يضيع بتأكيد الهوية
        if ($allow . $purge !== '' && ($stop = hub_require_stepup())) {
            session()->reflash();   // «حُفظ» و«لم يُحذف» تُقرآن قبل التأكيد

            return $stop;
        }

        $servers = OdooConnection::servers();
        $servers->orderBy('name')->orderBy('id');
        $rows = $servers->get();
        $default = OdooConnection::adopted();

        // خريطة المزيج: كم مشروعاً يستعمل كلَّ اتصال — بمسار JSON الذي يترجمه
        // Laravel لكل محرّك (‏`LIKE` على عمود JSON أصيل يُخطئ على MySQL 8)
        $uses = [];
        foreach ($rows as $c) {
            $uses[$c->id] = $this->projectsUsing($c->id)->count();
        }

        // المشاريع التي اختارت خادماً: اسمُها وخادمُها وعددُ قنواتها
        $names = $rows->pluck('name', 'id');
        $linked = DB::table('projects')->whereNull('deleted_at')
            ->whereNotNull('meta->odoo->conn')->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'meta'])
            ->map(function ($p) use ($names) {
                $o = (array) (json_decode((string) $p->meta, true)['odoo'] ?? []);
                $p->connName = $names[(string) ($o['conn'] ?? '')] ?? 'اتصال محذوف';
                $p->chCount = count((array) ($o['channels'] ?? []));

                return $p;
            });
        $gone = ConnectionPurge::target($purge);

        return view('integrations.odoo', [
            'rows' => $rows, 'default' => $default, 'uses' => $uses, 'linked' => $linked,
            'defaultReady' => Odoo::configured(), 'extended' => OdooConnection::extended(),
            'odooMods' => Integrations::odooModules(),
            // ما يُستورد: الافتراضيُّ أوّلاً ثم الخوادم
            'sources' => SourceStatus::forConnections($default === null ? $rows : $rows->toBase()->prepend($default)),
            'routes' => PrivateRoute::all(), 'allow' => $allow,
            'purge' => $gone === null ? null : ['id' => $purge, 'c' => $gone, 'counts' => ConnectionData::counts($gone->id), 'busy' => MirrorSync::running($gone->id),
                'companies' => self::named(ConnectionPurge::companies($gone->id)), 'projects' => $uses[$gone->id] ?? 0],
            'leftovers' => ConnectionPurge::leftovers(),
            'removed' => self::named(RemovedSource::companies($r->user())),
        ]);
    }

    /** @param list<string> $companyIds @return list<string> أسماؤها بين علامتين */
    private static function named(array $companyIds): array
    {
        return $companyIds === [] ? [] : Company::query()->whereIn('id', $companyIds)->orderBy('name_ar')->orderBy('id')->get(['name_ar', 'name_en'])
            ->map(fn ($c) => '«' . trim((string) ($c->name_ar ?: $c->name_en)) . '»')->all();
    }

    public function store(Request $r): RedirectResponse
    {
        $this->gate();
        $d = $this->validated($r);
        $ask = $this->judged('', $d['url'], '', $r->boolean('private'));

        $c = OdooConnection::create([
            'name' => $d['name'], 'url' => $d['url'], 'db' => $d['db'],
            'username' => $d['username'], 'key_cipher' => $d['key'],
            'notes' => $d['notes'] ?? null, 'active' => true,
        ] + $this->details($d));
        hub_audit(self::AUDIT_ADD, 'settings', null, $c->name . ' — ' . OdooAddress::audited($c->url), self::NO_COMPANY);
        if ($ask) return $this->asked($c->id, $c->url, 'أُضيف اتصال «' . $c->name . '»');

        return back()->with('ok', 'أُضيف اتصال «' . $c->name . '» — اختبره الآن قبل ربط أي مشروع به')
            ->with('warn', OdooAddress::inClear($c->id, $c->url));
    }

    public function update(Request $r, string $id): RedirectResponse
    {
        $this->gate();
        $c = OdooConnection::servers()->findOrFail($id);
        $d = $this->validated($r, $c);
        $ask = $this->judged($c->id, $d['url'], (string) $c->url, $r->boolean('private'));
        $newKey = filled($d['key'] ?? null);
        if (! $newKey && ($why = Odoo::for($c)->needsKey($d['url'])) !== null) throw ValidationException::withMessages(['key' => $why]);

        $ended = $c->key_ends_on;
        $moved = ! OdooAddress::same((string) $c->url, $d['url']) || $c->db !== $d['db'];
        $c->fill(['name' => $d['name'], 'url' => $d['url'], 'db' => $d['db'],
            'username' => $d['username'], 'notes' => $d['notes'] ?? null] + $this->details($d));
        $credChanged = $newKey || $c->isDirty(['url', 'db', 'username', 'protocol']);
        $told = self::changes($c, $newKey);
        // مفتاحٌ فارغ عند التعديل = الإبقاء على المخزون — نمط حقول pass في الإعدادات
        if ($newKey) $c->key_cipher = $d['key'];
        // ولا نسفَ يدوياً: بصمةُ الاعتماد في مفاتيح الكاش تُدوّرها كلَّها تلقائياً
        if ($credChanged) $c->fill(['last_ok_at' => null, 'last_version' => null] + (OdooConnection::extended() ? ConnectionHealth::BLANK : []));

        // خادمٌ أو قاعدةٌ أخرى: معرّفاتُها لسجلاتٍ أخرى، فما استُورد من القديم يخرج من الأرقام
        $retired = $moved && MirrorSync::hasData($c->id);
        if (! $retired) $c->save();
        elseif (! MirrorSync::moveSource($c)) {
            return back()->withErrors(['conn' => 'استيرادٌ جارٍ من «' . $c->getOriginal('name') . '» — أعد الحفظ بعد انتهائه (دقائق)']);
        }
        $closed = PrivateRoute::dropUnless($c->id, $c->url);
        if ($retired) $told['after']['mirror'] = 'retired';
        if ($closed) $told['after']['route'] = 'أُغلق إذنُ الوجهة الخاصة';
        hub_audit(self::AUDIT_EDIT, 'settings', null, $c->name, self::NO_COMPANY + $told);
        KeyLife::settle($c);

        $say = 'حُفظ اتصال «' . $c->name . '»'
            . ($credChanged ? ' — تغيّرت بياناتُ الدخول فأعد اختباره' : '')
            . ($newKey && $ended !== null && $c->key_ends_on === null ? self::DATE_FORGOTTEN : '')
            . ($retired ? '. وتبدّل الخادمُ أو القاعدة، فخرج ما استُورد من الأرقام وأُلغي ربطُ شركاته — أعد اكتشافها' : '')
            . ($closed ? '. وسقط إذنُ الوجهة الخاصة بتبدّل العنوان' : '');
        if ($ask) return $this->asked($c->id, $c->url, $say);

        return back()->with('ok', $say)->with('warn', OdooAddress::inClear($c->id, $c->url));
    }

    public function toggle(string $id): RedirectResponse
    {
        $this->gate();
        $c = OdooConnection::servers()->findOrFail($id);
        $c->active = ! $c->active;
        $c->save();
        hub_audit($c->active ? self::AUDIT_ON : self::AUDIT_OFF, 'settings', null, $c->name, self::NO_COMPANY);

        return back()->with('ok', ($c->active ? 'فُعّل' : 'عُطّل') . ' اتصال «' . $c->name . '»'
            . ($c->active ? '' : ' — المشاريع المرتبطة به سترى سببَ التعطّل لا أرقاماً، ولا يُستورد منه شيءٌ حتى يُفعّل'));
    }

    /**
     * (WP-9.4 · §7.10) اختبارُ اتصالٍ — **على الفاحص الواحد** `ConnectionProbe`، ومعه سؤالُ أودو عمّا يملكه المفتاح.
     *
     * كان هنا فاحصٌ وفي شاشة الإعدادات فاحصٌ آخر لاتصالٍ من الطبيعة نفسِها،
     * وكلاهما يعيد `$e->getMessage()` خاماً إلى الشاشة. الرسالةُ الآن مطموسةٌ
     * بالمُطهِّر ومعها زمنُ الاستجابة، والشكلُ واحدٌ للشاشتين.
     */
    public function test(string $id): RedirectResponse
    {
        $this->gate();
        $c = OdooConnection::servers()->findOrFail($id);
        [$res, $warn] = ConnectionTest::run($c);
        // الفشل لا يمسّ آخر نجاحٍ مسجَّل — التاريخ يبقى صادقاً
        if ($res['up'] !== true) return back()->withErrors(['conn' => 'اختبار «' . $c->name . '» — ' . ConnectionProbe::line($res)]);

        return back()->with('ok', '«' . $c->name . '» — ' . ConnectionProbe::line($res))->with('warn', $warn);
    }

    public function destroy(string $id): RedirectResponse
    {
        $this->gate();
        $c = OdooConnection::servers()->findOrFail($id);
        $r = MirrorSync::locked($c->id, 60, function () use ($c) {
            if (ConnectionData::any($c->id)) return ['status' => 'data'];
            $c->delete();
            PrivateRoute::drop($c->id);
            hub_audit(self::AUDIT_DELETE, 'settings', null, $c->name, self::NO_COMPANY);

            return ['status' => 'done'];
        });
        if ($r['status'] === 'busy') return back()->withErrors(['conn' => 'استيرادٌ جارٍ من «' . $c->name . '» الآن — لم يُحذف. أعد المحاولة بعد انتهائه (دقائق)']);
        if ($r['status'] === 'data') {
            $has = [];
            foreach (ConnectionData::counts($c->id) as $what => $n) $has[] = $what . ': ' . number_format($n);

            return redirect()->route('integrations.odoo', OdooConnection::extended() ? ['purge' => $c->id] : [])->withErrors(['conn' => 'لم يُحذف «' . $c->name . '»: فيه بياناتٌ مستوردة (' . implode('، ', $has) . '). '
                . (OdooConnection::extended() ? 'امسحها بخطوتها الصريحة، أو عطّل الاتصال فيقف الاستيرادُ وتبقى محفوظة.' : 'عطّله الآن، والمسحُ متاحٌ بعد تشغيل هجرات القاعدة.')]);
        }
        $n = $this->projectsUsing($c->id)->count();

        return back()->with('ok', 'حُذف اتصال «' . $c->name . '»'
            . ($n ? '. المشاريع التي كانت تستعمله: ' . $n . '، وسترى «اتصال محذوف» حتى تختار لها غيرَه' : ''));
    }

    /**
     * **إدارةُ الاتصال الافتراضي من هنا أيضاً** — كان موزَّعاً: الخوادمُ
     * الإضافية في هذه الشاشة والافتراضيُّ في الإعدادات، فيتنقّل المرءُ بينهما
     * ويظنّهما شيئين. المفاتيحُ هي نفسُها (`odoo.*`) تُكتب من البابين،
     * وشاشةُ الإعدادات تبقى كما هي — إضافةٌ لا كسر.
     *
     * وتفاصيلُه (البروتوكولُ وانتهاءُ المفتاح وما يخصّ الاستيراد) على صفّه المُتبنّى ({@see DefaultConnection}).
     */
    public function defaults(Request $r): RedirectResponse
    {
        $this->gate();
        $row = DefaultConnection::adopt();
        $d = $this->validated($r, $row, false);
        $ask = $this->judged('default', $d['url'], DefaultConnection::lastUrl(), $r->boolean('private'));
        $newKey = filled($d['key'] ?? null);
        if (! $newKey && ($why = Odoo::for(null)->needsKey($d['url'], DefaultConnection::lastUrl())) !== null) throw ValidationException::withMessages(['key' => $why]);

        $ended = $row?->key_ends_on;
        $retired = $row !== null && DefaultConnection::moved($row, $d) && ConnectionData::any($row->id);
        if ($retired && MirrorSync::running($row->id)) {
            return back()->withErrors(['odoo' => 'استيرادٌ جارٍ من الاتصال الافتراضي — أعد الحفظ بعد انتهائه (دقائق)']);
        }
        $route = PrivateRoute::of('default');

        // الطلبُ والحفظُ معاً: الكاتبُ لا يقبل عنواناً داخليّاً بلا طلبٍ مسجَّلٍ له، وحفظٌ فشل لا يترك طلباً ولا يُسقط إذناً
        DB::transaction(function () use ($d, $ask, $newKey) {
            if ($ask) PrivateRoute::ask('default', $d['url']);
            // (WP-9.2) على الكاتب الواحد — والإبطالُ عنده (كاشُ أودو نفسُه يتدوّر
            // ببصمة الاعتماد في مفتاحه، فلا نسفَ يدويّاً له)
            Settings::batch('odoo', function () use ($d, $newKey) {
                Settings::put('odoo.url', $d['url'], 'odoo');
                Settings::put('odoo.db', $d['db'], 'odoo');
                Settings::put('odoo.user', $d['username'], 'odoo');
                // مفتاحٌ فارغ يُبقي المخزون — والمكتوب يُشفَّر عند الكاتب كما من شاشة الإعدادات
                if ($newKey) Settings::put('odoo.key', $d['key'], 'odoo');
            }, ['name' => 'odoo.* — من مركز التكاملات', 'writes' => $newKey ? ['odoo.key'] : []]);
        });

        $row = DefaultConnection::adopt()?->fresh();
        if ($row !== null) {
            $row->fill($this->details($d));
            $told = self::changes($row, false);
            if ($row->isDirty('protocol')) $row->fill(['last_ok_at' => null, 'last_version' => null] + ConnectionHealth::BLANK);
            if ($row->isDirty()) $row->save();
            if ($told !== []) hub_audit(self::AUDIT_EDIT, 'settings', null, $row->name, self::NO_COMPANY + $told);
            KeyLife::settle($row);
        }
        $say = 'حُفظ الاتصال الافتراضي'
            . ($newKey && $ended !== null && $row?->key_ends_on === null ? self::DATE_FORGOTTEN : '')
            . ($retired ? '. وتبدّل الخادمُ أو القاعدة، فخرج ما استُورد من الأرقام وأُلغي ربطُ شركاته — أعد اكتشافها' : '')
            . ($route?->allowed_at !== null && PrivateRoute::about('default', $d['url'])?->allowed_at === null ? '. وسقط إذنُ الوجهة الخاصة بتبدّل العنوان' : '');
        if ($ask) return $this->asked('default', $d['url'], $say);

        return back()->with('ok', $say . ' — اختبره الآن')->with('warn', OdooAddress::inClear('default', $d['url']));
    }

    /** المشاريع التي تختار هذا الاتصال في meta['odoo']['conn'] */
    protected function projectsUsing(string $connId)
    {
        // **مسارُ JSON لا `LIKE` على النصّ**: MySQL 8 يخزّن `json` أصيلاً ويُطبّعه
        // (‏`"conn": "…"` بمسافةٍ بعد النقطتين) فلا يُطابق النمطُ الحرفيّ أبداً —
        // فالعدُّ صفرٌ دائماً وحذفُ اتصالٍ مستعمَل يمرّ بلا تحذير. ومسارُ JSON
        // يُترجمه Laravel لكل محرّك.
        return DB::table('projects')->whereNull('deleted_at')
            ->where('meta->odoo->conn', $connId);
    }

    /* ───────────── ما يشترك فيه الحفظُ من الأبواب الثلاثة ───────────── */

    /**
     * @param  ?OdooConnection  $c  المعدَّل، وnull لجديد
     * @param  bool  $named  خادمٌ باسمٍ وملاحظات، لا الاتصالُ الافتراضي
     * @return array<string, mixed>
     */
    private function validated(Request $r, ?OdooConnection $c = null, bool $named = true): array
    {
        $rules = [
            'url' => ['required', 'url', 'max:300'],
            'db' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'max:200'],
            'key' => [$named && $c === null ? 'required' : 'nullable', 'string', 'max:500'],
        ] + ($named ? ['name' => ['required', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:2000']] : [])
          + (OdooConnection::extended() ? [
            'protocol' => ['nullable', Rule::in(array_keys(Odoo::PROTOCOLS))],
            'page_size' => ['nullable', 'integer', 'between:' . implode(',', MirrorSync::PAGE_RANGE)],
            'timeout_seconds' => ['nullable', 'integer', 'between:' . implode(',', MirrorSync::TIMEOUT_RANGE)],
            'key_ends_on' => ['nullable', 'date_format:Y-m-d', 'before:' . now()->addYears(KeyLife::LONGEST_YEARS)->toDateString()],
        ] : []);
        $input = $r->all();
        // حفظٌ رُدّ يعيد ما كُتب إلى النموذج عبر الجلسة: المفتاحُ لا يُكتب فيها
        $r->request->remove('key');
        $d = Validator::make($input, $rules, ['key_ends_on.before' => 'تاريخُ انتهاء المفتاح أبعدُ من عشر سنوات — راجعه'],
            ['name' => 'اسم الاتصال', 'url' => 'رابط الخادم', 'db' => 'اسم القاعدة', 'username' => 'مستخدم القراءة', 'key' => 'مفتاح API', 'notes' => 'الملاحظات',
                'protocol' => 'البروتوكول', 'page_size' => 'حجم الصفحة', 'timeout_seconds' => 'المهلة', 'key_ends_on' => 'تاريخ انتهاء المفتاح'])->validate();

        // تاريخٌ مضى لمفتاحٍ جديدٍ أو لتاريخٍ جديدٍ خطأُ كتابة. والقائمُ الذي مضى لا يمنع حفظَ ما سواه
        [$ends, $old] = [$d['key_ends_on'] ?? null, $c?->key_ends_on?->toDateString()];
        if ($ends !== null && $ends <= now()->toDateString() && (filled($d['key'] ?? null) || $ends !== $old)) {
            throw ValidationException::withMessages(['key_ends_on' => 'تاريخُ انتهاء المفتاح مضى أو هو اليوم. اكتب تاريخَ المفتاح الذي تحفظه الآن، أو اتركه فارغاً']);
        }
        // وتاريخٌ كُتب للمفتاح السابق لا يبقى للجديد، ولو أعاده النموذجُ كما عرضه
        if (filled($d['key'] ?? null) && $old !== null && ($ends ?? $old) === $old) $d['key_ends_on'] = null;

        return $d;
    }

    /** ما أُرسل من التفاصيل وحدَه: حقلٌ لم يُعرض يبقى على حاله. وJSON-RPC يُحفظ فراغاً كما في الصفوف القائمة @param array<string, mixed> $d @return array<string, mixed> */
    private function details(array $d): array
    {
        if (! OdooConnection::extended()) return [];
        $out = array_intersect_key($d, array_flip(self::DETAILS));
        if (($out['protocol'] ?? null) === Odoo::RPC) $out['protocol'] = null;

        return $out;
    }

    /**
     * يحكم على الرابط عند الإنشاء وعند تبدّله.
     *
     * @param  string  $was  رابطُه الآن، وفارغٌ للجديد
     * @param  bool  $private  قال المالكُ إن الخادم داخل شبكةٍ خاصة
     * @return bool يُسجَّل طلبُ إذنٍ لوجهته بعد الحفظ
     */
    private function judged(string $connectionId, string $url, string $was, bool $private): bool
    {
        $same = $was !== '' && OdooAddress::same($url, $was);
        $why = match (true) {
            ! $private => OdooAddress::whyNotSave($connectionId, $url, $was),
            // عنوانٌ لم يتبدّل لا يُعاد الحكمُ عليه، ويُسأل وحدَه: أيصحّ أن يُؤذن بوجهته؟
            default => ($same ? null : OdooAddress::refusal($url, true)) ?? (($no = PrivateRoute::whyNotAsk($url)) === null ? null : 'لا يُسجَّل طلبُ إذنٍ لهذا الخادم: ' . $no),
        };
        if ($why !== null) throw ValidationException::withMessages(['url' => $why]);

        return $private && PrivateRoute::about($connectionId, $url) === null;
    }

    /** حُفظ العنوانُ وسُجّلت وجهتُه بلا إذن: يُعرض على المالك ليأذن بها */
    private function asked(string $id, string $url, string $say): RedirectResponse
    {
        if (PrivateRoute::about($id, $url) === null) PrivateRoute::ask($id, $url);

        return redirect()->route('integrations.odoo', ['allow' => $id])->with('ok', $say . '. ولا يُنادى خادمُه حتى تأذن بوجهته');
    }

    /** ما تبدّل، لمن يقرأ السجلَّ وليس مالكاً: القاعدةُ والمستخدمُ بصمةٌ كالأسرار، والمفتاحُ يُقال إنه بُدّل @return array<string, array<string, mixed>> */
    private static function changes(OdooConnection $c, bool $newKey): array
    {
        $before = $after = [];
        foreach (['name', 'url', 'db', 'username', ...self::DETAILS] as $f) {
            if (! $c->isDirty($f)) continue;
            $say = fn (mixed $v) => match (true) {
                $v === null => null,
                $f === 'url' => OdooAddress::audited((string) $v),
                $f === 'db' || $f === 'username' => Redactor::fingerprint((string) $v),
                $f === 'key_ends_on' => substr((string) $v, 0, 10),
                default => (string) $v,
            };
            [$before[$f], $after[$f]] = [$say($c->getRawOriginal($f)), $say($c->getAttributes()[$f] ?? null)];
        }
        if ($newKey) $after['key'] = 'بُدّل';

        return array_filter(['before' => $before, 'after' => $after]);
    }
}
