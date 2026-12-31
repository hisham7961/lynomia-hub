<?php

namespace App\Support\Ops;

use App\Casts\EncryptedOrPlain;
use App\Models\OdooConnection;
use App\Support\Sources\Odoo\ConnectionHealth;
use App\Support\Sources\Odoo\MethodAllowlist;
use App\Support\Sources\Odoo\OdooAddress;
use App\Support\Sources\Odoo\OdooFailure;
use App\Support\Sources\Odoo\OdooValue;
use Brick\Math\BigDecimal;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * عميل أودو للعرض فقط — بلا أي اعتماديات، وببروتوكولٍ من اثنين لكلِّ اتصال: JSON-RPC (وهو ما كان)،
 * وJSON-2 لأودو 19 وما بعده. الاستعلامُ واحدٌ والنتيجةُ واحدة، ولا يعرف المستدعي أيَّهما يُستعمل.
 *
 * **اتصالاتٌ متعددة**: الاتصالُ الافتراضي من الإعدادات
 * (odoo.url · odoo.db · odoo.user · odoo.key — تُقرأ هنا وحدها، يحرسها
 * اختبارُ مصدر)، وخوادمُ إضافية من جدول `odoo_connections` — فبعضُ
 * المشاريع لها أودو خاص. `Odoo::for($id)` يعطيك نسخةً لاتصالٍ بعينه،
 * و`Odoo::forRow($row)` يقرأ اختيارَ السجل من `meta['odoo']['conn']`.
 *
 * **اتصالٌ محذوفٌ أو معطّل لا يسقط صامتاً إلى خادمٍ آخر** — يعود نسخةً
 * «ميتة» خطؤها ظاهرٌ في كل شاشة: أرقامُ شركةٍ أخرى أخطرُ من لا أرقام.
 *
 * كل الاستدعاءات قراءة — يفرضها `MethodAllowlist` قبل فتح الاتصال، لا وعدُ توثيق.
 * وكلُّ عطلٍ يخرج `OdooFailure` بنوعه: ما لم يُقرأ ليس صفراً.
 * والمستوردُ (`App\Support\Sources\Odoo`) يستعمل هذا العميلَ نفسَه.
 * ومفاتيحُ الكاش تحمل معرّفَ الاتصال: لا تسرّبَ أرقامٍ بين خادمين.
 *
 * الأصل (JSON-2): premier-dash bcbd06372 backend/app/Domain/Odoo/Wire/{Json2Wire,JsonRpcWire,VersionQuestion}.php
 */
class Odoo
{
    /** بروتوكولا القراءة كما يُخزَّنان على صفّ الاتصال. والفارغُ هو الأوّل، فالقائمُ يبقى كما كان */
    public const RPC = 'json_rpc';
    public const JSON2 = 'json_2';
    public const PROTOCOLS = [self::RPC => 'JSON-RPC (الافتراضي)', self::JSON2 => 'JSON-2 (أودو 19 وما بعده)'];

    private const USER_AGENT = 'LynomiaHub/1.0 (read-only)';

    /** أكبرُ ردٍّ يُقرأ بالبايت. أكبرُ صفحةِ استيرادٍ ألفُ سجلّ، ولا يبلغ السجلُّ منها 16 كيلوبايت */
    private const MAX_REPLY = 16 * 1024 * 1024;

    /** أسماءُ ما يُرسل بموضعه في JSON-RPC: JSON-2 لا يعرف إلا الأسماء */
    private const NAMES = [
        'search' => ['domain'], 'search_read' => ['domain', 'fields'], 'search_count' => ['domain'], 'name_search' => ['name'],
        'read' => ['ids', 'fields'], 'fields_get' => ['allfields', 'attributes'],
        'read_group' => ['domain', 'fields', 'groupby'], 'formatted_read_group' => ['domain', 'groupby', 'aggregates'],
        'has_access' => ['ids', 'operation'], 'check_access_rights' => ['operation', 'raise_exception'], 'context_get' => [],
    ];

    protected function __construct(
        protected string $connId,
        protected string $connName,
        protected string $url,
        protected string $db,
        protected string $user,
        #[\SensitiveParameter] protected string $key,
        protected ?string $err = null,
    ) {}

    /** صفُّ الاتصال بتفاصيله، ولاتصال الإعدادات صفُّه المُتبنّى يُقرأ عند أوّل حاجة. false = لم يُسأل بعد */
    private OdooConnection|false|null $row = false;

    /**
     * قاطعٌ داخل النسخة الواحدة: أول فشل اتصالٍ (خادمٌ لا يستجيب) يوسم الاتصال
     * «ساقطاً» فتُرفض بقيةُ النداءات فوراً بلا شبكة. البطاقة تُنشئ نسخةً واحدة ثم
     * تدور على القنوات عليها — فخادمٌ ميتٌ يحجب العاملَ مرةً واحدة لا مرةً لكل قناة.
     */
    protected ?string $down = null;

    protected int $timeout = 12;

    /* ───────────── المصانع ───────────── */

    /** نسخة لاتصال: null أو 'default' = الافتراضي من الإعدادات، وإلا معرّف صف */
    public static function for(OdooConnection|string|null $conn = null): self
    {
        if ($conn instanceof OdooConnection) {
            return self::fromRow($conn);
        }
        if ($conn === null || $conn === '' || $conn === 'default') {
            // `setting` يعيد فراغاً حين لا يُفكّ التشفير — فيُسأل الصفُّ الخامّ كي لا يُقال «ناقص»
            $raw = (string) setting('odoo.key') === '' ? (Cache::get('settings:all')['odoo.key'] ?? null) : null;
            $locked = is_string($raw) && str_starts_with($raw, 'enc:') && EncryptedOrPlain::locked(substr($raw, 4));

            return new self('default', 'الافتراضي',
                (string) setting('odoo.url'), (string) setting('odoo.db'),
                (string) setting('odoo.user'), (string) setting('odoo.key'),
                $locked ? self::lockedMessage('الافتراضي') : null);
        }

        $row = OdooConnection::find($conn);
        if (! $row) {
            return new self((string) $conn, 'اتصال محذوف', '', '', '', '',
                'اتصال أودو المحدد لهذا السجل محذوف — اختر اتصالاً آخر من شاشة التخصيص');
        }
        if (! $row->active) {
            return new self($row->id, (string) $row->name, '', '', '', '',
                'اتصال أودو «' . $row->name . '» معطّل — فعّله من مركز التكاملات أو اختر غيره');
        }

        return self::fromRow($row);
    }

    protected static function fromRow(OdooConnection $row): self
    {
        if ($row->fromSettings()) {
            // صفُّ الاتصال الافتراضيّ في المرآة: بياناتُ دخوله من الإعدادات كما هي الآن، لا نسخةٌ منها
            $self = self::for(null);
            $self->row = $row;

            return $self;
        }
        $locked = EncryptedOrPlain::locked($row->key_cipher);
        $self = new self($row->id, (string) $row->name, (string) $row->url,
            (string) $row->db, (string) $row->username, $locked ? '' : (string) $row->key_cipher,
            $locked ? self::lockedMessage((string) $row->name) : null);
        $self->row = $row;

        return $self;
    }

    protected static function lockedMessage(string $name): string
    {
        return 'تعذّر فكُّ تشفير مفتاح أودو «' . $name . '» (تبدّل مفتاحُ التطبيق) — أعد إدخال المفتاح من مركز التكاملات';
    }

    /** نسخةٌ بمهلةِ قراءةٍ أطول — للاستيراد وحده؛ الشاشاتُ تبقى على المهلة القصيرة */
    public function patient(int $seconds): self
    {
        $c = clone $this;
        $c->timeout = $seconds;

        return $c;
    }

    /**
     * الشريكُ المقرونُ بالسجل **على خادمه**: رقمُ الشريك لا معنى له على خادمٍ آخر.
     * والقديمُ بلا وسمٍ يُقبل حتى يُبدَّل الخادم (وعندها يوسمه `rememberConn`).
     *
     * @return array{id: int, elsewhere: bool}
     */
    public static function partnerOf($row): array
    {
        $meta = (array) ($row->meta ?? []);
        $pid = (int) ($meta['odoo_partner_id'] ?? 0);
        $here = $meta['odoo']['conn'] ?? 'default';
        $elsewhere = $pid > 0 && isset($meta['odoo_partner_conn']) && $meta['odoo_partner_conn'] !== $here;

        return ['id' => $elsewhere ? 0 : $pid, 'elsewhere' => $elsewhere];
    }

    /** يوسم الشريكَ والقنواتِ بلا وسمٍ بخادمها الحالي — يُستدعى قبل تبديل الخادم */
    public static function rememberConn(array $meta): array
    {
        $here = $meta['odoo']['conn'] ?? 'default';
        if (! empty($meta['odoo_partner_id'])) $meta['odoo_partner_conn'] ??= $here;
        foreach ((array) ($meta['odoo']['channels'] ?? []) as $i => $c) $meta['odoo']['channels'][$i]['conn'] = $c['conn'] ?? $here;

        return $meta;
    }

    /** نسخة لسجلٍّ بحسب اختياره المخزَّن في meta['odoo']['conn'] */
    public static function forRow($row): self
    {
        $meta = (array) ($row->meta ?? []);

        return self::for($meta['odoo']['conn'] ?? null);
    }

    /** قائمة الاتصالات للاختيار: الافتراضي + الصفوف النشطة */
    public static function connections(): array
    {
        $out = [[
            'id' => 'default', 'name' => 'الافتراضي — من الإعدادات',
            'ready' => self::for(null)->ready(),
        ]];
        foreach (OdooConnection::servers()->where('active', true)->orderBy('name')->orderBy('id')->get() as $c) {
            $out[] = ['id' => $c->id, 'name' => (string) $c->name, 'ready' => true];
        }

        return $out;
    }

    /* ───────────── هوية النسخة ───────────── */

    public function id(): string { return $this->connId; }

    public function label(): string { return $this->connName; }

    /** سببُ موت النسخة إن ماتت — يُعرض في الشاشات بدل الصمت */
    public function error(): ?string { return $this->err; }

    /** للعرض الإداري: الرابط والقاعدة والمستخدم — فلا تقرأ الشاشاتُ الإعداداتِ رأساً */
    public function host(): string { return $this->url; }

    public function database(): string { return $this->db; }

    /** مفتاحُ الاتصال الافتراضي كما هو محفوظ، ليُعرف أتبدّل */
    public static function storedKey(): string
    {
        return (string) setting('odoo.key', '');
    }

    public function account(): string { return $this->user; }

    public function protocol(): string
    {
        if ($this->row === false) $this->row = $this->connId === 'default' ? OdooConnection::adopted() : null;

        return $this->row?->protocol === self::JSON2 ? self::JSON2 : self::RPC;
    }

    /** ما يُقال حين يُبدَّل الخادمُ بلا مفتاحٍ يُكتب معه */
    public const KEY_OF_ANOTHER = 'تبدّل الخادم، والمفتاحُ المحفوظ للخادم السابق ولا يُرسل إلى غيره. اكتب مفتاحَ الخادم الجديد مع رابطه';

    /**
     * **المفتاحُ المحفوظ لخادمه وحدَه.** كان يكفي تبديلُ الرابط وضغطةُ «اختبر» ليصل المفتاحُ إلى خادمٍ يختاره من بدّله.
     *
     * @param  ?string  $was  خادمُ المفتاح المحفوظ، وnull = رابطُ هذا الاتصال الآن
     * @return ?string لماذا لا يُحفظ هذا الرابطُ بلا مفتاحٍ يُكتب معه؟ null = الخادمُ نفسُه، أو لا مفتاحَ محفوظاً
     */
    public function needsKey(string $url, ?string $was = null): ?string
    {
        // ومفتاحٌ محفوظٌ لا يُفكّ الآن قد يُفكّ غداً (`APP_PREVIOUS_KEYS`)
        if ($this->key === '' && $this->err === null) return null;

        return self::sameServer($was ?? $this->url, $url) ? null : self::KEY_OF_ANOTHER;
    }

    /** المضيفُ والمنفذُ والمسارُ أنفسُها. ومن http إلى https على المضيف نفسِه ليس خادماً آخر، ولو كان على منفذ أودو (8069) */
    private static function sameServer(string $from, string $to): bool
    {
        $of = function (string $url): array {
            $p = parse_url(trim($url)) ?: [];
            $scheme = strtolower((string) ($p['scheme'] ?? ''));

            return ['at' => $scheme . ':' . ($p['port'] ?? ($scheme === 'https' ? 443 : 80)), 'host' => strtolower((string) ($p['host'] ?? '')), 'path' => rtrim((string) ($p['path'] ?? ''), '/')]
                + array_intersect_key($p, array_flip(['user', 'pass', 'query', 'fragment']));
        };
        [$a, $b] = [$of($from), $of($to)];
        if (str_starts_with($a['at'], 'http:') && $b['at'] === 'https:443') $a['at'] = $b['at'];

        return $a['host'] !== '' && $a === $b;
    }

    /** ما يُقال حين يُخاطَب أودو بلا تشفيرٍ عبر الإنترنت */
    public const KEY_IN_CLEAR = 'الرابطُ http:// بلا تشفير إلى خادمٍ على الإنترنت: مفتاحُ API واسمُ المستخدم يسافران مكشوفَين '
        . 'مع كلِّ نداء. فعّل https على الخادم وغيّر الرابط، ثم أبطِل المفتاحَ من أودو وأصدِر غيرَه.';

    /**
     * **تحذيرُ المفتاح المكشوف** — نصُّه، أو `null` لرابطٍ مشفَّرٍ أو داخليّ. تحذيرٌ لا قطع:
     * الاتصالُ القائمُ يبقى يعمل حتى يُصلحه صاحبُه.
     *
     * ولا يُحَلّ اسمٌ هنا (الشاشةُ تسأل عن كلِّ صفّ): الداخليُّ ما كُتب عنواناً غيرَ عامّ أو اسماً
     * محليّاً، وما عداه إنترنت. ولاتصالٍ بعينه يُسأل {@see OdooAddress::inClear()}: يعرف ما أُذن بوجهته الخاصة.
     */
    public static function clearKeyWarning(?string $url): ?string
    {
        $p = parse_url(trim((string) $url));
        if (! is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'http') return null;
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[].'));
        if ($host === '') return null;

        $inside = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? ! \App\Support\Security\PublicAddress::is($host)
            : ! str_contains($host, '.') || preg_match('/\.(localhost|internal|local|lan)$/', $host) === 1;

        return $inside ? null : self::KEY_IN_CLEAR;
    }

    /** جاهزة للنداء؟ الحقول الأربعة مكتملة ولا خطأ */
    public function ready(): bool
    {
        return $this->err === null
            && $this->url !== '' && $this->db !== '' && $this->user !== '' && $this->key !== '';
    }

    /** لم تُكتب بياناتُه كلُّها، أو فُرّغت. وما كُتب ولا يُقرأ (مفتاحٌ لا يُفكّ) ليس فراغاً، بل عطلٌ له سببُه */
    public function incomplete(): bool
    {
        return $this->err === null && ! $this->ready();
    }

    /**
     * مفتاح كاش يحمل معرّفَ الاتصال **وبصمةَ اعتماده**: تعديلُ بيانات اتصالٍ
     * (توجيهُه لخادمٍ آخر أو تدويرُ مفتاحه) يُدوّر كلَّ مفاتيحه تلقائياً —
     * كان نسفُ `uid` وحده يترك opts/stats/chan تخدم بياناتِ الخادم القديم
     * حتى عشر دقائق. عامٌّ لأن الاختبارات تُثبت العزل به.
     */
    public function cacheKey(string $suffix): string
    {
        $fp = substr(sha1($this->url . '|' . $this->db . '|' . $this->user . '|' . $this->key), 0, 8);

        return 'odoo:' . $this->connId . ':' . $fp . ':' . $suffix;
    }

    /* ───────────── النداء ───────────── */

    /**
     * طلبٌ واحدٌ إلى خادم الاتصال: الحارسُ والعنوانُ المثبَّت والقاطعُ هنا وحدَها، أيّاً كان البروتوكول.
     *
     * @param  array<string, mixed>|null  $json  جسمُ الطلب، وnull = GET
     * @param  array<string, string>  $headers
     * @return array{0: Response, 1: int} الردُّ وزمنُه بالمللي ثانية
     */
    private function send(string $path, #[\SensitiveParameter] ?array $json, #[\SensitiveParameter] array $headers = []): array
    {
        if (! $this->ready()) {
            throw new OdooFailure(OdooFailure::CONFIG, $this->err ?? 'بيانات الاتصال بأودو ناقصة');
        }
        // القاطع مفتوح: سقط الاتصال في نداءٍ سابقٍ لهذه النسخة — لا نلمس الشبكة ثانيةً
        if ($this->down !== null) {
            throw new OdooFailure(OdooFailure::TRANSPORT, $this->down);
        }

        // بوابة SSRF عند النداء نفسه لا وقت الحفظ وحده: رابطٌ عامٌّ يُبدّله DNS
        // متقلّبٌ إلى داخليٍّ (169.254.169.254/127.0.0.1) وقت النداء، أو يردّ 302
        // نحو الداخل فيُتّبع. نُعيد الفحص، ونثبّت العنوان (CURLOPT_RESOLVE) على ما
        // أجازه الحارس، ولا نتّبع إعادة التوجيه — كنمط مسبار Uptime. ولا وسيطَ من بيئة
        // الخادم (`proxy`): الوسيطُ يحلّ الاسمَ بنفسه، فيصير العنوانُ المفحوصُ غيرَ المستعمل.
        $way = OdooAddress::way($this->connId, $this->url);
        if (! $way['ok']) {
            $this->down = 'رابط أودو مرفوض: ' . $way['why'];
            throw new OdooFailure(OdooFailure::TRANSPORT, $this->down);
        }
        $url = OdooAddress::at($this->url, $path);
        // ردٌّ بلا سقفٍ يملأ الذاكرةَ فتسقط العمليّةُ بلا سبب. ويُعدّ ما فُكّ ضغطُه، ويُوقَف وهو يصل
        $into = fopen('php://temp', 'w+');
        $fits = static function () use ($into): void {
            if ((fstat($into)['size'] ?? 0) > self::MAX_REPLY) {
                throw new OdooFailure(OdooFailure::REJECTED, 'ردُّ أودو أكبرُ من ' . intdiv(self::MAX_REPLY, 1024 * 1024) . ' ميغابايت، فأُوقف ولم يُقرأ منه شيء. إن كان في الاستيراد فقلّل «سجلاتٌ في الصفحة» في هذا الاتصال');
            }
        };
        // (WP-2.6) مدّةُ النداء تُقاس هنا وتُكتب مع النبضة — بطاقةُ الاعتمادية في
        // مركز التشغيل تعرض «زمن آخر نداء» من قياسٍ حقيقيّ لا من انطباع.
        $t0 = microtime(true);
        try {
            // connectTimeout منفصلٌ قصير: خادمٌ لا يقبل الاتصال (جدارٌ ناريّ يُسقط
            // الحزم) يفشل بعد ٣ث لا ينتظر المهلة الكلية حاجزاً العامل.
            $http = Http::connectTimeout(3)->timeout($this->timeout)->withUserAgent(self::USER_AGENT)->withHeaders($headers)
                ->withOptions(['allow_redirects' => false, 'proxy' => '', 'verify' => $way['verify'], 'curl' => hub_resolve_pin($url, $way['ip']), 'sink' => $into, 'progress' => $fits]);
            $resp = $json === null ? $http->get($url)
                : $http->withBody((string) json_encode($json === [] ? new \stdClass() : $json, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'application/json')->post($url);
            $fits();
        } catch (OdooFailure $e) {
            Integrations::pulse(Integrations::odooPulse($this->connId), false, $e->getMessage(), (int) round((microtime(true) - $t0) * 1000));
            throw $e;
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // فشل اتصالٍ (لا استجابة/مهلة): افتح القاطع فلا تُحجب بقيةُ القنوات
            $this->down = OdooAddress::whyTlsFailed($e->getMessage()) ?? 'تعذّر الوصول لخادم أودو — لا استجابة، تحقق من الرابط والشبكة';
            Integrations::pulse(Integrations::odooPulse($this->connId), false, $this->down, (int) round((microtime(true) - $t0) * 1000));
            throw new OdooFailure(OdooFailure::TRANSPORT, $this->down, $e);
        }

        return [$resp, (int) round((microtime(true) - $t0) * 1000)];
    }

    /** نداء JSON-RPC خام */
    protected function rpc(string $service, string $method, #[\SensitiveParameter] array $args)
    {
        MethodAllowlist::assertCall($service, $method, $args);
        [$resp, $ms] = $this->send('/jsonrpc', [
            'jsonrpc' => '2.0', 'method' => 'call', 'id' => rand(1, 99999),
            'params' => ['service' => $service, 'method' => $method, 'args' => $args],
        ]);
        $pulse = Integrations::odooPulse($this->connId);   // نبضةٌ لكلِّ خادم: السليمُ لا يستر الميت

        if (! $resp->successful()) {
            Integrations::pulse($pulse, false, 'HTTP ' . $resp->status(), $ms);
            // 5xx/429 = خادمٌ متعثّر: يفتح القاطعَ لهذه التشغيلة فلا تُطرق بقيّةُ القنوات (v2.399)
            if ($resp->status() >= 500 || $resp->status() === 429) {
                $this->down = 'خادم أودو متعثّر (HTTP ' . $resp->status() . ') — أُوقفت بقيّة النداءات في هذه الدورة';
                throw new OdooFailure(OdooFailure::TRANSPORT, $this->down);
            }
            throw new OdooFailure(OdooFailure::NOT_ODOO, 'تعذر الوصول لخادم أودو (' . $resp->status() . ') — تحقق من الرابط');
        }
        $j = $resp->json();
        if (! is_array($j) || (! isset($j['error']) && ! array_key_exists('result', $j))) {
            // ٢٠٠ بلا جوابِ أودو (صفحةُ دخولٍ أو صيانة): لم يُقرأ شيء، وليس «لا سجلات»
            Integrations::pulse($pulse, false, 'ردٌّ ليس من أودو', $ms);
            throw new OdooFailure(OdooFailure::NOT_ODOO, 'أجاب الرابطُ بشيءٍ غيرِ أودو (صفحةُ دخولٍ أو صيانة أو وسيط) — تحقق من الرابط');
        }
        // نداءٌ وصل وأجاب: أثرُ نجاحٍ (مخنوقٌ كل خمس دقائق) — به يُعرف «آخرُ نجاح» في سجل التكاملات
        Integrations::pulse($pulse, true, null, $ms);
        if (isset($j['error'])) throw OdooFailure::fromReply((array) $j['error'], $this->key);

        return $j['result'];
    }

    /**
     * نداءُ JSON-2: وسائطُ الطريقة بأسمائها، والمفتاحُ في ترويسةٍ لا في الجسم، وجسمُ الردّ هو النتيجةُ نفسُها.
     *
     * ولأن الردَّ بلا غلاف فلا شيءَ فيه يقول «هذا جوابٌ سليم»: ما ليس JSON، وغلافُ البروتوكول الآخر، يُردّان
     * بأسمائهما ولا يُقرآن «لا سجلات».
     */
    private function json2(string $model, string $method, array $args = [], array $kw = []): mixed
    {
        MethodAllowlist::assertCall('object', 'execute_kw', ['', 0, '', $model, $method, $args, $kw]);
        $names = self::NAMES[$method] ?? [];
        if (count($args) > count($names) || preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/D', $model) !== 1) {
            throw new \LogicException("لا يُعرف كيف يُرسل {$model}.{$method} في JSON-2");
        }
        // قيمةٌ لا تصلح ترويسةً يذكرها عميلُ HTTP في رسالة خطئه: لا يبلغه المفتاحُ أصلاً. و`D`: ‏`$` وحدَها تقبل سطراً جديداً في الآخر
        if (preg_match('/^[\x21-\x7E]+$/D', $this->key) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $this->db) === 1) {
            throw new OdooFailure(OdooFailure::CONFIG, 'مفتاحُ أودو أو اسمُ القاعدة فيه محارفُ لا تُرسل — أعد إدخاله');
        }
        [$resp, $ms] = $this->send("/json/2/{$model}/{$method}", array_combine(array_slice($names, 0, count($args)), array_values($args)) + $kw,
            ['Authorization' => 'Bearer ' . $this->key, 'X-Odoo-Database' => $this->db, 'Accept' => 'application/json']);
        $pulse = Integrations::odooPulse($this->connId);
        $body = $resp->json();

        if (! $resp->successful()) {
            $e = OdooFailure::fromJson2($resp->status(), $body, $this->key);
            if ($e->kind === OdooFailure::TRANSPORT) $this->down = $e->getMessage();
            Integrations::pulse($pulse, ! $e->isOfTheConnection(), $e->isOfTheConnection() ? 'HTTP ' . $resp->status() : null, $ms);
            throw $e;
        }
        $wrapped = is_array($body) && isset($body['jsonrpc']) && array_diff(array_keys($body), ['jsonrpc', 'id', 'result', 'error']) === [];
        if ($body === null || $wrapped) {
            Integrations::pulse($pulse, false, 'ردٌّ ليس من أودو', $ms);
            throw new OdooFailure(OdooFailure::NOT_ODOO, 'أجاب الرابطُ بشيءٍ غيرِ JSON-2 (صفحةُ دخولٍ أو صيانة أو وسيط) — تحقق من الرابط');
        }
        Integrations::pulse($pulse, true, null, $ms);

        return $body;
    }

    /**
     * يكتب على صفّ الاتصال آخرَ قراءةٍ نجحت، أو آخرَ عطلٍ يخصّه كلَّه بسببه.
     *
     * @param  bool  $proves  النجاحُ يثبت أن المفتاحَ يقرأ. وسؤالُ الإصدار لا يثبته: يُجاب بلا مفتاح
     */
    private function watched(callable $ask, bool $proves = true): mixed
    {
        try {
            $out = $ask();
        } catch (OdooFailure $e) {
            // مفتاحٌ أُبطل والهويّةُ ما زالت مخبأة: تُسأل من جديد في النداء التالي
            if ($e->kind === OdooFailure::AUTH) Cache::forget($this->cacheKey('uid'));
            ConnectionHealth::note($this->connId, $this->cacheKey('health:' . $this->protocol()), $e);
            throw $e;
        }
        if ($proves) ConnectionHealth::note($this->connId, $this->cacheKey('health:' . $this->protocol()));

        return $out;
    }

    /** هوية المستخدم — مخبأة ١٠ دقائق لكل اتصال. و`$fresh` لزرّ الاختبار: مفتاحٌ أُبطل قبل دقيقةٍ لا تستره هويّةٌ مخبأة */
    public function login(bool $fresh = false): int
    {
        if ($fresh) Cache::forget($this->cacheKey('uid'));

        return Cache::remember($this->cacheKey('uid'), 600, fn () => $this->watched(function () {
            if ($this->protocol() === self::JSON2) return $this->whoseKey();
            $uid = $this->rpc('common', 'authenticate', [$this->db, $this->user, $this->key, []]);
            if (! $uid) throw new OdooFailure(OdooFailure::AUTH, 'فشل الدخول لأودو — تحقق من اسم القاعدة والمستخدم ومفتاح الـ API');

            return (int) $uid;
        }));
    }

    /**
     * لا «دخولَ» في JSON-2: المفتاحُ وحدَه يحدّد صاحبَه. فيُسأل لمن هو، ويُقابَل بالمستخدم المكتوب في الاتصال:
     * مفتاحٌ لمديرٍ تحت اسم مستخدم القراءة يقرأ بغير الصلاحية التي يظنّها المالك.
     */
    private function whoseKey(): int
    {
        $me = null;
        try {
            $me = $this->json2('res.users', 'context_get');
        } catch (OdooFailure $e) {
            if ($e->isOfTheConnection()) throw $e;
        }
        $uid = is_array($me) && is_int($me['uid'] ?? null) ? $me['uid'] : null;
        $rows = $this->json2('res.users', 'search_read', [[$uid === null ? ['login', '=', $this->user] : ['id', '=', $uid]]], ['fields' => ['login'], 'limit' => 1]);
        $user = is_array($rows) && is_array($rows[0] ?? null) ? $rows[0] : [];
        if (! is_int($user['id'] ?? null)) throw new OdooFailure(OdooFailure::AUTH, 'لم يُعرف في أودو صاحبُ هذا المفتاح — تحقق من مستخدم القراءة');
        if (mb_strtolower(trim((string) ($user['login'] ?? ''))) !== mb_strtolower(trim($this->user))) {
            throw new OdooFailure(OdooFailure::AUTH, 'المفتاحُ في أودو لمستخدمٍ آخر غيرِ المكتوب في الاتصال — ولّد المفتاحَ من حساب مستخدم القراءة');
        }

        return $user['id'];
    }

    /** إصدار الخادم — لاختبار الاتصال */
    public function serverVersion(): string
    {
        $v = $this->watched(fn () => $this->protocol() === self::JSON2 ? $this->saidVersion() : ($this->rpc('common', 'version', [])['server_version'] ?? '؟'), false);

        // ردٌّ **خارجيّ لا نتحكّم به** يُخزَّن في عمودٍ بعرض ٦٠: خادمٌ مُعطَّل أو
        // وسيطٌ يردّ نصّاً طويلاً يُسقط الحفظ بـ1406 على MySQL **بعد نجاح
        // الاختبار** — أي بعد أن يقول الحارسُ «سليم». القصُّ عند المصدر يخدم
        // كلَّ مستدعٍ لا موضعَ الحفظ وحده.
        return hub_fit(OdooFailure::withoutKey((string) $v, $this->key), 60) ?: '؟';
    }

    /** صفحةُ الإصدار العامّة: لا مفتاحَ معها ولا اسمَ قاعدة. ومن لا يجيب عنها فإصدارُه مجهولٌ لا عطل */
    private function saidVersion(): string
    {
        [$resp] = $this->send('/web/version', null, ['Accept' => 'application/json']);
        $said = $resp->json();
        if ($resp->successful()) return is_array($said) && is_string($v = $said['server_version'] ?? $said['version'] ?? null) ? $v : '؟';
        $e = OdooFailure::fromJson2($resp->status(), $said, $this->key);
        if ($e->kind !== OdooFailure::TRANSPORT) return '؟';
        $this->down = $e->getMessage();
        throw $e;
    }

    /** تنفيذ قراءة على موديل — والاستعلامُ واحدٌ أيّاً كان البروتوكول */
    public function call(string $model, string $method, array $args = [], array $kw = [])
    {
        // قبل الدخول أيضاً: المرفوضُ لا يفتح اتصالاً
        MethodAllowlist::assertCall('object', 'execute_kw', ['', 0, '', $model, $method, $args, $kw]);

        return $this->watched(function () use ($model, $method, $args, $kw) {
            $uid = $this->login();

            return $this->protocol() === self::JSON2 ? $this->json2($model, $method, $args, $kw)
                : $this->rpc('object', 'execute_kw', [$this->db, $uid, $this->key, $model, $method, $args, $kw]);
        });
    }

    /** بحث شركاء بالاسم — للربط الذكي */
    public function partners(string $q): array
    {
        return (array) $this->call('res.partner', 'search_read',
            [[['name', 'ilike', $q]]],
            ['fields' => ['id', 'name', 'email'], 'limit' => 8]);
    }

    /**
     * أرقام شريك (عميل/جهة): مبيعات وفواتير ومتبقٍّ ومشتريات — كلٌّ `[رمز العملة => مبلغٌ نصّاً]`.
     *
     * الفواتيرُ صافيةٌ من إشعارات الدائن. و`sales = null` مع `salesWhy` حين لم تُقرأ الأوامر: ليست صفراً،
     * ولا تُحفظ إلا دقيقةً (وعشراً حين لا تطبيقَ مبيعاتٍ في تلك القاعدة أصلاً).
     */
    public function stats(int $pid, bool $fresh = false): array
    {
        $key = $this->cacheKey('stats2:' . $pid);
        if (! $fresh && is_array($hit = Cache::get($key))) return $hit;

        $inv = $this->sums('account.move', [['partner_id', '=', $pid], ['move_type', 'in', ['out_invoice', 'out_refund']], ['state', '=', 'posted']],
            ['amount_total', 'amount_residual'], true);
        $bills = $this->sums('account.move', [['partner_id', '=', $pid], ['move_type', 'in', ['in_invoice', 'in_refund']], ['state', '=', 'posted']],
            ['amount_total'], true);
        $orderDomain = [['partner_id', '=', $pid], ['state', 'in', ['sale', 'done']]];
        $orders = null; $ordersN = null; $why = null; $ttl = 600;
        try {
            $orders = $this->sums('sale.order', $orderDomain, ['amount_total']);
            $ordersN = $this->count('sale.order', $orderDomain);
        } catch (OdooFailure $e) {
            if ($e->stopsTheConnection()) throw $e;
            $orders = null;
            $absent = $e->kind === OdooFailure::MISSING_MODEL;
            $why = $absent ? 'لا تطبيقَ مبيعاتٍ في هذه القاعدة' : $e->getMessage();
            if (! $absent) $ttl = 60;
        }
        $out = [
            'sales' => $orders['by']['amount_total'] ?? null, 'salesN' => $ordersN, 'salesWhy' => $why,
            'invoiced' => $inv['by']['amount_total'],
            'invoicedN' => $this->count('account.move', [['partner_id', '=', $pid], ['move_type', '=', 'out_invoice'], ['state', '=', 'posted']]),
            'residual' => $inv['by']['amount_residual'],
            'bills' => $bills['by']['amount_total'],
            'billsN' => $this->count('account.move', [['partner_id', '=', $pid], ['move_type', '=', 'in_invoice'], ['state', '=', 'posted']]),
            'approx' => $inv['approx'] || $bills['approx'] || ($orders['approx'] ?? false),
            'at' => now()->format('H:i'),
        ];
        Cache::put($key, $out, $ttl);

        return $out;
    }

    /** عددٌ من أودو — وما ليس عدداً عطلٌ لا صفر */
    protected function count(string $model, array $domain): int
    {
        $n = $this->call($model, 'search_count', [$domain]);
        if (! is_numeric($n)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'لم يصل عددٌ من أودو');

        return (int) $n;
    }

    /**
     * مجاميعُ حقولٍ **لكلِّ عملة**، والمرتجعاتُ تُطرح (أودو يكتبها موجبةً ويفرّقها `move_type`).
     *
     * `read_group` أولاً، وحين لا تعرفه القاعدةُ تُقرأ الصفوفُ بحدّ ٢٠٠٠ وعندها `approx` تصدُق.
     *
     * @return array{by: array<string, array<string, string>>, approx: bool}
     */
    protected function sums(string $model, array $domain, array $fields, bool $signed = false): array
    {
        $by = $signed ? ['currency_id', 'move_type'] : ['currency_id'];
        $approx = false;
        try {
            $rows = $this->call($model, 'read_group', [$domain, $fields, $by], ['lazy' => false]);
        } catch (OdooFailure $e) {
            if ($e->stopsTheConnection() || $e->kind === OdooFailure::MISSING_MODEL) throw $e;
            $rows = $this->call($model, 'search_read', [$domain], ['fields' => [...$fields, ...$by], 'limit' => 2000]);
            $approx = is_array($rows) && count($rows) >= 2000;
        }
        if (! is_array($rows) || ! array_is_list($rows)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'لم تصل صفوفٌ من أودو');

        $out = array_fill_keys($fields, []);
        foreach ($rows as $r) {
            $cur = OdooValue::currency($r['currency_id'] ?? null) ?? '؟';
            $refund = in_array($r['move_type'] ?? null, ['out_refund', 'in_refund'], true);
            foreach ($fields as $f) {
                $v = BigDecimal::of(OdooValue::decimal($r[$f] ?? 0) ?? '0');
                $out[$f][$cur] = ($out[$f][$cur] ?? BigDecimal::zero())->plus($refund ? $v->negated() : $v);
            }
        }

        return ['by' => array_map(fn ($t) => array_map(OdooValue::plain(...), $t), $out), 'approx' => $approx];
    }

    /** للعرض: مبلغٌ لكلِّ عملة. وnull = لم يُقرأ */
    public static function show(?array $totals): string
    {
        if ($totals === null) return 'غير متاح';
        $out = [];
        foreach ($totals as $cur => $v) $out[] = number_format((float) (string) BigDecimal::of($v)->toScale(0, \Brick\Math\RoundingMode::HALF_UP)) . ($cur === '؟' ? '' : ' ' . $cur);

        return $out ? implode(' + ', $out) : '0';
    }

    /**
     * نسبةُ كلِّ شريطٍ إلى أعلاها — وعند أكثرَ من عملةٍ لا أشرطة: لا يُقارَن دينارٌ بدولار.
     *
     * @param  array<string, array<string, string>|null>  $sets
     * @return array<string, int>
     */
    public static function bars(array $sets): array
    {
        $curs = array_unique(array_merge(...array_map(fn ($t) => array_keys($t ?? []), array_values($sets) ?: [[]])));
        $val = array_map(fn ($t) => count($curs) === 1 ? max(0.0, (float) ($t[reset($curs)] ?? 0)) : 0.0, $sets);
        $top = max(1.0, ...array_values($val) ?: [1.0]);

        return array_map(fn ($v) => (int) round($v / $top * 100), $val);
    }

    /** إسقاط كاش أرقام شريك — عند فك الربط أو طلب التحديث */
    public function forgetStats(int $pid): void
    {
        Cache::forget($this->cacheKey('stats2:' . $pid));
    }

    /* ───────────── قنوات البيع — مبيعات المنصات من أودو ───────────── */

    /** المميِّزات المدعومة لتفريق قنوات البيع داخل أودو */
    public const CHANNEL_MODES = ['team', 'journal', 'tag', 'website'];

    /**
     * خيارات المميِّز حيّةً من أودو — المالك غير متأكدٍ كيف تتمايز قنواته،
     * فالشاشة تعرض ما في خادمه فعلاً بدل أن تطلب معرّفات غيبية.
     */
    public function channelOptions(string $mode): array
    {
        return (array) Cache::remember($this->cacheKey('opts:' . $mode), 600, fn () => match ($mode) {
            'team'    => $this->call('crm.team', 'search_read', [[]],
                            ['fields' => ['id', 'name'], 'limit' => 80]),
            'journal' => $this->call('account.journal', 'search_read', [[['type', '=', 'sale']]],
                            ['fields' => ['id', 'name', 'code'], 'limit' => 80]),
            'tag'     => $this->call('crm.tag', 'search_read', [[]],
                            ['fields' => ['id', 'name'], 'limit' => 120]),
            'website' => $this->call('website', 'search_read', [[]],
                            ['fields' => ['id', 'name'], 'limit' => 40]),
            default   => throw new \RuntimeException('مميِّز غير معروف: ' . $mode),
        });
    }

    /**
     * أرقام قناةٍ واحدة: إجمالي + عدد.
     *
     * **الفرق الدلاليّ مقصود**: `team`/`tag`/`website` تُحصي **أوامر البيع**
     * المؤكدة (`sale.order`)، بينما `journal` يخصّ الدفاتر المحاسبية فيُحصي
     * **فواتير العملاء المرحّلة** (`account.move`) — والبطاقة تسمّي الوحدة
     * («أمر»/«فاتورة») حتى لا يُقارَن تفاحٌ ببرتقال.
     *
     * و`totals` لكلِّ عملةٍ على حدة، والدفترُ صافٍ من إشعارات الدائن. والقناةُ تخصّ الخادمَ الذي
     * عُرّفت عليه: رقمُ الفريق نفسُه على خادمٍ آخر فريقٌ آخر.
     */
    public function channelStats(string $projectId, array $ch, bool $fresh = false): array
    {
        if (($ch['conn'] ?? $this->connId) !== $this->connId) {
            throw new OdooFailure(OdooFailure::CONFIG, 'عُرّفت على خادمٍ آخر — احذفها وعرّفها على الخادم الحالي');
        }
        $key = $this->cacheKey('chan2:' . $projectId . ':' . ($ch['key'] ?? '?'));
        if ($fresh) Cache::forget($key);

        return Cache::remember($key, 600, function () use ($ch) {
            $refId = (int) ($ch['ref_id'] ?? 0);
            $confirmed = ['state', 'in', ['sale', 'done']];
            $posted = ['state', '=', 'posted'];
            [$model, $sum, $count, $src] = match ((string) ($ch['mode'] ?? '')) {
                'team'    => ['sale.order', $d = [['team_id', '=', $refId], $confirmed], $d, 'orders'],
                'tag'     => ['sale.order', $d = [['tag_ids', 'in', [$refId]], $confirmed], $d, 'orders'],
                'website' => ['sale.order', $d = [['website_id', '=', $refId], $confirmed], $d, 'orders'],
                'journal' => ['account.move', [['journal_id', '=', $refId], ['move_type', 'in', ['out_invoice', 'out_refund']], $posted],
                    [['journal_id', '=', $refId], ['move_type', '=', 'out_invoice'], $posted], 'invoices'],
                default   => throw new \RuntimeException('مميِّز غير معروف: ' . ($ch['mode'] ?? '؟')),
            };
            $n = $this->count($model, $count);
            $t = $this->sums($model, $sum, ['amount_total'], $src === 'invoices');

            return ['totals' => $t['by']['amount_total'], 'count' => $n, 'src' => $src,
                    'approx' => $t['approx'], 'at' => now()->format('H:i')];
        });
    }

    /** إسقاط كاش قناةٍ — عند حذفها أو طلب التحديث */
    public function forgetChannel(string $projectId, string $chKey): void
    {
        Cache::forget($this->cacheKey('chan2:' . $projectId . ':' . $chKey));
    }

    /* ───────────── التوافق الساكن — المواقع القائمة كما هي ───────────── */

    /** هل اكتملت بيانات الاتصال الافتراضي في الإعدادات؟ */
    public static function configured(): bool
    {
        return self::for(null)->ready();
    }

    public static function uid(): int
    {
        return self::for(null)->login();
    }

    public static function version(): string
    {
        return self::for(null)->serverVersion();
    }

    // exec/searchPartners/partnerStats الساكنة أُزيلت: بلا مستدعٍ منذ صارت
    // البطاقات تحلّ بـforRow — شيفرةُ «توافقٍ» بلا من يتوافق معها شيفرةٌ ميتة
}
