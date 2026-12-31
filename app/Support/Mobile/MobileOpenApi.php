<?php

namespace App\Support\Mobile;

use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Facades\Route as RouteFacade;
use App\Support\Platform\Api;

/**
 * **مولِّدُ مواصفة OpenAPI 3.1 + بيانِ القدرات لسطحِ الجوال `/api/mobile/v1`** —
 * Mobile Readiness · الطور H · H.2/H.3.
 *
 * **مُشتقٌّ من المساراتِ الحيّة لا مكتوبٌ باليد:** المصدرُ الوحيدُ للمساراتِ هو سجلُّ
 * التوجيه نفسُه (`RouteFacade::getRoutes()` مُرشَّحاً على البادئة `api/mobile/v1`) —
 * فلا يُوثَّق مسارٌ لا وجودَ له، ولا يُغفَل مسارٌ مُسجَّل. لكلِّ مسارٍ تُلحَق **وصفةُ
 * تشغيلٍ** بمفتاح اسمِه (`route()->getName()`): ملخّصٌ وحمولةٌ وردودٌ وأكواد — والطريقةُ
 * والمسارُ ومعاملاتُه ووسمُ المصادقة (خلف `mobile.session`؟) تُستخرَج من المسار حيّاً.
 * مسارٌ بلا وصفةٍ يظهر بعمليّةٍ عامّةٍ صادقة (لا يُطمَس مسارٌ حقيقيّ أبداً).
 *
 * **مستقلٌّ تماماً عن `/api/v1`:** لا يمسّ `App\Support\Platform\OpenApi` ولا
 * `V1Controller::openapi` ولا `docs/openapi.json` — وثيقةٌ منفصلةٌ بعنوانٍ ومساراتٍ
 * مختلفة، تُقدَّم حيّةً على `GET /api/mobile/v1/openapi.json` (عامّةٌ — لا رمزَ وصول).
 *
 * **يعيد استعمالَ العقدِ الموحّد:** أكوادُ `Api::CODES` كاملةً (مع إبرازِ الأربعةِ
 * الجوّالة)، وغلافُ `{data|error, code, request_id}`، ورأسُ `X-API-Version`، وسكّةُ
 * If-Match/Idempotency-Key/ETag — فما يقوله العقدُ هو ما يفعله الخادم.
 *
 * **بيانُ القدرات (`capabilities()` · H · mobile-capabilities.json):** بيانٌ آليٌّ
 * لكلِّ مجالٍ (auth/context/schema/crud/actions/approvals/home/search/prefs/
 * notifications/comments/dm/push/files/scanner/tracking/sync/health): مساراتُه
 * (مُشتقّةً من السجلّ)، وتغطيةُ تصنيفِ المزامنة، والأكواد، والإعداداتُ الخارجيّةُ
 * الغائبة (NOT_CONFIGURED) — مُشتقٌّ من الواقع فلا ينحرف إلى خيال.
 */
class MobileOpenApi
{
    /** بادئةُ سطحِ الجوال — كلُّ ما يبدأ بها يدخل الوثيقة، ولا شيءَ سواه */
    public const PREFIX = 'api/mobile/v1';

    /** الوسمُ الذي تحمله المساراتُ خلف بوّابة رمز الوصول — يميّز المُصادَق من العامّ */
    private const AUTH_MIDDLEWARE = 'mobile.session';

    // ══════════════════════════ H.2 · مواصفةُ OpenAPI ══════════════════════════

    /**
     * وثيقةُ OpenAPI 3.1 كاملةً لسطحِ `/api/mobile/v1` — مبنيّةً من المساراتِ الحيّة.
     */
    public static function spec(): array
    {
        $paths = [];
        foreach (self::mobileRoutes() as $route) {
            $tmpl = '/' . ltrim($route->uri(), '/');           // Laravel يُبقي {param}/{param?}
            $item = self::pathItem($route);
            if ($item === []) continue;
            $paths[$tmpl] = array_merge($paths[$tmpl] ?? [], $item);
        }
        ksort($paths);

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => (string) setting('app.name', config('app.name')) . ' — Mobile API',
                'version' => (string) config('hub.mobile.api_version', Api::VERSION),
                'x-hub-version' => (string) config('hub.version'),
                'description' => self::intro(),
            ],
            'servers' => [['url' => rtrim((string) config('app.url'), '/')]],
            // الأمنُ الافتراضيّ رمزُ الوصول؛ والمساراتُ العامّةُ تُلغيه صراحةً (`security: []`)
            'security' => [['mobileBearerAuth' => []]],
            'tags' => self::tags(),
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'mobileBearerAuth' => [
                        'type' => 'http', 'scheme' => 'bearer',
                        'bearerFormat' => 'mobile access token (قصيرُ الأجل · من POST auth/login|refresh)',
                        'description' => 'رمزُ وصولٍ قصيرُ الأجل يُصدره سطحُ الجوال — **مفهومٌ مستقلٌّ عن مفتاح تكامل `/api/v1`**. '
                            . 'يُخزَّن مُجزّأً (sha256) خادميّاً، مربوطٌ بالجهاز والجلسة، يُدوَّر برمزِ التحديث.',
                    ],
                ],
                'schemas' => self::schemas(),
                'parameters' => self::parameters(),
                'headers' => [
                    'X-Request-Id' => ['description' => 'معرّف الطلب — أرفقه عند طلب الدعم', 'schema' => ['type' => 'string']],
                    'X-API-Version' => ['description' => 'إصدار عقد API', 'schema' => ['type' => 'string']],
                    'ETag' => ['description' => 'بصمةُ الحمولة/نسخةُ السجل بين علامتي اقتباس — للقفل التفاؤليّ (If-Match) والتخبئة (If-None-Match)', 'schema' => ['type' => 'string']],
                    'Retry-After' => ['schema' => ['type' => 'integer']],
                    'X-Idempotent-Replay' => ['description' => 'true حين يُعاد ردٌّ محفوظٌ لمفتاح Idempotency', 'schema' => ['type' => 'boolean']],
                ],
                'responses' => self::errorResponses(),
            ],
            'x-error-codes' => Api::CODES,
            'x-mobile-error-codes' => self::mobileCodes(),
            'x-auth-flow' => self::authFlowDoc(),
            'x-deep-link' => self::deepLinkDoc(),
            'x-not-configured' => self::notConfiguredDoc(),
            'x-context-headers' => self::contextHeadersDoc(),
        ];
    }

    /** مقدّمةُ الوثيقة — العقدُ العامُّ الذي يسري على كلِّ نقطة */
    private static function intro(): string
    {
        return "سطحُ الجوال الأصيل (first-party) لتطبيق iOS/Android — **مستقلٌّ عن `/api/v1`** (مفتاح التكامل) ولا يمسّه.\n"
            . "المصادقةُ جلسةٌ من زوجِ رمزَين: وصولٌ قصيرُ الأجل (Bearer) + تحديثٌ متجدّدٌ لمرّة، كلاهما مُجزّأٌ خادميّاً ومربوطٌ بالجهاز.\n"
            . "كلُّ ردٍّ يحمل `X-Request-Id` و`X-API-Version`، وكلُّ خطأٍ يحمل `code` آليّاً (لا يُطالَب العميلُ بقراءة العربية) و`request_id`.\n"
            . "القفلُ التفاؤليّ عبر `If-Match` (نسخةُ السجل) ⇒ `VERSION_CONFLICT`، وعدمُ الأثرِ عبر `Idempotency-Key` على كلِّ جانبٍ قابلٍ للإعادة.\n"
            . "ترويساتُ السياق/التليمتري (X-Lynomia-*) **تضييقُ عرضٍ ووسمٌ لا تخويل** — راجع `x-context-headers`. "
            . "المعرّفاتُ الخارجيّة (FCM/APNs/App-Attest/Play-Integrity/الروابط العالميّة/روابط المتجر) **NOT_CONFIGURED** — راجع `x-not-configured`.";
    }

    /**
     * عنصرُ مسارٍ واحد (كلُّ طرائقه) — الطريقةُ/المعاملاتُ/المصادقةُ من المسار حيّاً،
     * والوصفةُ (ملخّص/حمولة/ردود) من خريطةِ الأسماء.
     */
    private static function pathItem(IlluminateRoute $route): array
    {
        $authed = in_array(self::AUTH_MIDDLEWARE, $route->gatherMiddleware(), true);
        $name = (string) $route->getName();
        $meta = self::opMeta()[$name] ?? null;
        $pathParams = self::pathParams($route);

        $out = [];
        foreach ($route->methods() as $verb) {
            $verb = strtolower($verb);
            if (in_array($verb, ['head', 'options'], true)) continue;

            $op = [
                'tags' => [$meta['tag'] ?? 'mobile'],
                'summary' => $meta['summary'] ?? ($verb . ' ' . $route->uri()),
                // بابٌ يقبل فعلين: للثاني اسمٌ يخصّه
                'operationId' => $name !== '' ? str_replace('.', '_', $name) . ($out === [] ? '' : '_' . $verb) : ($verb . '_' . md5($route->uri())),
            ];
            if ($name !== '') $op['x-route-name'] = $name;

            // المصادقة: العامّةُ تُلغي الأمنَ الافتراضيّ صراحةً
            $op['security'] = $authed ? [['mobileBearerAuth' => []]] : [];

            // المعاملات: مسارُها (حيّاً) + استعلامُها/ترويساتُها (من الوصفة)
            $params = $pathParams;
            foreach (($meta['params'][$verb] ?? $meta['params'] ?? []) as $p) {
                $params[] = is_string($p) ? ['$ref' => '#/components/parameters/' . $p] : $p;
            }
            if ($params) $op['parameters'] = array_values($params);

            // الحمولة
            $body = $meta['body'][$verb] ?? ($meta['bodyOnly'] ?? null) ?? (isset($meta['body']) && ! isset($meta['body'][$verb]) ? $meta['body'] : null);
            if (in_array($verb, ['post', 'put', 'patch'], true) && $body !== null) {
                $ct = ($meta['bodyType'][$verb] ?? $meta['bodyType'] ?? 'application/json');
                $op['requestBody'] = [
                    'required' => (bool) ($meta['bodyRequired'] ?? true),
                    'content' => [$ct => ['schema' => $body]] + array_map(fn (array $also) => ['schema' => $also], (array) ($meta['bodyAlso'] ?? [])),
                ];
            }

            // الردود: النجاحُ من الوصفة (أو عامّ) + الأخطاء
            $op['responses'] = self::responsesFor($verb, $meta, $authed);

            $out[$verb] = $op;
        }

        return $out;
    }

    /** معاملاتُ المسار مُشتقّةً من قالبِ الـURI حيّاً — بوصفٍ معروفٍ حيث أمكن */
    private static function pathParams(IlluminateRoute $route): array
    {
        $desc = [
            'module' => 'مفتاحُ الوحدة (من GET schema/modules)',
            'id' => 'معرّفُ السجل (UUID)',
            'action' => 'اسمُ الإجراء من allowlist الانتقالات (status|restore|restore-version|ack)',
            'user' => 'معرّفُ الطرفِ الآخر في المحادثة — المفتاحُ يُبنى خادميّاً من هويّتك+هذا (F8)',
            'session' => 'معرّفُ جلسةِ التتبّع الميدانيّ',
            'q' => 'نصُّ البحث/المسح (كود/باركود/سيريال)',
            'evidence' => 'معرّفُ الدليل (من `evidence[].id`)',
            'deployment' => 'معرّفُ الموظف الرقميّ', 'task' => 'معرّفُ المهمّة', 'run' => 'معرّفُ الجولة (من `rounds[].id`)', 'hold' => 'معرّفُ الإيقاف',
            'terms_id' => 'معرّفُ نسخة الشروط (UUID، من `draft.id`)',
            'number' => 'رقمُ نسخة الخطة (من `versions[].version`): 1 لأولى نسخها',
        ];
        $out = [];
        foreach ($route->parameterNames() as $pn) {
            $out[] = [
                'name' => $pn, 'in' => 'path', 'required' => true,
                'schema' => ['type' => 'string'],
                'description' => $desc[$pn] ?? '',
            ];
        }

        return $out;
    }

    /** ردودُ عمليّةٍ: النجاحُ المُوصَّف (أو عامّ) + مجموعةُ الأخطاء المناسبة للمصادقة */
    private static function responsesFor(string $verb, ?array $meta, bool $authed): array
    {
        $ok = $meta['ok'][$verb] ?? $meta['ok'] ?? null;
        $status = (string) ($meta['okStatus'][$verb] ?? $meta['okStatus'] ?? ($verb === 'post' && ($meta['created'] ?? false) ? '201' : '200'));

        if ($ok === null) {
            $ok = self::envelope(['type' => 'object', 'additionalProperties' => true]);
        }
        $okType = $meta['okType'][$verb] ?? $meta['okType'] ?? 'application/json';
        $resp = [$status => self::okResponse($meta['okDesc'] ?? 'نجاح', $ok, $meta['okHeaders'] ?? [], (string) $okType)];
        // فعلٌ يعود ٢٠١ لما أنشأه الآن و٢٠٠ لما كان: الشكلُ واحد
        if (isset($meta['okAlso'])) $resp[(string) $meta['okAlso']] = $resp[$status];

        // 304 لنقاط التخبئة
        if (! empty($meta['etag'])) {
            $resp['304'] = ['description' => 'لم يتغيّر (If-None-Match طابق) — بلا جسم',
                'headers' => ['ETag' => ['$ref' => '#/components/headers/ETag']]];
        }

        $codes = $meta['errors'] ?? self::defaultErrors($verb);
        if ($authed) $codes = array_values(array_unique(array_merge(['401'], $codes)));
        $codes = array_values(array_unique(array_merge($codes, ['429'])));
        sort($codes);
        foreach ($codes as $c) {
            if (! isset($resp[(string) $c])) $resp[(string) $c] = ['$ref' => '#/components/responses/' . $c];
        }

        return $resp;
    }

    private static function defaultErrors(string $verb): array
    {
        return in_array($verb, ['post', 'put', 'patch', 'delete'], true)
            ? ['403', '404', '409', '422']
            : ['403', '404'];
    }

    private static function okResponse(string $desc, array $schema, array $headers, string $contentType = 'application/json'): array
    {
        $h = ['X-Request-Id' => ['$ref' => '#/components/headers/X-Request-Id']];
        foreach ($headers as $hn) $h[$hn] = ['$ref' => '#/components/headers/' . $hn];

        return ['description' => $desc, 'headers' => $h,
                'content' => [$contentType => ['schema' => $schema]]];
    }

    /** غلافُ نجاحٍ موحَّد `{data, request_id}` حول مخطّطِ الحمولة */
    private static function envelope(array $dataSchema): array
    {
        return ['type' => 'object', 'properties' => [
            'data' => $dataSchema,
            'request_id' => ['type' => 'string', 'nullable' => true],
        ]];
    }

    /** يضيف `refs` إلى غلاف القائمة: أسماءُ السجلّات المرتبطة `{حقل: {معرّف: اسم}}` للحقول الظاهرة وحدها */
    private static function withRefs(array $envelope): array
    {
        $envelope['properties']['refs'] = ['type' => 'object',
            'description' => 'أسماءُ السجلّات المرتبطة: {مفتاح الحقل: {المعرّف: الاسم}} — للحقول الظاهرة لدور المستخدم وحدها. ومهمّةٌ بيد موظفٍ رقميٍّ اسمُه تحت `assignee_deployment_id`، ويُحجب العمودُ واسمُه بحجب `assigneeId`',
            'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]];

        return $envelope;
    }

    /** غلافُ قائمةٍ مرقَّمة (نمطُ `Api::list`) */
    private static function listEnvelope(array $itemSchema): array
    {
        return ['type' => 'object', 'properties' => [
            'data' => ['type' => 'array', 'items' => $itemSchema],
            'total' => ['type' => 'integer'], 'page' => ['type' => 'integer'], 'last_page' => ['type' => 'integer'],
            'meta' => ['$ref' => '#/components/schemas/ListMeta'],
            'request_id' => ['type' => 'string', 'nullable' => true],
        ]];
    }

    // ══════════════════════════ خريطةُ وصفاتِ التشغيل (بمفتاح اسمِ المسار) ══════════════════════════

    /**
     * وصفةُ كلِّ مسارٍ بمفتاح اسمِه — الطريقةُ/المسارُ/المصادقةُ تأتي من السجلّ، وهذه
     * تضيف الدلالةَ (ملخّص/حمولة/ردّ/أكواد). مسارٌ بلا مدخلٍ هنا يظهر بعمليّةٍ عامّة.
     */
    private static function opMeta(): array
    {
        $ref = fn (string $n) => ['$ref' => '#/components/schemas/' . $n];
        $env = fn (array $s) => self::envelope($s);
        $obj = fn (array $p, array $req = []) => $req
            ? ['type' => 'object', 'required' => $req, 'properties' => $p]
            : ['type' => 'object', 'properties' => $p];
        $str = ['type' => 'string'];
        $strN = ['type' => 'string', 'nullable' => true];
        // ما رآه الحاسم: نسخةُ الطلب وبصمةُ محتواه (`content_digest`) — اختياريّتان، والتطبيقُ الأقدمُ بلاهما كما كان
        $seenBody = ['seen' => ['type' => 'integer', 'nullable' => true], 'seen_digest' => $strN];
        $bool = ['type' => 'boolean'];
        $int = ['type' => 'integer'];

        // (خطّة التطبيق · المرحلة ٤) وصفاتُ التعاون/العميل/سير العمل — ملفٌّ منفصل يُضمّ هنا
        return MobileOperationsSpec::opMeta() + MobileWorkflowSpec::opMeta() + [
            // ── B · المصادقة (عامّة) ──
            'mobile.auth.login' => [
                'tag' => 'auth', 'bodyRequired' => true,
                'summary' => 'تسجيلُ الدخول (بريد+كلمة) — يُصدر جلسةً أو يطلب MFA (throttle 10/دقيقة)',
                'body' => $obj([
                    'email' => $str, 'password' => ['type' => 'string', 'format' => 'password'],
                    'installation_uuid' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 36, 'description' => 'مُعرّفُ تنصيبٍ يولّده التطبيق'],
                    'platform' => ['type' => 'string', 'enum' => ['ios', 'android']],
                    'device_model' => $strN, 'os_version' => $strN, 'app_version' => $strN,
                    'app_build' => $strN, 'locale' => $strN, 'tz' => $strN, 'push_capable' => ['type' => 'boolean', 'nullable' => true],
                ], ['email', 'password', 'installation_uuid', 'platform']),
                'ok' => $env($ref('SessionIssued')),
                'okDesc' => 'جلسةٌ صدرت (لا MFA)',
                'errors' => ['401', '403', '422'],
            ],
            'mobile.auth.mfa_verify' => [
                'tag' => 'auth', 'bodyRequired' => true,
                'summary' => 'التحقق بخطوتين (TOTP) لتحدٍّ قائم — يُصدر جلسةً (throttle 6/دقيقة). و401 `MFA_REQUIRED` بسببه في `details.reason`: `code_invalid` يُعاد إدخالُ الرمز، و`challenge_expired` يُعاد تسجيلُ الدخول',
                'body' => $obj(['challenge_id' => $str, 'code' => $str, 'app_version' => $strN], ['challenge_id', 'code']),
                'ok' => $env($ref('SessionIssued')),
                'errors' => ['401', '403', '422'],
            ],
            'mobile.auth.refresh' => [
                'tag' => 'auth', 'bodyRequired' => false,
                'summary' => 'تدويرُ الجلسة برمز التحديث (لمرّة — إعادةُ استعمالِ رمزٍ مُدوَّرٍ تُبطِل العائلةَ)',
                'body' => $obj(['refresh_token' => ['type' => 'string', 'description' => 'أو في ترويسة Authorization: Bearer'],
                    'attempt' => ['type' => 'string', 'minLength' => 32, 'maxLength' => 128, 'nullable' => true, 'description' => 'سرٌّ عشوائيٌّ يولّده الهاتفُ لكلِّ تدوير، ويحفظه مع الرموز قبل الإرسال حتى يصل الردّ. إن ضاع الردُّ أُعيد الطلبُ بالرمز والسرِّ نفسيهما خلال ٢٤ ساعةً فيُصدر زوجٌ جديد. وبلا السرِّ تُعدّ الإعادةُ هجوماً'], 'app_version' => $strN, 'platform' => $strN]),
                'ok' => $env($ref('SessionTokens')),
                'errors' => ['401', '403'],
            ],
            'mobile.app_config' => [
                'tag' => 'auth',
                'summary' => 'إعداداتُ ما قبل الدخول (وقت الخادم/بوّابة الإصدار/الصيانة/روابط المتجر) — بلا أسرار',
                'ok' => $env($ref('AppConfig')), 'errors' => [],
            ],
            'mobile.health' => [
                'tag' => 'health',
                'summary' => 'حالةُ الخدمة (ok|maintenance|lockdown|update_required) — عامّة بلا تليمتري بنية',
                'ok' => $env($obj(['status' => ['type' => 'string', 'enum' => ['ok', 'maintenance', 'lockdown', 'update_required']],
                    'maintenance' => $bool, 'lockdown' => $bool, 'update_required' => $bool, 'server_time' => $str])),
                'errors' => [],
            ],
            'mobile.openapi' => [
                'tag' => 'meta',
                'summary' => 'هذه المواصفة (OpenAPI 3.1) — مولَّدةٌ من المسارات الحيّة، عامّة',
                'ok' => ['type' => 'object', 'additionalProperties' => true],
                'okDesc' => 'OpenAPI 3.1', 'errors' => [],
            ],

            // ── B · المصادقة (مُصادَقة) ──
            'mobile.auth.logout' => ['tag' => 'auth', 'summary' => 'إبطالُ الجلسة الحالية + تعطيلُ رموز الدفع لتنصيبها',
                'ok' => $env($obj(['revoked' => $bool])), 'errors' => []],
            'mobile.auth.logout_all' => ['tag' => 'auth', 'summary' => 'إبطالُ كلِّ جلسات المستخدم + تعطيلُ رموز دفعه',
                'ok' => $env($obj(['revoked' => $int])), 'errors' => []],
            'mobile.auth.sessions.index' => ['tag' => 'auth', 'summary' => 'جلساتي أنا (جهاز/آخر استخدام/عنوان) — لا جلسةَ غيري',
                'ok' => $env($obj(['sessions' => ['type' => 'array', 'items' => $ref('SessionRow')]])), 'errors' => []],
            'mobile.auth.sessions.destroy' => ['tag' => 'auth', 'summary' => 'إبطالُ جلسةٍ أملكها (404 إن ليست لي — لا IDOR)',
                'ok' => $env($obj(['revoked' => $bool, 'id' => $str])), 'errors' => ['404']],
            'mobile.auth.step_up' => ['tag' => 'auth', 'bodyRequired' => true,
                'summary' => 'تصعيدُ الهوية (كلمة/TOTP) ⇒ منحةٌ مربوطةٌ بالجلسة+الغرض+الانتهاء',
                'body' => $obj(['purpose' => $str, 'credential' => ['type' => 'string', 'format' => 'password']], ['purpose', 'credential']),
                'ok' => $env($obj(['granted' => $bool, 'purpose' => $str, 'method' => ['type' => 'string', 'enum' => ['totp', 'password']],
                    'granted_at' => $str, 'expires_at' => $str, 'stepup_minutes' => $int])),
                'errors' => ['422', '428']],

            // ── C · السياق/الإقلاع/المخطّط ──
            'mobile.context' => ['tag' => 'context', 'summary' => 'شركاتي وعملائي المسموحون + التضييقُ النشط (لا يُذكَر ما لا يُرى)',
                'ok' => $env($obj(['user' => $obj(['id' => $str, 'is_owner' => $bool]),
                    'companies' => $ref('ContextDimension'), 'clients' => $ref('ContextDimension'),
                    'company_notice' => $strN + ['description' => 'سببُ خلوِّ القوائم لمن لا شركةَ له الآن (انتهت منحُه أو سُحبت أو لم تبدأ) — تُعرض له كما هي']])), 'errors' => []],
            'mobile.bootstrap' => ['tag' => 'context', 'etag' => true, 'okHeaders' => ['ETag'],
                'params' => ['If-None-Match'],
                'summary' => 'لقطةُ إقلاعٍ باردة (مستخدم/سياق/أعلام/إصدارات/غير مقروء/تنقّل) — ETag/304',
                'ok' => $env($ref('Bootstrap')), 'errors' => []],
            'mobile.schema.modules' => ['tag' => 'schema', 'etag' => true, 'okHeaders' => ['ETag'], 'params' => ['If-None-Match'],
                'summary' => 'الوحداتُ وحقولُها المرئيّة (بلا اسم جدول/عمود فيزيائيّ) + تصنيفُ المزامنة — ETag/304',
                'ok' => $env($obj(['schema_version' => $str, 'modules' => ['type' => 'array', 'items' => $ref('SchemaModule')]])), 'errors' => []],
            'mobile.schema' => ['tag' => 'schema', 'etag' => true, 'okHeaders' => ['ETag'], 'params' => ['If-None-Match'],
                'summary' => 'المخطّطُ الكامل (نسخة + عقد الجوال + الوحدات بحقولها) — ETag/304',
                'ok' => $env($obj(['schema_version' => $str, 'mobile_api_version' => $str, 'modules' => ['type' => 'array', 'items' => $ref('SchemaModule')]])), 'errors' => []],
            'mobile.navigation' => ['tag' => 'context', 'etag' => true, 'okHeaders' => ['ETag'], 'params' => ['If-None-Match'],
                'summary' => 'تنقّلُ IA المُنطَّق (سطوح/مجالات/أقسام/وجهات — نفسُ معماريةِ الويب) + أعلامُ القدرة — ETag/304',
                'ok' => $env($obj([
                    'schema_version' => $str,
                    'feature_flags' => $obj(['can_approve' => $bool, 'can_monitor' => $bool, 'can_secrets' => $bool,
                        'mfa_enrolled' => $bool, 'restricted_company' => $bool, 'restricted_client' => $bool, 'one_company' => $bool,
                        'is_client' => $bool, 'can_ask' => $bool, 'can_ask_waiting' => $bool, 'collab_typing' => $bool, 'collab_presence' => $bool]),
                    'ia' => $obj(['surfaces' => ['type' => 'array'], 'domains' => ['type' => 'array']]),
                ])), 'errors' => []],

            // ── D · الأعمال ──
            'mobile.approvals.index' => ['tag' => 'approvals', 'summary' => 'طابورُ اعتماداتي المعلّقة (المعتمِدون فقط) — كلٌّ بوجهةِ رابطٍ عميق',
                'params' => ['per', ['name' => 'mine', 'in' => 'query', 'schema' => ['type' => 'boolean'], 'description' => 'ما قدّمتُه أنا ولم يُحسم — لأيِّ مستخدم']], 'ok' => self::listEnvelope($ref('ApprovalCard')), 'errors' => []],
            'mobile.approvals.show' => ['tag' => 'approvals', 'summary' => 'تفصيلُ طلبٍ أراه (معتمِدٌ في نطاقه أو طالبُه) — وما سيتغيّر بحقّي، وبصمةُ ما عُرض',
                'ok' => $env($obj(['approval' => $ref('ApprovalDetail')])), 'errors' => ['403', '404']],
            'mobile.approvals.approve' => ['tag' => 'approvals', 'summary' => 'اعتمادُ طلبٍ (يزيل «نفّذها من الواجهة») — Idempotency. ٤٠٩ إن تغيّر بعد عرضه، و٤٢٢ إن حُسم أو انتهت مهلتُه (details.reason). و٤٢٨ حين تطلب المنشأةُ تأكيدَ الهويّة قبل الاعتماد (`approval.stepup`)، بعد كلِّ ما سبق: لا تُطلب كلمةُ مرورِ من لا يعتمده',
                'params' => ['Idempotency-Key'], 'body' => $obj($seenBody + ['seen_step' => ['type' => 'integer', 'nullable' => true,
                    'description' => 'رقمُ الخطوة المعروضة (`chain.step`) — يلزم مالكَ النظام حين يأخذ خطوةَ غيره في سلسلةٍ متتابعة، وإلا رُدّ ٤٠٩']]), 'bodyRequired' => false,
                'ok' => $env($ref('ApprovalDecision')), 'errors' => ['403', '409', '422', '428']],
            'mobile.approvals.reject' => ['tag' => 'approvals', 'summary' => 'رفضُ طلبٍ (بسببٍ اختياريّ) — Idempotency',
                'params' => ['Idempotency-Key'], 'body' => $obj(['note' => $strN] + $seenBody), 'bodyRequired' => false,
                'ok' => $env($ref('ApprovalDecision')), 'errors' => ['403', '409', '422']],
            'mobile.approvals.withdraw' => ['tag' => 'approvals', 'summary' => 'سحبُ طلبي قبل أن يُحسم — Idempotency',
                'params' => ['Idempotency-Key'], 'body' => $obj(['note' => $strN]), 'bodyRequired' => false,
                'ok' => $env($ref('ApprovalDecision')), 'errors' => ['403', '404', '422']],
            'mobile.approvals.takeback' => ['tag' => 'approvals', 'summary' => 'استرجاعُ قرارٍ لم يُنفَّذ به شيء ولم يُبنَ عليه، بسبب — Idempotency',
                'params' => ['Idempotency-Key'], 'body' => $obj(['reason' => $str], ['reason']),
                'ok' => $env($ref('ApprovalDecision')), 'errors' => ['403', '404', '422']],
            'mobile.home' => ['tag' => 'home', 'summary' => 'مساحةُ العمل (عملي/تقترب/اعتمادات/انتباه/أخيرة/مشاريع/إشعارات)',
                'ok' => $env($ref('Home')), 'errors' => []],
            'mobile.search' => ['tag' => 'search', 'summary' => 'بحثٌ مُنطَّق — كلُّ نتيجةٍ {module,id} وجهةُ رابطٍ عميق',
                'params' => ['q', 'per_module', 'limit'],
                'ok' => $env($obj(['q' => $str, 'results' => ['type' => 'array', 'items' => $ref('SearchHit')], 'count' => $int])), 'errors' => []],
            'mobile.ask.run' => ['tag' => 'ask', 'summary' => '«اسأل Hub»: سؤالٌ بلغتك يُجاب من بياناتك المُنطَّقة وحدَها، ومتابعةٌ في خيطٍ بـthread، أو عن سجلٍّ مفتوحٍ بـmodule وid، أو عن ملفٍّ مرفقٍ بـfile (وq تُترك فارغةً معهما فيصوغ الخادمُ السؤال)',
                'body' => $ref('AskQuestion'), 'bodyAlso' => ['multipart/form-data' => $ref('AskQuestionWithFile')],
                'ok' => $env($obj(['question' => $str, 'about' => $ref('AskAbout'), 'file' => $ref('AskFile'), 'ok' => $bool, 'answer' => $strN, 'partial' => $bool, 'failure' => MobileAskSpec::failure(), 'message' => $str,
                    'sources' => ['type' => 'array', 'items' => $obj(['n' => $int, 'module' => $strN, 'label' => $strN, 'rows' => $int,
                        'ids' => ['type' => 'array', 'items' => $str], 'complete' => $bool,
                        'partial' => $bool + ['description' => 'لم يصل المساعدَ كلُّ ما قُرئ: صفوفٌ قُصّت أو حقولٌ لم تُسلَّم'],
                        'fields_left' => $int + ['description' => 'كم حقلاً تراه أنت في هذه السجلّات ولم يُسلَّم للمساعد. والمحجوبُ عنك لا يُعدّ']])],
                    'figures' => ['type' => 'array', 'items' => $ref('AskFigureSet')],
                    'blocks' => ['type' => 'array', 'items' => $ref('AskBlock'), 'description' => 'ما يُعرض مع الجواب ممّا بناه الخادمُ من قراءته، لا من نصّ النموذج. و`answer` كاملٌ بدونها، ونوعٌ غيرُ معروفٍ يُتجاهل'],
                    'thread' => $strN, 'request' => $str, 'waiting' => $ref('AskWaiting')])), 'errors' => ['403', '404', '422']],
            'mobile.ask.threads.index' => ['tag' => 'ask', 'summary' => 'خيوطُ محادثاتي (لي وحدي · مشفَّرة · تُمحى بعد مدّة الاحتفاظ)',
                'ok' => $env($obj(['memory' => $bool, 'retention_days' => $int,
                    'file_limits' => $obj(['types' => ['type' => 'array', 'items' => $str], 'max_kb' => $int, 'max_pages' => $int, 'max_chars' => $int]),
                    'threads' => ['type' => 'array', 'items' => $obj(['id' => $str, 'title' => $str, 'last_at' => $strN, 'about' => $ref('AskAbout')])]])), 'errors' => ['403']],
            'mobile.ask.threads.show' => ['tag' => 'ask', 'summary' => 'أدوارُ خيطي — والجوابُ المحفوظُ يُعاد تحقّقُه (hidden حين خرجت مصادرُه من نطاقي أو كانت عن غير الشركة المختارة، وhidden_note سببُه يُعرَض كما هو)',
                'ok' => $env($obj(['id' => $str, 'title' => $str, 'about' => $ref('AskAbout'), 'file' => $ref('AskFile'), 'turns' => ['type' => 'array', 'items' => $obj([
                    'question' => $str, 'answer' => $strN, 'ok' => $bool, 'hidden' => $bool, 'hidden_note' => $strN, 'failure' => MobileAskSpec::failure(), 'at' => $strN, 'figures' => ['type' => 'array', 'items' => $ref('AskFigureSet')]])]])),
                'errors' => ['403', '404']],
            'mobile.ask.threads.destroy' => ['tag' => 'ask', 'summary' => 'محوُ خيطي نهائيّاً',
                'ok' => $env($obj(['deleted' => $int])), 'errors' => ['403', '404']],
            'mobile.ask.threads.destroy_all' => ['tag' => 'ask', 'summary' => 'محوُ كلِّ خيوطي نهائيّاً',
                'ok' => $env($obj(['deleted' => $int])), 'errors' => ['403']],
            'mobile.prefs.index' => ['tag' => 'prefs', 'summary' => 'تفضيلاتُ الإشعار (خريطةُ الكتم) + المثبّتات — هويّتي وحدي',
                'ok' => $env($ref('Prefs')), 'errors' => []],
            'mobile.prefs.update' => ['tag' => 'prefs', 'summary' => 'حفظُ خريطةِ الكتم (استبدالٌ كامل)، وقناةِ كلِّ نوع (النوعُ المذكورُ وحدَه يتغيّر)',
                'body' => $obj(['mute' => ['type' => 'array', 'items' => $str],
                    'channels' => ['type' => 'object', 'description' => 'نوعٌ ← قنواتُه: {"approval":["push","tg"]}. وإن أُرسلت بلا `mute` لم يُمسّ الكتم', 'additionalProperties' => ['type' => 'array', 'items' => $str]]]), 'bodyRequired' => false,
                'ok' => $env($obj(['notify' => $obj(['mute' => ['type' => 'array', 'items' => $str]] + self::channelProps($str))])), 'errors' => []],
            'mobile.prefs.pin' => ['tag' => 'prefs', 'summary' => 'تثبيت/فكُّ وجهةٍ في «مثبّتاتي» — Idempotency اختياريّ',
                'params' => ['Idempotency-Key'], 'body' => $obj(['token' => $str], ['token']),
                'ok' => $env($obj(['token' => $str, 'pinned' => $bool, 'pins' => ['type' => 'array', 'items' => $str], 'message' => $str])),
                'errors' => ['403', '422']],

            // ── E · الاتصال ──
            'mobile.notifications.index' => ['tag' => 'notifications', 'summary' => 'إشعاراتي (مؤشّرٌ على created_at,id) — هويّةٌ خاصّة، كلٌّ بوجهةٍ قانونيّة',
                'params' => ['per', 'unread', 'cursor'],
                'ok' => $env($obj(['notifications' => ['type' => 'array', 'items' => $ref('Notification')],
                    'unread' => $int, 'cursor' => $obj(['next' => $strN, 'has_more' => $bool, 'per' => $int])])), 'errors' => []],
            'mobile.notifications.unread' => ['tag' => 'notifications', 'summary' => 'عدُّ غير المقروء لي',
                'ok' => $env($obj(['unread' => $int])), 'errors' => []],
            'mobile.notifications.read_all' => ['tag' => 'notifications', 'summary' => 'تعليمُ كلِّ إشعاراتي مقروءة',
                'body' => $obj([]), 'bodyRequired' => false,
                'ok' => $env($obj(['marked' => $int, 'unread' => $int])), 'errors' => []],
            'mobile.notifications.target' => ['tag' => 'notifications', 'summary' => 'وجهةُ إشعاري القانونيّة {module,id,action} — قراءةٌ لا تختم القراءة',
                'ok' => $env($obj(['id' => $str, 'target' => $ref('DeepLinkTarget'), 'screen' => $ref('AppScreen'), 'module' => $strN, 'record_id' => $strN])),
                'errors' => ['404']],
            'mobile.notifications.read' => ['tag' => 'notifications', 'summary' => 'تعليمُ إشعاري مقروءاً (يعيد الوجهةَ القانونيّة)',
                'body' => $obj([]), 'bodyRequired' => false,
                'ok' => $env($obj(['id' => $str, 'read' => $bool, 'unread' => $int, 'target' => $ref('DeepLinkTarget'), 'screen' => $ref('AppScreen')])),
                'errors' => ['404']],
            'mobile.notifications.acknowledge' => ['tag' => 'notifications', 'summary' => '«أتابعه»: من أُبلغ بتنبيهٍ يُقرّ به فلا يصعد إلى من فوقه. متاحٌ حين `alert.can_acknowledge`، وتكرارُه بلا أثر',
                'body' => $obj([]), 'bodyRequired' => false,
                'ok' => $env($obj(['id' => $str, 'read' => $bool, 'unread' => $int, 'alert' => $ref('AlertStanding')])),
                'errors' => ['403', '404']],
            'mobile.comments.index' => ['tag' => 'comments', 'summary' => 'خيطُ تعليقاتِ سجلٍّ أراه (guardTarget) — قراءةٌ خالصة',
                'params' => ['module_q', 'record_q'],
                'ok' => $env($obj(['module' => $str, 'record' => $strN, 'comments' => ['type' => 'array', 'items' => $ref('Comment')],
                    'cursor' => ['type' => ['string', 'null'], 'description' => 'مؤشّرُ الذيل (آخرُ صفٍّ حُمِّل، جذراً أو ردّاً) بترميزِ conversations/{id}/since — للقناة (module=channel) وحدَها، وnull لغيرها؛ \'\' لخيطٍ فارغ']])),
                'errors' => ['403', '404', '422']],
            'mobile.comments.store' => ['tag' => 'comments', 'bodyRequired' => true, 'bodyType' => 'multipart/form-data',
                'summary' => 'نشرُ تعليقٍ (guardTarget/guardConversation + سلامةُ الرد) — Idempotency، مرفقٌ اختياريّ',
                'params' => ['Idempotency-Key'],
                'body' => $obj(['module' => $str, 'record' => $strN, 'record_id' => $strN, 'parent_id' => $strN,
                    'body' => ['type' => 'string', 'maxLength' => 4000], 'att' => ['type' => 'string', 'format' => 'binary'],
                    'mention' => ['type' => 'array', 'items' => $str], 'internal' => ['type' => 'boolean', 'nullable' => true]], ['module', 'body']),
                'ok' => $env($obj(['comment' => $ref('Comment')])), 'errors' => ['403', '404', '422']],
            'mobile.dm.threads' => ['tag' => 'dm', 'summary' => 'خيوطي أنا طرفاً فيها (لا خيطَ ثالثَين · F8)',
                'ok' => $env($obj(['threads' => ['type' => 'array', 'items' => $ref('DmThread')], 'unread_total' => $int])), 'errors' => []],
            'mobile.dm.messages' => ['tag' => 'dm', 'summary' => 'خيطي مع {user} — المفتاحُ من هويّتي+{user} خادميّاً (F8)',
                'ok' => $env($obj(['user' => $ref('UserRef'), 'messages' => ['type' => 'array', 'items' => $ref('DmMessage')],
                    'cursor' => ['type' => 'string', 'description' => 'مؤشّرُ آخرِ رسالةٍ مُعادة بترميزِ dm/threads/{user}/since — ابدأ «منذ» منه؛ \'\' لخيطٍ فارغ']])),
                'errors' => ['404']],
            'mobile.dm.send' => ['tag' => 'dm', 'bodyRequired' => true, 'bodyType' => 'multipart/form-data',
                'summary' => 'إرسالٌ إلى {user} (reachable + ليس النفس) — Idempotency، مرفقٌ اختياريّ',
                'params' => ['Idempotency-Key'],
                'body' => $obj(['body' => ['type' => 'string', 'maxLength' => 4000], 'att' => ['type' => 'string', 'format' => 'binary']], ['body']),
                'ok' => $env($obj(['message' => $ref('DmMessage')])), 'errors' => ['404', '422']],
            'mobile.dm.read' => ['tag' => 'dm', 'summary' => 'ختمُ قراءةِ خيطي مع {user}',
                'body' => $obj([]), 'bodyRequired' => false,
                'ok' => $env($obj(['user' => $ref('UserRef'), 'marked' => $int, 'unread_total' => $int])), 'errors' => ['404']],
            // ── تكافؤُ التعاون (§106) ──
            'mobile.conversations.index' => ['tag' => 'collab', 'summary' => 'حاوياتي (قنوات/غرف/مجموعات/محادثات) مع غير المقروء — مرآةُ عضويّاتي',
                'ok' => $env(['type' => 'object', 'additionalProperties' => true]), 'errors' => ['404']],
            'mobile.conversations.since' => ['tag' => 'collab', 'summary' => 'الجديدُ في قناةٍ منذ مؤشّر (50 حدّاً) + من يكتب — غيرُ العضو 404',
                'params' => ['cursor'],
                'ok' => $env($obj(['events' => ['type' => 'array', 'items' => $ref('ChannelEvent')], 'cursor' => $str,
                    'typing' => ['type' => 'array', 'items' => $str]])), 'errors' => ['404']],
            'mobile.dm.since' => ['tag' => 'collab', 'summary' => 'الجديدُ في محادثتي مع {user} منذ مؤشّر (50 حدّاً) + كتابةُ الطرف — يختم الواردَ مقروءاً',
                'params' => ['cursor'],
                'ok' => $env($obj(['events' => ['type' => 'array', 'items' => $ref('DmEvent')], 'cursor' => $str,
                    'typing' => ['type' => 'array', 'items' => $str]])), 'errors' => ['404']],
            'mobile.saved.index' => ['tag' => 'collab', 'summary' => 'محفوظاتي — تُعاد تخويلاً عند كلِّ فتح (غيرُ المرئيّ available=false بلا جسمٍ ولا وجهة)',
                'ok' => $env($obj(['saved' => ['type' => 'array', 'items' => $ref('SavedItem')]])), 'errors' => ['404']],
            'mobile.saved.store' => ['tag' => 'collab', 'bodyRequired' => true, 'created' => true,
                'summary' => 'احفظ رسالةً أراها الآن (حرسُ رؤيةِ الويب نفسُه) — حفظٌ لا تبديل: الإعادةُ تعيد القائمةَ 200 created=false',
                'body' => $obj(['target_type' => ['type' => 'string', 'enum' => \App\Support\Collaboration\Collaboration::SAVED_TYPES],
                    'target_id' => ['type' => 'string', 'maxLength' => 64], 'note' => ['type' => ['string', 'null'], 'maxLength' => 500]],
                    ['target_type', 'target_id']),
                'ok' => $env($obj(['saved' => $ref('SavedItem'), 'created' => $bool])),
                'okDesc' => '201 حين أُنشئت، و200 (created=false) حين كانت محفوظةً سلفاً',
                'errors' => ['404', '422']],
            'mobile.saved.destroy' => ['tag' => 'collab', 'summary' => 'إزالةُ محفوظتي (لصاحبها وحده — غيرُها 404)',
                'ok' => $env($obj(['id' => $str, 'deleted' => $bool])), 'errors' => ['404']],

            // ── تقريرُ العملِ اليوميّ (§93) ──
            'mobile.work.today' => ['tag' => 'work', 'summary' => 'حالةُ امتثالِ يومي + بنودُه (self) — المفاتيحُ العلويّةُ القديمة + غلافٌ data/request_id مضاف',
                'params' => [['name' => 'date', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']]],
                'ok' => $ref('WorkToday'), 'errors' => ['404', '422'],
                'okDesc' => 'نجاح. 422 «لا ملفَ موظّف»: {error:"no_employee_profile", code:"BUSINESS_RULE_VIOLATION", message, details:{reason:"no_employee_profile"}, request_id} + X-Error-Code'],
            'mobile.work.daily_report' => ['tag' => 'work', 'summary' => 'مرادفُ work/today (العقدُ نفسُه)',
                'params' => [['name' => 'date', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']]],
                'ok' => $ref('WorkToday'), 'errors' => ['404', '422'],
                'okDesc' => 'نجاح. 422 «لا ملفَ موظّف»: {error:"no_employee_profile", code:"BUSINESS_RULE_VIOLATION", message, details:{reason:"no_employee_profile"}, request_id} + X-Error-Code'],

            'mobile.push.register' => ['tag' => 'push', 'bodyRequired' => true,
                'summary' => 'تسجيلُ رمزِ دفعٍ (dedupe عابرُ المستخدمين · F7) — التنصيبُ من الجلسة لا العميل',
                'params' => ['Idempotency-Key'],
                'body' => $obj(['platform' => ['type' => 'string', 'enum' => ['ios', 'android']],
                    'provider' => ['type' => 'string', 'nullable' => true, 'enum' => ['fcm', 'apns', null]],
                    'token' => ['type' => 'string', 'maxLength' => 512]], ['platform', 'token']),
                'ok' => $env($obj(['registered' => $bool, 'token' => $ref('PushTokenCard'), 'delivery' => $ref('DeliveryHint')])),
                'errors' => ['422']],
            'mobile.push.unregister' => ['tag' => 'push', 'bodyRequired' => true,
                'summary' => 'إبطالُ رمزِ دفعٍ لي وحدي (لا IDOR)',
                'body' => $obj(['provider' => ['type' => 'string', 'nullable' => true], 'token' => ['type' => 'string', 'maxLength' => 512]], ['token']),
                'ok' => $env($obj(['revoked' => $int])), 'errors' => ['422']],
            'mobile.client_errors' => ['tag' => 'health', 'bodyRequired' => true,
                'summary' => 'عطلٌ وقع في التطبيق يصل مركزَ الأخطاء. الخادمُ يحفظ شكلَ الرسالة وموضعَها لا نصَّها، و`stop` يعني: لا ترسل غيرَه اليوم',
                'body' => $obj(['kind' => ['type' => 'string', 'maxLength' => 200, 'description' => 'صنفُ الخطأ كما في `runtimeType`'],
                    'message' => ['type' => 'string', 'nullable' => true, 'maxLength' => 4000],
                    'trace' => ['type' => 'array', 'nullable' => true, 'maxItems' => 200, 'items' => ['type' => 'string', 'maxLength' => 1000]],
                    'screen' => ['type' => 'string', 'nullable' => true, 'maxLength' => 400, 'description' => 'مسارُ الشاشة بلا معرّف سجلّ'],
                    'release' => ['type' => 'string', 'nullable' => true, 'maxLength' => 40], 'platform' => ['type' => 'string', 'nullable' => true, 'enum' => ['android', 'ios', null]],
                    'os' => ['type' => 'string', 'nullable' => true, 'maxLength' => 40],
                    'native' => MobileCrashSpec::native()]),
                'ok' => $env($obj(['kept' => $bool, 'stop' => $bool])), 'errors' => ['413', '422']],
            'mobile.push.admin.status' => ['tag' => 'push', 'summary' => 'حالةُ الدفعِ (للمالك) — صادقةٌ بلا سرّ (NOT_CONFIGURED)',
                'ok' => $env($obj(['push' => $ref('PushStatus')])), 'errors' => ['403']],
            'mobile.push.admin.test' => ['tag' => 'push', 'summary' => 'اختبارُ الدفعِ (للمالك) — يقول not_configured بلا اعتماد (لا نجاحٌ مُزيَّف)',
                'body' => $obj([]), 'bodyRequired' => false,
                'ok' => $env($obj(['overall' => ['type' => 'string', 'enum' => ['not_configured', 'no_tokens', 'attempted']],
                    'configured' => $bool, 'driver' => $strN, 'tokens_tested' => $int,
                    'results' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]]])),
                'errors' => ['403']],

            // ── F · ملفّات/ماسح/موقع ──
            'mobile.files.upload_session' => ['tag' => 'files', 'bodyRequired' => true,
                'summary' => 'بدءُ جلسةِ رفعٍ مقطَّع (guardRecord + حاجزُ الامتداد + سقفُ الحجم)',
                'body' => $obj(['module' => $str, 'record_id' => $str, 'filename' => $str, 'mime' => $strN, 'size' => ['type' => 'integer', 'nullable' => true]],
                    ['module', 'record_id', 'filename']),
                'ok' => $env($obj(['session' => $str, 'chunk_size' => $int, 'max_parts' => $int, 'max_bytes' => $int, 'module' => $str, 'record_id' => $str])),
                'errors' => ['403', '404', '413', '422']],
            'mobile.files.upload_chunk' => ['tag' => 'files', 'bodyRequired' => true, 'bodyType' => 'multipart/form-data',
                'summary' => 'إلحاقُ قطعةٍ بالترتيب (i صفريّ) — من مجلّد صاحبها. أرسِلها POST: PHP قبل 8.4 لا يقرأ multipart في PUT',
                'body' => $obj(['i' => $int, 'chunk' => ['type' => 'string', 'format' => 'binary']], ['i', 'chunk']),
                'ok' => $env($obj(['session' => $str, 'received' => $int, 'next' => $int])), 'errors' => ['413', '422']],
            'mobile.files.upload_complete' => ['tag' => 'files', 'bodyRequired' => true,
                'summary' => 'تجميعُ القطع وإرفاقُها (Idempotency) — الجوهرُ المشترك: validateUpload+guardRecord+attach',
                'params' => ['Idempotency-Key'],
                'body' => $obj(['module' => $str, 'record_id' => $str, 'parts' => ['type' => 'integer', 'nullable' => true], 'filename' => $strN, 'kind' => $strN], ['module', 'record_id']),
                'ok' => $env($ref('AttachmentsResult')), 'errors' => ['403', '404', '422']],
            'mobile.files.attach' => ['tag' => 'files', 'bodyRequired' => true, 'bodyType' => 'multipart/form-data',
                'summary' => 'رفعٌ مفردٌ (multipart) — لا base64 ولا رابطٌ عامّ، Idempotency',
                'params' => ['Idempotency-Key'],
                'body' => $obj(['module' => $str, 'record_id' => $str, 'kind' => $strN,
                    'file' => ['type' => 'string', 'format' => 'binary'],
                    'files[]' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary']]], ['module', 'record_id']),
                'ok' => $env($ref('AttachmentsResult')), 'errors' => ['403', '404', '413', '422']],
            'mobile.files.download' => ['tag' => 'files', 'summary' => 'تنزيلٌ مُصادَق (guardRecord + حاجزُ الإصابة) — Content-Disposition: attachment، لا رابطٌ عامّ',
                'ok' => ['type' => 'string', 'format' => 'binary'], 'okDesc' => 'بايتاتُ الملف',
                'okType' => 'application/octet-stream', 'errors' => ['403', '404', '423']],
            'mobile.files.stream' => ['tag' => 'files', 'summary' => 'بثٌّ مُصادَق للعرض داخل التطبيق (صور/PDF) — Content-Disposition: inline + nosniff',
                'ok' => ['type' => 'string', 'format' => 'binary'], 'okDesc' => 'بايتاتُ الملف (inline)',
                'okType' => 'application/octet-stream', 'errors' => ['403', '404', '415', '423']],
            'mobile.identity.resolve' => ['tag' => 'scanner', 'summary' => 'المحلّلُ الموحّد (عهدة/باركود/سيريال) — بصلاحية المستخدم ونطاقه',
                'ok' => $obj(['type' => ['type' => 'string', 'enum' => ['asset', 'product', 'stock', 'none']],
                    'module' => $strN, 'id' => $strN, 'code' => $strN, 'name' => $strN, 'gtin' => ['type' => 'boolean', 'nullable' => true]]),
                'okDesc' => 'نتيجةُ الحلّ', 'errors' => ['403']],
            'mobile.tracking.start' => ['tag' => 'tracking', 'bodyRequired' => true,
                'summary' => 'بدءُ تتبّعٍ ميدانيٍّ بموافقةٍ صريحة (consent=true) — لأصحاب الدور الميدانيّ',
                'body' => $obj(['consent' => $bool, 'field_day' => $strN], ['consent']),
                'ok' => $env($obj(['session' => $str, 'status' => $str, 'started_at' => $str])),
                'okStatus' => '201', 'errors' => ['403', '422']],
            'mobile.tracking.points' => ['tag' => 'tracking', 'bodyRequired' => true,
                'summary' => 'استيعابُ دفعةِ نقاطٍ (Idempotency + منعُ تكرارٍ بنيويّ) — لجلستي حصراً',
                'params' => ['Idempotency-Key'],
                'body' => $obj(['points' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]]], ['points']),
                'ok' => $env(['type' => 'object', 'additionalProperties' => true]), 'errors' => ['403', '404', '422']],
            'mobile.tracking.end' => ['tag' => 'tracking', 'summary' => 'إنهاءُ الجلسةِ صراحةً (يمنع التتبّعَ الدائمَ الخفيّ)',
                'body' => $obj([]), 'bodyRequired' => false,
                'ok' => $env(['type' => 'object', 'additionalProperties' => true]), 'errors' => ['403', '404']],

            // ── G · المزامنة ──
            'mobile.sync' => ['tag' => 'sync', 'summary' => 'مزامنةٌ تزايُديّة يقودها تصنيفُ الوحدة (سجلّات+شواهدُ حذفٍ+مؤشّر، أو سياسةٌ صادقةٌ بلا سجلّ)',
                'params' => ['updated_since', 'cursor', 'limit'],
                'ok' => $env($ref('SyncPage')), 'errors' => ['403', '404', '422']],

            // ── D · CRUD + الإجراءات (catch-all {module}) ──
            'mobile.resource.actions' => ['tag' => 'actions', 'summary' => 'allowlist الانتقالات الصالحة لحالة السجل (لا «نفّذ أيَّ شيء»)',
                'ok' => $env($ref('ActionList')), 'errors' => ['403', '404']],
            'mobile.resource.run_action' => ['tag' => 'actions', 'bodyRequired' => false,
                'summary' => 'تنفيذُ إجراءٍ من الـallowlist (status/restore/restore-version/ack) — Idempotency + step-up إن لزم',
                'params' => ['Idempotency-Key'],
                'body' => $obj(['to' => $strN, 'status' => $strN, 'version' => ['type' => 'integer', 'nullable' => true]]),
                'ok' => $env(['type' => 'object', 'additionalProperties' => true]),
                'errors' => ['403', '404', '409', '422', '428']],
            'mobile.resource.index' => ['tag' => 'crud', 'summary' => 'قائمةُ سجلّاتِ وحدةٍ مُنطَّقة (hub_scope + تضييقُ السياق)',
                'params' => ['q', 'status', 'page', 'per', 'sort', 'dir', 'fields', 'updated_since', 'trash'],
                'ok' => self::withRefs(self::listEnvelope($ref('Record'))), 'errors' => ['403', '404']],
            'mobile.resource.store' => ['tag' => 'crud', 'bodyRequired' => true, 'created' => true,
                'summary' => 'إنشاءُ سجلٍّ (Idempotency-Key · مالكُ الجوال)',
                'params' => ['Idempotency-Key'], 'body' => $ref('RecordWrite'),
                'ok' => $env($ref('Record')), 'okStatus' => '201', 'errors' => ['403', '404', '409', '422', '428']],
            'mobile.resource.show' => ['tag' => 'crud', 'summary' => 'سجلٌّ واحدٌ بحقول الدور + ETag (نسخةُ السجل)',
                'params' => ['fields'], 'okHeaders' => ['ETag'],
                'ok' => $env($ref('Record')), 'errors' => ['403', '404']],
            'mobile.resource.update' => ['tag' => 'crud', 'bodyRequired' => true,
                'summary' => 'استبدالٌ كامل؛ محميٌّ بالموافقة ⇒ يُصفُّ طلباً (202 APPROVAL_REQUIRED) لا يُسدّ',
                'params' => ['If-Match'], 'body' => $ref('RecordWrite'),
                'ok' => $env($ref('Record')), 'errors' => ['403', '404', '409', '422', '428']],
            'mobile.resource.patch' => ['tag' => 'crud', 'bodyRequired' => true,
                'summary' => 'تعديلٌ جزئيّ (الحقول المُرسَلة)؛ محميٌّ ⇒ يُصفُّ طلباً (202)',
                'params' => ['If-Match'], 'body' => $ref('RecordWrite'),
                'ok' => $env($ref('Record')), 'errors' => ['403', '404', '409', '422', '428']],
            'mobile.resource.destroy' => ['tag' => 'crud', 'summary' => 'نقلٌ للسلة؛ محميٌّ ⇒ يُصفُّ طلباً (202)',
                'ok' => $env($obj(['deleted' => $bool])), 'errors' => ['403', '404', '409', '428']],
        ]
            // أفعالُ الميدان والموظّف (المرحلة ٣) — وصفاتُها في صنفِها المستقلّ
            + MobileOpenApiFieldOps::opMeta($ref, $env, $obj);
    }

    // ══════════════════════════ مخطّطاتٌ ومعاملاتٌ وردودُ أخطاء ══════════════════════════

    private static function schemas(): array
    {
        $s = ['type' => 'string'];
        $sN = ['type' => 'string', 'nullable' => true];
        $b = ['type' => 'boolean'];
        $i = ['type' => 'integer'];
        $dt = ['type' => 'string', 'format' => 'date-time', 'nullable' => true];

        return MobileOperationsSpec::schemas() + MobileWorkflowSpec::schemas() + MobileOpenApiFieldOps::schemas() + [
            'Error' => ['type' => 'object', 'required' => ['error', 'code', 'message'], 'properties' => [
                'error' => ['type' => 'string', 'description' => 'الرسالة (مفتاح التوافق القديم)'],
                'code' => ['type' => 'string', 'enum' => array_keys(Api::CODES)],
                'message' => $s,
                'details' => ['type' => 'object', 'additionalProperties' => true],
                'errors' => ['type' => 'object', 'description' => 'أخطاء التحقق بالحقل (422)', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
                'request_id' => $sN,
            ]],
            'ListMeta' => ['type' => 'object', 'properties' => [
                'page' => $i, 'per' => $i, 'total' => $i, 'last_page' => $i, 'has_more' => $b,
                'sort' => $s, 'dir' => ['type' => 'string', 'enum' => ['asc', 'desc']], 'status' => $sN,
            ]],
            'MobileUser' => ['type' => 'object', 'properties' => [
                'id' => $s, 'name' => $s, 'email' => $s, 'role' => $sN, 'is_owner' => $b,
            ]],
            'SessionTokens' => ['type' => 'object', 'properties' => [
                'access_token' => ['type' => 'string', 'description' => 'رمزُ الوصول (Bearer) — قصيرُ الأجل، يُعاد مرّةً'],
                'refresh_token' => ['type' => 'string', 'description' => 'رمزُ التحديث — لمرّة، يُدوَّر'],
                'token_type' => ['type' => 'string', 'enum' => ['Bearer']],
                'session_id' => $s, 'installation_id' => $s,
                'access_expires_at' => $dt, 'refresh_expires_at' => $dt, 'access_expires_in' => ['type' => 'integer', 'nullable' => true],
            ]],
            'SessionIssued' => ['allOf' => [
                ['$ref' => '#/components/schemas/SessionTokens'],
                ['type' => 'object', 'properties' => ['user' => ['$ref' => '#/components/schemas/MobileUser'],
                    'recovery_left' => ['type' => 'integer', 'nullable' => true, 'description' => 'كم رمزَ استردادٍ بقي لمن دخل الآن بواحدٍ منها، و`null` لمن دخل بغيره']]],
            ]],
            'SessionRow' => ['type' => 'object', 'properties' => [
                'id' => $s, 'platform' => $sN, 'app_version' => $sN, 'device_model' => $sN, 'os_version' => $sN,
                'last_used_at' => $dt, 'last_ip' => $sN, 'created_at' => $dt, 'revoked_at' => $dt,
                'active' => $b, 'current' => $b,
            ]],
            'DeepLinkTarget' => ['type' => ['object', 'null'], 'description' => 'الوجهةُ القانونيّة — أو null (يعود التطبيقُ لقائمة الإشعارات)',
                'properties' => [
                    'module' => $s, 'id' => $s,
                    'action' => ['type' => 'string', 'enum' => ['show'], 'description' => 'الفعلُ القانونيّ — لا اسمَ شاشةِ جوالٍ صلب'],
                ]],
            'AppConfig' => ['type' => 'object', 'properties' => [
                'mobile_api_version' => $s, 'server_time' => $s, 'timezone' => $s,
                'maintenance' => $b, 'maintenance_message' => $sN, 'lockdown' => $b, 'login_available' => $b,
                'version_gate' => ['$ref' => '#/components/schemas/VersionGate'],
                'update_required' => $b, 'support_url' => $sN,
                'store_urls' => ['type' => 'object', 'properties' => ['ios' => $sN, 'android' => $sN]],
            ]],
            'VersionGate' => ['type' => 'object', 'description' => 'فارغٌ = لا حجب (نسخُ التطوير تمرّ)', 'properties' => [
                'ios' => ['type' => 'object', 'properties' => ['min' => $sN, 'latest' => $sN]],
                'android' => ['type' => 'object', 'properties' => ['min' => $sN, 'latest' => $sN]],
                'force_update' => $b,
            ]],
            'ContextDimension' => ['type' => 'object', 'properties' => [
                'restricted' => $b, 'active' => $sN, 'count' => $i, 'has_more' => $b,
                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => $s, 'name' => $s]]],
            ]],
            'Bootstrap' => ['type' => 'object', 'properties' => [
                'user' => ['$ref' => '#/components/schemas/MobileUser'],
                'context' => ['type' => 'object', 'properties' => [
                    'companies' => ['$ref' => '#/components/schemas/ContextDimension'],
                    'clients' => ['$ref' => '#/components/schemas/ContextDimension'],
                ]],
                'feature_flags' => ['type' => 'object', 'additionalProperties' => $b,
                    'description' => 'أعلامٌ آمنةٌ لهويّة المُنادي — تقود العرضَ لا التخويل (الخادمُ يعيد الفحص)'],
                'timezone' => $s,
                'versions' => ['type' => 'object', 'properties' => ['app' => $s, 'mobile_api' => $s, 'schema' => $s]],
                'unread_notifications' => $i,
                'nav' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
                'schema_version' => $s, 'server_time' => $s,
            ]],
            'SchemaModule' => ['type' => 'object', 'properties' => [
                'key' => $s, 'label' => $s,
                'sync_class' => ['type' => 'string', 'enum' => (array) config('hub.mobile_sync.classes', [])],
                'can' => ['type' => 'object', 'properties' => ['v' => $b, 'a' => $b, 'e' => $b, 'd' => $b]],
                'reads' => ['type' => 'boolean', 'description' => 'لهذا المستخدم أن يرى من قرأ سجلّاتِ الوحدة (`GET {module}/{id}/reads`)'],
                'fields' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'key' => $s, 'label' => $s, 'type' => $s, 'required' => $b, 'ref' => $sN,
                    'multi' => $b, 'options' => ['type' => 'array', 'items' => $s, 'nullable' => true],
                    'hint' => $sN, 'readonly' => $b,
                    'ordered' => ['type' => 'boolean', 'description' => 'متعدّدٌ يُكتب بترتيبه: أرسل المعرّفاتِ بترتيب الاختيار'],
                ]]],
            ]],
            'ApprovalCard' => ['type' => 'object', 'properties' => [
                'id' => $s, 'title' => $s, 'type' => $sN, 'status' => $s, 'op' => $sN, 'amount' => $sN, 'currency' => $sN,
                'due' => $sN, 'reason' => $sN, 'requested_by' => $sN, 'masked' => ['type' => 'array', 'items' => $s],
                'target' => ['type' => ['object', 'null'], 'properties' => ['module' => $s, 'id' => $s]],
                'record_version' => ['nullable' => true], 'created_at' => $dt, 'expires_at' => $dt,
                'waiting_on' => ['type' => 'string', 'nullable' => true, 'description' => 'في `?mine=1` وحدَها: عند من الدورُ الآن في طلبٍ متتابع. null حيث يحسم أيُّ عضوٍ وحدَه'],
            ]],
            // التفصيل: البطاقةُ وما يلزم للقرار. `changes` بحقِّ القارئ، و`hidden_changes` عددُ ما لا يراه
            'ApprovalDetail' => ['allOf' => [['$ref' => '#/components/schemas/ApprovalCard'], ['type' => 'object', 'properties' => [
                'chain' => ['type' => ['object', 'null'], 'description' => 'سلسلةٌ متتابعة: يوافق كلٌّ في دوره. null حيث يحسم أيُّ عضوٍ وحدَه', 'properties' => [
                    'step' => $i, 'of' => $i, 'turn' => $sN, 'turn_name' => $sN,
                    'instead_of' => ['type' => 'string', 'nullable' => true, 'description' => 'موافقةُ مالك النظام تأخذ خطوةَ هذا الشخص وتُسجَّل استثناءً: يُقال له قبل التأكيد'],
                    'blocked' => ['type' => 'string', 'nullable' => true, 'description' => 'لماذا لا يوافق القارئُ الآن'],
                    'can_reject' => ['type' => 'boolean', 'description' => 'مالكُ النظام يرفض ولو لم تجز له الموافقة'],
                    'steps' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'n' => $i, 'user_id' => $s, 'name' => $s, 'state' => ['type' => 'string', 'enum' => ['done', 'now', 'wait', 'refused', 'closed']],
                        'by' => ['type' => 'string', 'nullable' => true, 'description' => 'من أخذها إن لم يكن صاحبَها'], 'at' => $dt, 'able' => $b]]]]],
                'can_decide' => $b, 'can_reject' => $b, 'can_withdraw' => $b, 'can_take_back' => $b, 'take_back_blocked' => $sN,
                'decide_blocked' => ['type' => 'string', 'nullable' => true, 'description' => 'لماذا لا يعتمد من ينتظره الطلب، وله أن يرفضه: أحدُهما يعرف كلمةَ مرور الآخر'],
                'decided_by' => $sN, 'decided_at' => $dt, 'decision_note' => $sN, 'version' => $i,
                'content_digest' => ['type' => 'string', 'description' => 'أعِده في `seen_digest` مع القرار: يُردّ ٤٠٩ إن تغيّر ما عُرض'],
                'changes' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'key' => $s, 'label' => $s, 'current' => $s, 'requested' => $s, 'applies' => $b,
                    'why' => ['type' => 'string', 'nullable' => true, 'description' => 'لماذا لا يُكتب باعتماد القارئ حين تكون `applies` كاذبة']]]],
                'hidden_changes' => $i,
                'closed' => ['type' => ['object', 'null'], 'properties' => ['as' => $s, 'label' => $s, 'at' => $dt, 'note' => $sN, 'superseded_by' => $sN]],
                'history' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'action' => $s, 'label' => $s, 'by' => $sN, 'at' => $dt, 'note' => $sN]]],
            ]]]],
            'ApprovalDecision' => ['type' => 'object', 'properties' => [
                'code' => ['type' => 'string', 'enum' => ['approved', 'step_approved', 'rejected', 'withdrawn', 'taken_back'],
                    'description' => '`step_approved`: خطوةٌ في سلسلةٍ متتابعة، والطلبُ ما زال ينتظر من بعدها'], 'message' => $s, 'did' => $sN,
                'approval' => ['type' => ['object', 'null'], 'properties' => ['id' => $s, 'status' => $s]],
            ]],
            'Home' => ['type' => 'object', 'properties' => [
                'my_work' => ['type' => 'object', 'additionalProperties' => true],
                'due' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
                'approvals' => ['type' => 'object', 'properties' => ['count' => $i]],
                'attention' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
                'recent' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
                'projects' => ['type' => 'object', 'additionalProperties' => true],
                'notifications' => ['type' => 'object', 'properties' => ['unread' => $i]],
                'server_time' => $s,
            ]],
            'SearchHit' => ['type' => 'object', 'properties' => [
                'module' => $s, 'id' => $s, 'name' => $s, 'label' => $s,
            ]],
            'Prefs' => ['type' => 'object', 'properties' => [
                'notify' => ['type' => 'object', 'properties' => [
                    'mute' => ['type' => 'array', 'items' => $s],
                    'muteable' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => $s, 'label' => $s, 'muted' => $b]]],
                ] + self::channelProps($s)],
                'pins' => ['type' => 'object', 'additionalProperties' => true],
            ]],
            'Notification' => ['type' => 'object', 'properties' => [
                'id' => $s, 'kind' => $s, 'text' => $sN, 'read' => $b, 'module' => $sN, 'record_id' => $sN,
                'target' => ['$ref' => '#/components/schemas/DeepLinkTarget'], 'screen' => ['$ref' => '#/components/schemas/AppScreen'],
                'escalated' => ['type' => 'boolean', 'description' => 'إشعارُ تصعيد، أو تذكيرٌ بعده'],
                'alert' => ['$ref' => '#/components/schemas/AlertStanding'], 'created_at' => $dt,
            ]],
            'AlertStanding' => ['type' => 'object', 'nullable' => true, 'description' => 'حالُ التنبيه وراء الإشعار. فارغٌ حين لا تنبيهَ وراءه، أو حين لا يُصعَّد ما لم يُقرّ به أحد (`notify.escalate_up_hours`)',
                'properties' => ['status' => ['type' => 'string', 'enum' => ['triggered', 'acknowledged', 'resolved']], 'acknowledged_by' => $sN, 'acknowledged_at' => $dt, 'can_acknowledge' => $b]],
            'AskQuestion' => ['type' => 'object', 'description' => 'سؤالٌ مكتوب (`q`)، أو سجلٌّ مفتوح (`module` و`id` معاً) يصوغ الخادمُ السؤالَ عنه حين تُترك `q`. و`thread` متابعة. وسجلٌّ ليس لك أو لا وجودَ له ٤٠٤',
                'properties' => ['q' => ['type' => 'string', 'nullable' => true, 'maxLength' => \App\Support\Ai\Ask\AskPolicy::MAX_QUESTION_CHARS], 'thread' => $sN,
                    'module' => ['type' => 'string', 'nullable' => true, 'maxLength' => 40], 'id' => ['type' => 'string', 'nullable' => true, 'maxLength' => 64]]],
            'AskQuestionWithFile' => ['description' => 'السؤالُ نفسُه ومعه ملفّ: PDF بنصٍّ مضمَّن أو نصّ، ضمن `file_limits` من `GET ask/threads`. يُقرأ نصُّه ولا يُحفظ أصلُه، ويبقى مع محادثته حتى تُمحى أو يُرفَق غيرُه. وما لا يُقرأ يعود `ok=false` و`failure`: '
                . implode(' · ', array_filter(\App\Support\Ai\Ask\AskFailures::CODES, fn (string $c) => str_starts_with($c, 'FILE_'))),
                'allOf' => [['$ref' => '#/components/schemas/AskQuestion'], ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]]],
            'AskFile' => ['type' => 'object', 'nullable' => true, 'description' => 'الملفُّ الذي عنه المحادثة. و`unread_pages` صفحاتٌ لم يُقرأ نصُّها، وتُقال في `answer` أيضاً',
                'properties' => ['name' => $s, 'size' => ['type' => 'string', 'description' => 'بالكلام: «12 صفحةً»'], 'pages' => ['type' => 'integer', 'nullable' => true, 'description' => 'فارغةٌ لملفٍّ لا صفحاتَ له'], 'unread_pages' => ['type' => 'array', 'items' => $i]]],
            'AskAbout' => ['type' => 'object', 'nullable' => true, 'description' => 'السجلُّ الذي عنه السؤالُ أو المحادثة، بعنوانه الآن. و`available=false`: ليس متاحاً لك الآن (سُحب، أو خارجَ الشركةِ المختارة في التطبيق)، فلا تُكمَل محادثتُه',
                'properties' => ['module' => $s, 'id' => $sN, 'label' => $s, 'noun' => ['type' => 'string', 'description' => 'كيف يُسمّى في الجملة: «هذا العقد»'], 'title' => $sN, 'available' => $b]],
            'AskWaiting' => ['type' => 'object', 'nullable' => true, 'description' => '«ماذا ينتظرني؟» يُجاب من «صندوقي» بلا نموذج ولو كان الذكاءُ مطفأً (`feature_flags.can_ask_waiting`). و`answer` نصُّه كاملاً، وهذه عناصرُه بوجهاتها، الأعجلُ أوّلاً. وعنصرٌ بلا `title` لا يُسمّى لقارئه',
                'properties' => ['lead' => $s, 'more' => ['type' => 'integer', 'description' => 'ما بقي في الصندوق غيرَ مذكور'], 'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'kind' => $s, 'label' => $s, 'title' => $sN, 'due' => $sN, 'days' => ['type' => 'integer', 'nullable' => true, 'description' => 'الأيامُ إلى الموعد، وسالبةٌ لما فات'], 'when' => ['type' => 'string', 'description' => 'الموعدُ بالكلام، أو أنه محجوبٌ عن دوره، وقد يكون فارغاً'],
                    'target' => ['$ref' => '#/components/schemas/DeepLinkTarget'], 'screen' => ['$ref' => '#/components/schemas/AppScreen']]]]]],
            'AskBlock' => MobileAskSpec::block(),
            'AskFigureSet' => ['type' => 'object', 'description' => 'ما قاسته أداةٌ وبُني عليه الجواب: تعريفُه وفترتُه وشاشتُه. و`value` فارغةٌ في الجواب المحفوظ',
                'properties' => ['screen' => ['$ref' => '#/components/schemas/AppScreen'], 'can_follow_up' => $b, 'title' => $sN + ['description' => 'تقريرٌ دلّ عليه الجوابُ بلا أرقام (و`items` فارغة)'], 'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'label' => $s, 'value' => $sN, 'unit' => $s, 'currency' => $sN, 'definition' => $s, 'from' => $sN, 'to' => $sN, 'as_of' => $sN,
                    'as_of_text' => ['type' => 'string', 'description' => 'عمرُ الرقم بالكلام، ويُعرض بجانبه دائماً: «البياناتُ حتى 2026-12-30 11:50»'],
                    'age' => ['type' => 'string', 'enum' => \App\Support\Ai\Ask\FigureAge::AGES, 'description' => 'حيٌّ من Hub، أو معروفٌ إلى متى، أو مصدرُه متأخر، أو لا يُعرف عمرُه. والأخيران يُبرزان، وجملتُهما في `answer` نفسِه'],
                    'expected' => $b + ['description' => '`true` = متوقَّعٌ لم يحصل، وتعريفُه أساسُه. ويغيب عن المقيس']]]]]],
            'AppScreen' => ['type' => 'object', 'nullable' => true, 'description' => 'شاشةٌ لا سجلَّ وراءها (مبيعاتُ شركةٍ في فترة، أو دفاترُها و`params.view` أيُّ شاشاتها، أو مخزونُها أو صنفٌ منه، أو عملاؤها، أو التزاماتُها ومخاطرُها، أو خطّةٌ معرّفُها في `params.id`، أو كيانٌ قانونيٌّ معرّفُه في `params.id`، أو موظفٌ رقميٌّ معرّفُه في `params.id`، أو تقريرٌ من الكتالوج مفتاحُه في `params.report`، أو إلى أين تتجه، أو «الموصلات» أو حسابٌ فيها أو مصدرٌ معرّفُه في `params.id`، أو المطلوبُ في المتاجر، أو مراجعةُ المصادر، أو السوقُ أو الحضورُ أو القيمةُ أو العملياتُ وما تحتها، أو المصادرُ شهراً بشهر، أو ما تغيّر أو تغيّرٌ معرّفُه في `params.id`) — وغيرُ المعروف منها يُعامَل كغيابها',
                'properties' => ['name' => ['type' => 'string', 'enum' => ['sales', 'books', 'stock', 'stock_item', 'customers', 'compliance', 'plan', 'workforce', 'report', 'outlook', 'connect', 'connect_account', 'connect_source', 'store_sales', 'source_review', 'market', 'market_pages', 'rival', 'markets', 'market_entry', 'presence', 'value', 'improvement', 'processes', 'process', 'law_entity', 'sources', 'changes', 'change']], 'params' => ['type' => 'object', 'additionalProperties' => $s]]],
            'Comment' => ['type' => 'object', 'properties' => [
                'id' => $s, 'parent_id' => $sN, 'user' => ['$ref' => '#/components/schemas/UserRef'],
                'body' => $s, 'mentions' => ['type' => 'array', 'items' => $s], 'internal' => $b, 'pinned' => $b,
                'resolved' => $b, 'edited' => $b, 'task_id' => $sN, 'has_attachment' => $b,
                'attachment' => ['$ref' => '#/components/schemas/MessageAttachment'],
                'reactions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['emoji' => $s, 'count' => $i, 'mine' => $b]]],
                'created_at' => $dt, 'replies' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
            ]],
            'UserRef' => ['type' => 'object', 'properties' => ['id' => $s, 'name' => $s]],
            'DmThread' => ['type' => 'object', 'properties' => [
                'user' => ['$ref' => '#/components/schemas/UserRef'], 'unread' => $i,
                'last' => ['type' => 'object', 'properties' => ['id' => $s, 'mine' => $b, 'excerpt' => $s, 'read' => $b, 'created_at' => $dt]],
            ]],
            'DmMessage' => ['type' => 'object', 'properties' => [
                'id' => $s, 'from_id' => $s, 'to_id' => $s, 'mine' => $b, 'body' => $sN, 'deleted' => $b,
                'has_attachment' => $b, 'attachment' => ['$ref' => '#/components/schemas/MessageAttachment'],
                'read' => $b, 'created_at' => $dt,
                'reactions' => ['$ref' => '#/components/schemas/Reactions'],
            ]],
            'Reactions' => ['type' => 'array', 'description' => 'ملخّصُ التفاعلات — مرتّبٌ بقائمةِ الرموزِ الثابتة؛ فارغٌ للمحذوفة',
                'items' => ['type' => 'object', 'properties' => ['emoji' => $s, 'count' => $i, 'mine' => $b]]],
            'ChannelEvent' => ['type' => 'object', 'properties' => [
                'type' => $s, 'id' => $s, 'parent_id' => $sN, 'user_id' => $s, 'author' => $sN, 'body' => $s,
                'edited' => $b, 'created_at' => $dt, 'reactions' => ['$ref' => '#/components/schemas/Reactions'],
            ]],
            'DmEvent' => ['type' => 'object', 'properties' => [
                'type' => ['type' => 'string', 'enum' => ['message.created', 'message.deleted']], 'id' => $s, 'mine' => $b,
                'body' => $sN, 'deleted' => $b, 'edited' => $b, 'created_at' => $dt,
                'reactions' => ['$ref' => '#/components/schemas/Reactions'],
            ]],
            'SavedTarget' => ['type' => ['object', 'null'], 'description' => 'وجهةٌ قانونيّة — موجودةٌ حين available=true وحدَه. comment: القناةُ module=channel وrecord_id=معرّفُ المحادثة (يُفتح بـcomments?module=channel&record=)، والعامّةُ module=feed وrecord_id=null، والوحدةُ {module, record_id}. dm: user_id = الطرفُ الآخر (dm/threads/{user_id}/messages)',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['comment', 'dm']],
                    'module' => $s, 'record_id' => $sN, 'comment_id' => $s, 'parent_id' => $sN,
                    'user_id' => $s, 'message_id' => $s,
                ]],
            'SavedItem' => ['type' => 'object', 'properties' => [
                'id' => $s, 'type' => ['type' => 'string', 'enum' => ['comment', 'dm']], 'available' => $b,
                'title' => $sN, 'author' => $sN, 'note' => $sN, 'saved_at' => $dt,
                'target' => ['$ref' => '#/components/schemas/SavedTarget'],
            ]],
            'WorkToday' => ['type' => 'object', 'description' => 'المفاتيحُ العلويّةُ (compliance/entries/submit_hint) عقدٌ قائم؛ و`data` نسخةٌ منها بالغلاف الموحَّد + `request_id` (إضافيّ)',
                'properties' => [
                    'compliance' => ['type' => 'object', 'additionalProperties' => true],
                    'entries' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
                    'submit_hint' => ['type' => 'object', 'properties' => ['method' => $s, 'path' => $s, 'note' => $s]],
                    'data' => ['type' => 'object', 'properties' => [
                        'compliance' => ['type' => 'object', 'additionalProperties' => true],
                        'entries' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
                        'submit_hint' => ['type' => 'object', 'additionalProperties' => true],
                    ]],
                    'request_id' => $sN,
                ]],
            'PushTokenCard' => ['type' => 'object', 'properties' => [
                'id' => $s, 'platform' => $s, 'provider' => $sN, 'installation_id' => $s, 'confirmed_at' => $dt, 'revoked' => $b,
            ]],
            'DeliveryHint' => ['type' => 'object', 'properties' => ['configured' => $b, 'driver' => $sN]],
            'PushStatus' => ['type' => 'object', 'properties' => [
                'driver' => $sN, 'configured' => $b, 'requested' => $sN,
                'has_project_id' => $b, 'has_access_token' => $b,
            ]],
            'AttachmentsResult' => ['type' => 'object', 'properties' => [
                'module' => $s, 'record_id' => $s, 'count' => $i,
                'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'id' => $s, 'original_name' => $sN, 'mime' => $sN, 'size' => $i, 'checksum' => $sN, 'kind' => $sN,
                    'created_at' => $dt,
                    'download' => ['type' => 'string', 'description' => 'مسارٌ نسبيٌّ لنقطةٍ مُصادَقة — لا رابطٌ عامّ'],
                    'stream' => ['type' => 'string', 'description' => 'مسارٌ نسبيٌّ لنقطةٍ مُصادَقة — لا رابطٌ عامّ'],
                ]]],
            ]],
            'SyncPage' => ['type' => 'object', 'properties' => [
                'module' => $s,
                'sync_class' => ['type' => 'string', 'enum' => (array) config('hub.mobile_sync.classes', [])],
                'cacheable' => $b,
                'conflict_token' => ['type' => 'boolean', 'description' => 'INCREMENTAL: السجلّ يحمل version، والكتابةُ If-Match'],
                'records' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Record']],
                'tombstones' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => $s, 'deleted_at' => $dt]]],
                'has_tombstones' => $b, 'next_cursor' => $sN, 'has_more' => $b,
                'sync_version' => $s + ['description' => 'تغيّرُها عمّا حُفظ يوجب مزامنةً كاملةً من الصفر: تبدّل العقد، أو تغيّرت شركاتُ من تحدّه منحٌ بموعد'],
                'server_time' => $s,
            ]],
            'ActionList' => ['type' => 'object', 'properties' => [
                'module' => $s, 'id' => $s, 'status' => $sN, 'trashed' => $b, 'version' => ['type' => 'integer', 'nullable' => true],
                'actions' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'action' => $s, 'to' => $sN, 'label' => $s,
                    'requires_approval' => ['type' => 'boolean', 'nullable' => true],
                    'needs' => ['type' => 'array', 'items' => $s, 'nullable' => true],
                ]]],
            ]],
            'Record' => ['type' => 'object', 'description' => 'سجلٌّ ديناميّ — حقولُه من مخطّطِ الوحدة (GET schema/modules) بحقول دور المستخدم',
                'properties' => ['id' => $s, 'version' => ['type' => 'integer', 'readOnly' => true]], 'additionalProperties' => true],
            'RecordWrite' => ['type' => 'object', 'description' => 'حمولةُ كتابةٍ — مفاتيحُ الحقول القابلة للكتابة من مخطّطِ الوحدة',
                'additionalProperties' => true],
        ];
    }

    private static function parameters(): array
    {
        return [
            'page' => ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
            'per' => ['name' => 'per', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25]],
            'per_module' => ['name' => 'per_module', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'default' => 3]],
            'limit' => ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1], 'description' => 'حجمُ الصفحة (سقفٌ صلبٌ حسب النقطة)'],
            'q' => ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'نصُّ البحث (حرفان فأكثر)'],
            'status' => ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'ترشيحٌ بحالة الوحدة'],
            'sort' => ['name' => 'sort', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'مفتاحُ حقلٍ ظاهر أو created_at/updated_at؛ بادئة «-» للتنازلي'],
            'dir' => ['name' => 'dir', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'desc']],
            'fields' => ['name' => 'fields', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'مفاتيحُ حقولٍ مفصولةٌ بفاصلة — يُعاد id + المطلوب'],
            'trash' => ['name' => 'trash', 'in' => 'query', 'schema' => ['type' => 'boolean'], 'description' => 'السلة — يتطلب صلاحية الحذف'],
            'unread' => ['name' => 'unread', 'in' => 'query', 'schema' => ['type' => 'boolean'], 'description' => 'قصرٌ على غير المقروء'],
            'cursor' => ['name' => 'cursor', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'مؤشّرٌ معتِمٌ للصفحة التالية (لا يوسّع النطاق)'],
            'updated_since' => ['name' => 'updated_since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date-time'], 'description' => 'للمزامنة التزايُدية'],
            'module_q' => ['name' => 'module', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'مفتاحُ الوحدة (channel/feed/وحدةٌ مسجَّلة)'],
            'record_q' => ['name' => 'record', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'معرّفُ السجل (أو record_id) — يُترك للقنوات العامّة'],
            'Idempotency-Key' => ['name' => 'Idempotency-Key', 'in' => 'header', 'schema' => ['type' => 'string', 'maxLength' => 120],
                'description' => 'إعادةُ الطلب نفسِه بالمفتاح نفسِه تعيد الردَّ المخزَّن (X-Idempotent-Replay: true) — مالكُه جلسةُ الجوال (لا يُعاد ردُّ مستخدمٍ لآخر)'],
            'If-Match' => ['name' => 'If-Match', 'in' => 'header', 'schema' => ['type' => 'string'],
                'description' => 'نسخةُ السجل من ETag — تخالفٌ يردّ 409 VERSION_CONFLICT'],
            'If-None-Match' => ['name' => 'If-None-Match', 'in' => 'header', 'schema' => ['type' => 'string'],
                'description' => 'بصمةٌ سابقة — تطابقٌ يردّ 304 بلا جسم'],
        ];
    }

    private static function errorResponses(): array
    {
        $err = fn (string $d) => ['description' => $d, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]];

        return [
            '202' => $err('APPROVAL_REQUIRED — العمليةُ صُفَّت للمعتمدين (details.approval = {module, id})'),
            '401' => $err('UNAUTHENTICATED | MFA_REQUIRED | REFRESH_TOKEN_INVALID | SESSION_REVOKED'),
            '403' => $err('FORBIDDEN | ACCOUNT_RESTRICTED | LOCKDOWN'),
            '404' => $err('RESOURCE_NOT_FOUND'),
            '409' => $err('VERSION_CONFLICT | APPROVAL_REQUIRED | IDEMPOTENCY_IN_PROGRESS | CONFLICT'),
            '413' => $err('PAYLOAD_TOO_LARGE'),
            '415' => $err('نوعُ المحتوى غير مدعومٍ للبثّ (يُنزَّل بدلاً منه)'),
            '422' => $err('VALIDATION_FAILED | IDEMPOTENCY_KEY_REUSED | BUSINESS_RULE_VIOLATION'),
            '423' => $err('LOCKED — الملفُّ مُصابٌ أو الفعلُ مُجمَّد'),
            '426' => $err('APP_UPDATE_REQUIRED'),
            '428' => $err('STEP_UP_REQUIRED (details.purpose/method)'),
            '429' => $err('RATE_LIMITED (راجع Retry-After)'),
            '500' => $err('INTERNAL_ERROR'),
            '503' => $err('MAINTENANCE | LOCKDOWN | SERVICE_UNAVAILABLE'),
        ];
    }

    private static function tags(): array
    {
        $t = [
            'meta' => 'المواصفة والصحّة',
            'auth' => 'المصادقة والجلسات والتصعيد',
            'context' => 'السياق والإقلاع',
            'schema' => 'المخطّط المُنطَّق',
            'crud' => 'سجلّاتُ الوحدات (قراءة/كتابة)',
            'actions' => 'إجراءاتُ السجل (allowlist)',
            'approvals' => 'الاعتمادات',
            'home' => 'مساحةُ العمل',
            'search' => 'البحث',
            'ask' => '«اسأل Hub» — المساعدُ القارئ وذاكرةُ محادثاته',
            'prefs' => 'التفضيلات والمثبّتات',
            'notifications' => 'الإشعارات',
            'comments' => 'التعليقات',
            'dm' => 'الرسائل المباشرة',
            'collab' => 'تكافؤُ التعاون (حاويات · منذ · كتابة · حضور · تفاعلات · محفوظات)',
            'work' => 'تقريرُ العملِ اليوميّ',
            'push' => 'دفعُ الإشعارات',
            'files' => 'الملفّات (رفع/تنزيل مُصادَق)',
            'scanner' => 'الماسح (QR/سيريال)',
            'tracking' => 'التتبّع الميدانيّ (بموافقة)',
            'sync' => 'المزامنة التزايُدية',
            'health' => 'الصحّة',
        ] + MobileOperationsSpec::tags() + MobileWorkflowSpec::tags() + MobileOpenApiFieldOps::TAGS;
        $out = [];
        foreach ($t as $name => $desc) $out[] = ['name' => $name, 'description' => $desc];

        return $out;
    }

    // ══════════════════════════ توثيقُ العقود العرضيّة (x-*) ══════════════════════════

    /** أكوادُ الجوال الأربعة المُضافة فوق العقد الموحّد (لا يُعاد تسميةُ كودٍ قائم) */
    private static function mobileCodes(): array
    {
        $out = [];
        foreach ([Api::MFA_REQUIRED, Api::REFRESH_TOKEN_INVALID, Api::SESSION_REVOKED, Api::APP_UPDATE_REQUIRED] as $c) {
            $out[$c] = Api::CODES[$c] ?? '';
        }

        return $out;
    }

    private static function authFlowDoc(): array
    {
        return [
            'type' => 'first_party_session',
            'independent_of' => '/api/v1 (ApiToken — مفتاحُ التكامل، غيرُ مَمسوس)',
            'access_token' => ['transport' => 'Authorization: Bearer', 'storage' => 'sha256 خادميّاً', 'lifetime' => 'قصير (setting mobile.access_ttl_min)', 'device_bound' => true, 'never_logged' => true],
            'refresh_token' => ['single_use' => true, 'rotation' => true, 'reuse_defense' => 'إعادةُ استعمالِ رمزٍ مُدوَّرٍ ⇒ إبطالُ العائلة + SecurityRadar + تنبيهٌ أمنيّ', 'error' => Api::REFRESH_TOKEN_INVALID],
            'account_gates' => ['نظيرُ ApiAuth/الويب: موقوف/منتهٍ/مقفول/حصرُ عناوين/قفلُ طوارئ — بعد إثبات الاعتماد وحدَه (لا أوراكل تعداد)'],
            'mfa' => ['methods' => ['totp', 'recovery'], 'reasons' => ['code_required' => 'صحّت كلمةُ المرور ويُطلب الرمز', 'code_invalid' => 'الرمزُ خاطئٌ والتحدّي باقٍ', 'challenge_expired' => 'انتهى التحدّي أو استُعمل: يُعاد تسجيلُ الدخول'], 'note' => 'recovery رمزُ استردادٍ يُرسل في الخانة نفسها `code`، ويُعلن في details.methods لمن بقي له رمز. وwebauthn غيرُ مُعلَنٍ حتى يُبنى دورانُه للجوال (لا قدرةٌ مُختلَقة · F10)', 'code' => Api::MFA_REQUIRED],
            'step_up' => ['bound_to' => 'user+mobile_session+purpose+expiry', 'methods' => ['totp', 'password'], 'code' => Api::STEP_UP_REQUIRED],
            'biometrics' => 'جانبُ التطبيق فقط — الخادمُ لا يستقبل قوالبَ حيويّة قط',
        ];
    }

    /**
     * **عقدُ الرابطِ العميق القانونيّ** — H.3. الوجهةُ `{module,id,action}` (مصدرُها
     * الواحدُ `App\Support\Collaboration\NotificationLink::target`)، وترميزُها في رابطٍ عالميّ.
     */
    private static function deepLinkDoc(): array
    {
        return [
            'canonical' => ['module' => 'string (مفتاحُ وحدةٍ مسجَّلة)', 'id' => 'string (UUID)', 'action' => 'show'],
            'source_of_truth' => 'App\\Support\\Collaboration\\NotificationLink::target() — نفسُها التي تصدرها notifications/{id}/target والبحثُ واللوحة',
            'null_semantics' => 'target=null ⇒ لا وجهةَ سجلٍّ (يعود التطبيقُ لقائمة الإشعارات) — نظيرُ الويب',
            'no_hardcoded_screens' => true,
            'universal_link_encoding' => [
                'path_template' => '/m/{module}/{id}',
                'with_action' => '/m/{module}/{id}/{action} (action=show هو الافتراض فيُحذَف)',
                'host' => 'راجع x-not-configured.universal_links (NOT_CONFIGURED حتى يُصدَر النطاق)',
                'well_known' => ['/.well-known/apple-app-site-association', '/.well-known/assetlinks.json'],
            ],
            'emitted_by' => [
                'GET notifications/{id}/target',
                'POST notifications/{id}/read',
                'GET notifications (كلُّ عنصر)',
                'GET search (كلُّ نتيجة {module,id})',
                'GET home (عناصرُ my_work/due/attention/recent/projects)',
                'GET approvals (target للسجل الهدف)',
            ],
        ];
    }

    /** قناةُ كلِّ نوعٍ من الإشعارات: `locked` لا يُطفأ، و`closed` سببُ قناةٍ لا تعمل لصاحبها @param array<string, mixed> $s @return array<string, mixed> */
    private static function channelProps(array $s): array
    {
        $list = ['type' => 'array', 'items' => $s];
        $each = fn (array $more) => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => $s, 'label' => $s] + $more]];

        return ['channels' => $each(['closed' => ['type' => 'string', 'nullable' => true]]), 'types' => $each(['on' => $list, 'locked' => $list]),
            'quiet' => ['type' => 'object', 'description' => 'ساعاتُ الهدوء بتوقيت المنشأة (للعرض)', 'properties' => ['on' => ['type' => 'boolean'], 'from' => ['type' => 'integer'], 'to' => ['type' => 'integer']]]];
    }

    /**
     * **الإعداداتُ الخارجيّةُ الغائبة — NOT_CONFIGURED صدقاً (لا تُختلَق، لا تُخوّل على
     * حالةِ عميلٍ مُدَّعاة).** H.3 · spec §Version gate/§Push. المصدرُ إعداداتٌ حيّة —
     * ما ليس مضبوطاً يُعلَن غائباً، ولا سرَّ هنا.
     */
    private static function notConfiguredDoc(): array
    {
        $dl = (array) config('hub.mobile.deep_links', []);
        $aasaConfigured = trim((string) data_get($dl, 'apple.team_id')) !== '' && trim((string) data_get($dl, 'apple.bundle_id')) !== '';
        $alConfigured = trim((string) data_get($dl, 'android.package_name')) !== '' && ! empty((array) data_get($dl, 'android.sha256_cert_fingerprints'));

        return [
            'push_fcm' => [
                'status' => \App\Support\Mobile\PushService::status()['configured'] ? 'CONFIGURED' : 'NOT_CONFIGURED',
                'configured_via' => ['setting: mobile.push_driver=fcm', 'setting: mobile.push_fcm_project_id',
                    'setting: mobile.push_fcm_service_account (مفضَّل — رمزُ OAuth يُسكّ خادميّاً ويُجدَّد)',
                    'setting: mobile.push_fcm_access_token (احتياطٌ ينتهي خلال ساعة)'],
                // عقدُ الحمولة الذي يستقبله التطبيق (إضافيّ): الشارةُ والقناة
                'payload' => ['data' => ['notification_id', 'category', 'unread', 'module', 'id', 'action'],
                    'apns.payload.aps.badge' => 'عددُ غير المقروء', 'android.notification.channel_id' => \App\Support\Mobile\PushService::ANDROID_CHANNEL,
                    'body' => 'عامٌّ ثابت (لا نصَّ الإشعار الخام)'],
                'behavior_when_absent' => 'NullPushProvider — التسليمُ not_configured، لا نجاحٌ مُزيَّف، والإشعارُ الداخليُّ لا يُفقَد',
                'no_secret_exposed' => true,
            ],
            'push_apns' => ['status' => 'NOT_CONFIGURED', 'note' => 'مزوّدُ APNs المباشرُ غيرُ مبنيٍّ — iOS عبر FCM حالياً؛ واجهةٌ محجوزة'],
            'app_attest_ios' => ['status' => 'NOT_CONFIGURED', 'note' => 'App Attest — واجهةٌ فقط؛ لا يُخوَّل على حالةِ عميلٍ مُدَّعاة'],
            'device_check_ios' => ['status' => 'NOT_CONFIGURED', 'note' => 'DeviceCheck — واجهةٌ فقط'],
            'play_integrity_android' => ['status' => 'NOT_CONFIGURED', 'note' => 'Play Integrity — واجهةٌ فقط'],
            'root_jailbreak_posture' => ['status' => 'NOT_CONFIGURED', 'note' => 'إشارةُ العميلِ غيرُ موثوقة — لا تُخوَّل عليها؛ للعرض/الرصدِ لا للتحكّم'],
            'version_gate' => [
                'status' => self::versionGateConfigured() ? 'CONFIGURED' : 'NOT_CONFIGURED',
                'configured_via' => ['setting: mobile.min_version_ios|latest_version_ios', 'setting: mobile.min_version_android|latest_version_android', 'setting: mobile.force_update'],
                'behavior_when_absent' => 'فارغٌ = لا حجب (نسخُ التطوير تمرّ)',
            ],
            'store_urls' => [
                'status' => (self::settingStr('mobile.store_url_ios') || self::settingStr('mobile.store_url_android')) ? 'CONFIGURED' : 'NOT_CONFIGURED',
                'configured_via' => ['setting: mobile.store_url_ios', 'setting: mobile.store_url_android'],
            ],
            'support_url' => ['status' => self::settingStr('mobile.support_url') ? 'CONFIGURED' : 'NOT_CONFIGURED', 'configured_via' => ['setting: mobile.support_url']],
            'universal_links' => [
                'apple_app_site_association' => [
                    'status' => $aasaConfigured ? 'CONFIGURED' : 'NOT_CONFIGURED',
                    'needs' => ['apple.team_id (Apple Team ID)', 'apple.bundle_id (bundle identifier)'],
                    'served_at' => '/.well-known/apple-app-site-association',
                    'behavior_when_absent' => 'يُخدَم AASA صادقٌ يربط 0 تطبيقاً (لا رابطَ عالميٌّ يعمل) + X-Deep-Links-Status: NOT_CONFIGURED',
                ],
                'assetlinks' => [
                    'status' => $alConfigured ? 'CONFIGURED' : 'NOT_CONFIGURED',
                    'needs' => ['android.package_name', 'android.sha256_cert_fingerprints[]'],
                    'served_at' => '/.well-known/assetlinks.json',
                    'behavior_when_absent' => 'يُخدَم [] (لا تطبيقَ مربوط) + X-Deep-Links-Status: NOT_CONFIGURED',
                ],
                'configured_via' => ['config: hub.mobile.deep_links (أو setting: mobile.dl_*)'],
            ],
        ];
    }

    private static function contextHeadersDoc(): array
    {
        return [
            'note' => 'ترويساتُ سياقٍ/تليمتري — **تضييقُ عرضٍ ووسمٌ لا تخويل**؛ لا توسّع صلاحيةً أبداً (تُقاطَع مع المسموح)',
            'X-Lynomia-App-Platform' => 'ios|android — بوّابةُ الإصدار/التليمتري',
            'X-Lynomia-App-Version' => 'إصدارُ التطبيق (semver) — بوّابةُ الإصدار',
            'X-Lynomia-App-Build' => 'رقمُ البناء — تليمتري',
            'X-Lynomia-Installation-Id' => 'مُعرّفُ التنصيب — تليمتري (الحقيقةُ من الجلسة)',
            'X-Request-Id' => 'معرّفُ طلبٍ من العميل (خارجيٌّ — لا يُشتقّ منه تخويل)',
            'X-Lynomia-Company' => 'تضييقُ العرضِ على شركةٍ ⊆ المسموح (تُتجاهَل إن وسّعت)',
            'X-Lynomia-Client' => 'تضييقُ العرضِ على عميلٍ ⊆ المسموح (تُتجاهَل إن وسّعت)',
        ];
    }

    // ══════════════════════════ H · بيانُ القدرات (mobile-capabilities.json) ══════════════════════════

    /**
     * بيانٌ آليٌّ لقدرات السطح — مُشتقٌّ من المساراتِ الحيّة + الإعدادات، فلا ينحرف.
     * لكلِّ مجالٍ مساراتُه (method+path+name)، وتغطيةُ تصنيفِ المزامنة، والأكواد،
     * والإعداداتُ الخارجيّةُ الغائبة. **بلا نسخةِ تطبيقٍ متقلّبة** (يبقى ثابتاً عبر رفعِ
     * النسخة) — مصدرُه الطرق والإعدادات لا `VERSION`.
     */
    public static function capabilities(): array
    {
        $areas = [];
        foreach (self::mobileRoutes() as $route) {
            $name = (string) $route->getName();
            $area = self::areaOf($name, $route->uri());
            foreach ($route->methods() as $verb) {
                $verb = strtoupper($verb);
                if (in_array($verb, ['HEAD', 'OPTIONS'], true)) continue;
                $areas[$area]['endpoints'][] = [
                    'method' => $verb,
                    'path' => '/' . ltrim($route->uri(), '/'),
                    'name' => $name,
                    'auth' => in_array(self::AUTH_MIDDLEWARE, $route->gatherMiddleware(), true) ? 'mobile.session' : 'public',
                ];
            }
        }
        // ترتيبٌ حتميّ داخل كلِّ مجال (لا قرعةَ ترتيبِ سجلٍّ)
        foreach ($areas as $k => &$a) {
            usort($a['endpoints'], fn ($x, $y) => [$x['path'], $x['method']] <=> [$y['path'], $y['method']]);
            $a['count'] = count($a['endpoints']);
        }
        unset($a);
        ksort($areas);

        // تغطيةُ تصنيفِ المزامنة (من hub_sync_class على سجلِّ الوحدات)
        $syncModules = [];
        $coverage = array_fill_keys((array) config('hub.mobile_sync.classes', []), 0);
        foreach (array_keys(hub_modules()) as $mkey) {
            $cls = hub_sync_class($mkey);
            $syncModules[$mkey] = $cls;
            $coverage[$cls] = ($coverage[$cls] ?? 0) + 1;
        }
        ksort($syncModules);

        return [
            '_generator' => 'App\\Support\\Mobile\\MobileOpenApi::capabilities() — مُشتقٌّ من المسارات الحيّة (php artisan tinker / اختبار الانحراف)',
            '_note' => 'بيانٌ آليّ — لا يُحرَّر يدويّاً؛ يُعاد توليدُه من المسارات فلا يصف قدرةً غيرَ مبنيّة',
            'namespace' => '/' . self::PREFIX,
            'mobile_api_version' => (string) config('hub.mobile.api_version', Api::VERSION),
            'schema_version' => \App\Http\Controllers\Api\MobileContextController::schemaVersion(),
            'openapi' => ['live' => '/' . self::PREFIX . '/openapi.json', 'generator' => 'App\\Support\\Mobile\\MobileOpenApi::spec()'],
            'auth' => self::authFlowDoc(),
            'error_codes' => [
                'contract' => 'App\\Support\\Platform\\Api::CODES (موحَّدٌ مع /api/v1 — لا يُعاد تسميةُ كودٍ قائم)',
                'reused' => array_values(array_diff(array_keys(Api::CODES), array_keys(self::mobileCodes()))),
                'mobile_added' => array_keys(self::mobileCodes()),
            ],
            'concurrency' => ['optimistic_lock' => 'If-Match ⇒ VERSION_CONFLICT (409)', 'version_column' => 'version (HasVersions)', 'etag' => 'على السجل المفرد ونقاط الإقلاع/المخطّط'],
            'idempotency' => [
                'header' => 'Idempotency-Key',
                'owner' => 'mobile_session id (Critic F1 — لا يُعاد ردُّ مستخدمٍ لآخر)',
                'applies_to' => ['create', 'approval decide', 'comment post', 'dm send', 'file complete', 'file attach', 'action run', 'tracking points', 'pin toggle', 'protected-write submit',
                    'attendance check-in/out', 'leave decide', 'custody handover/recover', 'inventory freeze/scan/reconcile/close'],
            ],
            'context_headers' => self::contextHeadersDoc(),
            'deep_link' => self::deepLinkDoc(),
            'sync' => [
                'endpoint' => '/' . self::PREFIX . '/sync/{module}',
                'default_class' => (string) config('hub.mobile_sync.default', 'ONLINE_ONLY'),
                'classes' => (array) config('hub.mobile_sync.classes', []),
                'coverage' => $coverage,
                'page' => ['default_limit' => (int) config('hub.mobile.sync.default_limit', 100), 'max_limit' => (int) config('hub.mobile.sync.max_limit', 500)],
                'modules' => $syncModules,
            ],
            'not_configured' => self::notConfiguredDoc(),
            'areas' => $areas,
        ];
    }

    /** المجالُ الذي ينتمي إليه مسارٌ باسمِه (تصنيفٌ حتميّ من الاسم/المسار) */
    private static function areaOf(string $name, string $uri): string
    {
        $map = [
            'mobile.auth.login' => 'auth', 'mobile.auth.mfa_verify' => 'auth', 'mobile.auth.refresh' => 'auth',
            'mobile.auth.logout' => 'auth', 'mobile.auth.logout_all' => 'auth', 'mobile.auth.sessions.index' => 'auth',
            'mobile.auth.sessions.destroy' => 'auth', 'mobile.auth.step_up' => 'auth',
            'mobile.app_config' => 'auth', 'mobile.openapi' => 'meta', 'mobile.health' => 'health',
            'mobile.context' => 'context', 'mobile.bootstrap' => 'context', 'mobile.navigation' => 'context',
            'mobile.schema' => 'schema', 'mobile.schema.modules' => 'schema',
            'mobile.approvals.index' => 'approvals', 'mobile.approvals.show' => 'approvals',
            'mobile.approvals.approve' => 'approvals', 'mobile.approvals.reject' => 'approvals',
            'mobile.approvals.withdraw' => 'approvals', 'mobile.approvals.takeback' => 'approvals',
            'mobile.home' => 'home', 'mobile.search' => 'search',
            'mobile.ask.run' => 'ask', 'mobile.ask.threads.index' => 'ask', 'mobile.ask.threads.show' => 'ask',
            'mobile.ask.threads.destroy' => 'ask', 'mobile.ask.threads.destroy_all' => 'ask',
            'mobile.prefs.index' => 'prefs', 'mobile.prefs.update' => 'prefs', 'mobile.prefs.pin' => 'prefs',
            'mobile.notifications.index' => 'notifications', 'mobile.notifications.unread' => 'notifications',
            'mobile.notifications.read_all' => 'notifications', 'mobile.notifications.read' => 'notifications',
            'mobile.notifications.target' => 'notifications', 'mobile.notifications.acknowledge' => 'notifications',
            'mobile.comments.index' => 'comments', 'mobile.comments.store' => 'comments',
            'mobile.dm.threads' => 'dm', 'mobile.dm.messages' => 'dm', 'mobile.dm.send' => 'dm', 'mobile.dm.read' => 'dm',
            'mobile.push.register' => 'push', 'mobile.push.unregister' => 'push',
            'mobile.push.admin.status' => 'push', 'mobile.push.admin.test' => 'push', 'mobile.client_errors' => 'health',
            'mobile.files.upload_session' => 'files', 'mobile.files.upload_chunk' => 'files',
            'mobile.files.upload_complete' => 'files', 'mobile.files.attach' => 'files',
            'mobile.files.download' => 'files', 'mobile.files.stream' => 'files',
            'mobile.identity.resolve' => 'scanner',
            'mobile.tracking.start' => 'tracking', 'mobile.tracking.points' => 'tracking', 'mobile.tracking.end' => 'tracking',
            'mobile.sync' => 'sync',
            'mobile.resource.actions' => 'actions', 'mobile.resource.run_action' => 'actions',
            'mobile.resource.index' => 'crud', 'mobile.resource.store' => 'crud', 'mobile.resource.show' => 'crud',
            'mobile.resource.update' => 'crud', 'mobile.resource.patch' => 'crud', 'mobile.resource.destroy' => 'crud',
        ];
        $map += MobileOperationsSpec::areas();
        $map += MobileWorkflowSpec::areas();   // (المرحلة ٤) مجالاتُ مساراتها بالاسم
        if (isset($map[$name])) return $map[$name];
        if (isset(MobileOpenApiFieldOps::AREAS[$name])) return MobileOpenApiFieldOps::AREAS[$name];
        // مسارٌ جديدٌ بلا تصنيفٍ صريح — يسقط لمجالٍ مُشتقٍّ من أوّلِ مقطعٍ بعد البادئة (صادقٌ لا مُختلَق)
        $rest = trim(substr($uri, strlen(self::PREFIX)), '/');
        $seg = explode('/', $rest)[0] ?? 'other';

        return $seg !== '' && ! str_starts_with($seg, '{') ? $seg : 'other';
    }

    // ══════════════════════════ مساعِداتٌ داخلية ══════════════════════════

    /** كلُّ المسارات المُسجَّلة تحت البادئة، مرتّبةً حتميّاً (لا قرعةَ سجلّ) */
    private static function mobileRoutes(): array
    {
        $routes = [];
        foreach (RouteFacade::getRoutes() as $route) {
            /** @var IlluminateRoute $route */
            if (str_starts_with($route->uri(), self::PREFIX)) $routes[] = $route;
        }
        usort($routes, fn (IlluminateRoute $a, IlluminateRoute $b) => [$a->uri(), $a->methods()[0]] <=> [$b->uri(), $b->methods()[0]]);

        return $routes;
    }

    private static function versionGateConfigured(): bool
    {
        foreach (['mobile.min_version_ios', 'mobile.latest_version_ios', 'mobile.min_version_android', 'mobile.latest_version_android'] as $k) {
            if (self::settingStr($k)) return true;
        }

        return (bool) setting('mobile.force_update', false);
    }

    private static function settingStr(string $key): bool
    {
        return trim((string) setting($key, '')) !== '';
    }
}
