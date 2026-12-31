<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Web\ModuleController;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\Modules\UndeclaredColumns;
use Illuminate\Http\Request;

/**
 * REST API v1 — يرث محرك الوحدات نفسه: الصلاحيات والنطاق والتحقق والتعبئة
 * واحدة في الويب والـ API. الكتابة تمر بالتدقيق تلقائياً باسم صاحب المفتاح.
 */
class V1Controller extends ModuleController
{
    /** GET /api/v1/me */
    public function me()
    {
        $u = auth()->user();

        return response()->json([
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email,
            'role' => $u->role?->name, 'is_owner' => hub_is_owner($u),
        ]);
    }

    /** GET /api/v1/modules — ما يستطيع صاحب المفتاح رؤيته */
    public function modules()
    {
        $out = [];
        foreach (hub_modules() as $key => $def) {
            if (! hub_can(auth()->user(), $key, 'v') || ! ModuleGate::isOn(auth()->user(), $key)) continue;
            if (! $this->tokenAllows($key, 'v')) continue;   // الفهرس يصدق عمّا يستطيعه هذا المفتاح
            $out[] = [
                'key' => $key, 'label' => $def['label'], 'table' => $def['table'],
                'can' => collect(['v', 'a', 'e', 'd'])->filter(fn ($op) => hub_can(auth()->user(), $key, $op))->values(),
                'fields' => collect(hub_visible_fields(auth()->user(), $key, $def))->map(fn ($f) => [
                    'key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'],
                    'required' => (bool) ($f['required'] ?? false), 'ref' => $f['ref'] ?? null,
                ]),
            ];
        }

        return response()->json(['modules' => $out]);
    }

    /**
     * GET /api/v1/{module}?q=&status=&page=&per=&sort=&dir=&fields=&f[key]=&fl[i][f|o|v]=
     *                     &created_from=&created_to=&updated_since=&trash=
     *
     * **محرّكُ القائمة نفسُه في الويب والـAPI** (`buildQuery`): بحثٌ وحالةٌ ومرشِّحاتُ
     * مراجعَ ومرشِّحاتٌ متقدّمة — بالتنطيق نفسه وقناعِ الحقول نفسِه. كان الـAPI يبني
     * استعلامه بيده (بحث + حالة فقط) بلا فرزٍ ولا مرشِّحات، فيُضطرّ التكاملُ إلى
     * سحب الجدول كلِّه ليرشّح محلياً. الفرزُ بقائمةٍ بيضاء (Api::sort)، والغلافُ
     * يُبقي المفاتيحَ القديمة ويضيف `meta` و`request_id`.
     */
    public function apiIndex(Request $r, string $module)
    {
        [$def, $class] = $this->resolveApi($module, 'v');
        $def['key'] = $module;

        $trash = false; $filters = [];
        $q = $this->buildQuery($r, $def, $class, $trash, $filters);
        $applied = \App\Support\Platform\Api::timeFilters($r, $q);
        [$col, $dir, $sortKey] = \App\Support\Platform\Api::sort($r, $def, $module);

        // فاصلُ id: عمودُ الفرز قد تتساوى قيمُه (الطابع بدقّة الثانية) فتتقلب الصفحات بين الطلبات
        $per = min(100, max(1, (int) $r->query('per', 25)));
        $page = ($sortKey === null
            ? $q->orderByDesc('created_at')->orderByDesc('id')
            : $q->orderBy($col, $dir)->orderBy('id', $dir))->paginate($per);

        // hub_str: shape() مُوقَّعةٌ ?string، و`?fields[]=` يمرّر مصفوفةً فترمي TypeError
        $fields = hub_str($r->query('fields')) ?: null;
        $this->auditApiSecretRead($def, count($page->items()));

        return \App\Support\Platform\Api::list($page,
            collect($page->items())->map(fn ($row) => $this->shape($def, $row, $fields)),
            ['sort' => $sortKey ?? 'created_at', 'dir' => $dir, 'trash' => $trash,
             'filters' => array_filter(['q' => hub_str($r->query('q')) ?: null,
                                        'status' => hub_str($r->query('status')) ?: null]) + $applied]);
    }

    /** GET /api/v1/{module}/{id}?fields= */
    public function apiShow(Request $r, string $module, string $id)
    {
        [$def, $class] = $this->resolveApi($module, 'v');
        $row = hub_scope($class::query(), $module)->findOrFail($id);
        if ($row instanceof \App\Models\Document) \App\Support\Documents\Privilege::opened($row);
        $this->auditApiSecretRead($def, 1, (string) $id);

        // hub_str: shape() مُوقَّعةٌ ?string، و`?fields[]=` يمرّر مصفوفةً فترمي
        // TypeError → ٥٠٠. أُصلحت الشقيقةُ (apiList) وبقيت هذه.
        $fields = hub_str($r->query('fields')) ?: null;

        return $this->one($def, $row, $fields);
    }

    /** POST /api/v1/{module} — نفس تحقق النماذج، مع Idempotency-Key اختيارية */
    public function apiStore(Request $r, string $module)
    {
        [$def, $class] = $this->resolveApi($module, 'a');
        $this->aliasColumns($r, $def);

        // الحجز **قبل** التنفيذ لا بعده: طلبان متزامنان بنفس المفتاح كانا ينفّذان
        // معاً (سجلان وويبهوكان) ولا يُحسم إلا تخزين الرد — الآن يُنفَّذ واحد فقط
        $gate = $this->idempotentBegin($r);
        if ($gate instanceof \Symfony\Component\HttpFoundation\Response) return $gate;

        try {
            $r->validate($this->rules($def, true), [], $this->attrs($def));
            $this->guardProject($r, $module);
            $this->guardCompany($r, $module);
            $this->guardClient($r, $module);      // كالويب: لا يُنشأ لعميلٍ ليس من عملائه

            $m = new $class;
            $this->fill($def, $r, $m);
            $this->stampAuthor($m, $module);      // كالويب: صاحبُ السجلِّ يُختم فيراه في نطاقه
            $this->inheritCompany($m, $module);   // كالويب: معزولٌ يرث شركته فلا يختفي عنه
            $this->inheritProject($m, $module);   // ومشروعَه — وإلا وُلد يتيماً لا يراه
            $this->inheritClient($m, $module);    // وعميلَه — لنفس السبب
            $m->save();
            $this->notifyAssignee($def, $module, $m);
            $this->bustProgress($module, $m);
            \App\Support\Platform\FlowRunner::fire('created', $module, $m);

            $resp = $this->one($def, $m->fresh(), null, 201);
            $this->idempotentFinish($r, $resp);

            return $resp;
        } catch (\Throwable $e) {
            // فشل قبل الإتمام (تحقق مثلاً): حرّر الحجز كي لا يُحجب المفتاح للأبد
            if ($gate === true) $this->idempotentRelease($r);
            throw $e;
        }
    }

    /** PUT /api/v1/{module}/{id} */
    public function apiUpdate(Request $r, string $module, string $id)
    {
        [$def, $class] = $this->resolveApi($module, 'e');
        $this->aliasColumns($r, $def);
        if (hub_needs_approval(auth()->user(), $module, 'e')) {
            return \App\Support\Platform\Api::error(\App\Support\Platform\Api::APPROVAL_REQUIRED, 409,
                'هذه العملية محمية بالموافقات — نفّذها من الواجهة ليُصفّ الطلب');
        }
        $r->validate($this->rules($def, false), [], $this->attrs($def));
        $this->guardProject($r, $module);
        $this->guardCompany($r, $module);
        $this->guardClient($r, $module);

        $m = $this->findScoped($class, $module, $id);
        // القفلُ التفاؤليّ للـAPI: `If-Match: "n"` أو `_version` — تخالفٌ = 409 VERSION_CONFLICT
        \App\Support\Platform\Api::assertVersion($r, $m);
        $prev = ($af = $this->assigneeField($def)) ? $m->{$af['col']} : null;
        $prevStatus = ($sc = hub_status_col($module)) ? $m->{$sc} : null;
        $this->fill($def, $r, $m);
        $m->save();
        $this->notifyAssignee($def, $module, $m, $prev);
        $this->bustProgress($module, $m);
        \App\Support\Platform\FlowRunner::fire('updated', $module, $m);
        if ($sc && (string) $m->{$sc} !== (string) $prevStatus) {
            \App\Support\Platform\FlowRunner::fire('status', $module, $m, (string) $m->{$sc});
        }

        return $this->one($def, $m->fresh());
    }

    /**
     * PATCH /api/v1/{module}/{id} — **تعديلٌ جزئيّ**: يكتب الحقولَ المُرسَلة وحدها.
     *
     * PUT استبدالٌ كامل (الحقلُ الغائب يُفرَّغ) — عقدٌ موثَّقٌ لا يُكسر، لكنه فخٌّ
     * للتكاملات: من أراد تعديلَ الهاتف كان يمحو البريدَ إن نسيه. PATCH يسدّ الفجوة
     * بلا مساسٍ بـPUT: التحقّقُ والحرّاسُ على المُرسَل فقط، وبقيّةُ الحقول تبقى.
     */
    public function apiPatch(Request $r, string $module, string $id)
    {
        [$def, $class] = $this->resolveApi($module, 'e');
        $this->aliasColumns($r, $def);
        if (hub_needs_approval(auth()->user(), $module, 'e')) {
            return \App\Support\Platform\Api::error(\App\Support\Platform\Api::APPROVAL_REQUIRED, 409,
                'هذه العملية محمية بالموافقات — نفّذها من الواجهة ليُصفّ الطلب');
        }

        // المفاتيحُ المُرسَلة من حقول الوحدة (والمخصّصة) — لا غيرها
        $keys = collect($def['fields'])->pluck('key')->filter(fn ($k) => $r->has($k))->values()->all();
        $hasCustom = $r->has('custom');
        if (! $keys && ! $hasCustom) {
            throw \Illuminate\Validation\ValidationException::withMessages(['_body' => 'لا حقولَ معروفة في الطلب']);
        }

        $rules = array_intersect_key($this->rules($def, false), array_flip($keys));
        if ($hasCustom) {
            $rules += array_filter($this->rules($def, false), fn ($k) => str_starts_with($k, 'custom.'), ARRAY_FILTER_USE_KEY);
        }
        $r->validate($rules, [], $this->attrs($def));
        if (($pf = hub_project_field($module)) && in_array($pf['key'], $keys, true)) $this->guardProject($r, $module);
        if (\App\Support\Platform\Modules\ModuleTenancy::namesCompany($module, $keys)) $this->guardCompany($r, $module);
        $this->guardClient($r, $module);   // ما لم يُرسَل لا يُسأل عنه

        $m = $this->findScoped($class, $module, $id);
        \App\Support\Platform\Api::assertVersion($r, $m);
        $prev = ($af = $this->assigneeField($def)) ? $m->{$af['col']} : null;
        $prevStatus = ($sc = hub_status_col($module)) ? $m->{$sc} : null;
        $this->fill($def, $r, $m, $hasCustom ? array_merge($keys, ['custom']) : $keys);
        $m->save();
        $this->notifyAssignee($def, $module, $m, $prev);
        $this->bustProgress($module, $m);
        \App\Support\Platform\FlowRunner::fire('updated', $module, $m);
        if ($sc && (string) $m->{$sc} !== (string) $prevStatus) {
            \App\Support\Platform\FlowRunner::fire('status', $module, $m, (string) $m->{$sc});
        }

        return $this->one($def, $m->fresh());
    }

    /** DELETE /api/v1/{module}/{id} */
    public function apiDestroy(string $module, string $id)
    {
        [$def, $class] = $this->resolveApi($module, 'd');
        if (hub_needs_approval(auth()->user(), $module, 'd')) {
            return \App\Support\Platform\Api::error(\App\Support\Platform\Api::APPROVAL_REQUIRED, 409,
                'هذه العملية محمية بالموافقات — نفّذها من الواجهة ليُصفّ الطلب');
        }
        $this->findScoped($class, $module, $id)->delete();

        return response()->json(['deleted' => true, 'request_id' => \App\Support\Platform\Api::requestId()]);
    }

    /** GET /api/v1/reports/progress/{projectId} */
    public function progress(string $projectId)
    {
        abort_unless(hub_can(auth()->user(), 'projects', 'v'), 403);
        abort_unless($this->tokenAllows('projects', 'v'), 403, 'نطاق هذا المفتاح لا يشمل «projects:v»');
        hub_scope(\App\Models\Project::query(), 'projects')->findOrFail($projectId);

        return response()->json(\App\Support\Insights\ProjectProgress::seen($projectId));
    }

    /** GET /api/v1/reports/health — للمالكين */
    public function health()
    {
        abort_unless(hub_is_owner(), 403);
        abort_unless($this->tokenAllows('reports', 'v'), 403, 'نطاق هذا المفتاح لا يشمل «reports:v»');

        return response()->json(hub_health());
    }

    /**
     * POST /api/v1/metrics — استقبال المقاييس الزمنية آلياً (n8n وغيره).
     * دفعةٌ واحدة: `{"points":[{module, record_id, metric, value, at?, source?, meta?}, ...]}`
     * أو نقطةٌ مفردة في جسم الطلب مباشرة. كل نقطةٍ تمر بصلاحية **تعديل** وحدتها
     * وبنطاق المفتاح وبنطاق الرؤية — لا تُسجَّل قياساتٌ على سجلٍ لا يُرى.
     */
    public function metricsIngest(Request $r)
    {
        $points = $r->input('points');
        if (! is_array($points)) $points = [$r->all()];

        abort_if(count($points) > 500, 422, 'الدفعة الواحدة حتى ٥٠٠ نقطة');

        $data = validator(['points' => $points], [
            'points' => 'required|array|min:1',
            'points.*.module' => 'required|string|max:40',
            'points.*.record_id' => 'required|string|max:40',
            'points.*.metric' => 'required|string|max:40',
            // حدٌّ صريح: العمود decimal(18,4) (|القيمة| < 10¹⁴)، و«numeric» وحده
            // يقبل 1e15 و«1e400»→INF فيُفيض العمود ويقع 500 وسط الدفعة. between
            // يرفض الفائض وغير المنتهي معاً قبل أي كتابة.
            'points.*.value' => 'required|numeric|between:-9999999999999,9999999999999',
            'points.*.at' => 'nullable|date',
            'points.*.source' => 'nullable|string|max:24',
            'points.*.meta' => 'nullable|array',
        ], [], [
            'points' => 'النقاط', 'points.*.module' => 'الوحدة', 'points.*.record_id' => 'السجل',
            'points.*.metric' => 'المقياس', 'points.*.value' => 'القيمة',
        ])->validate()['points'];

        // الوحدات والسجلات تُتحقّق **قبل** أي كتابة: دفعةٌ نصفها خطأ لا تُكتب نصفها
        $seen = [];
        foreach ($data as $i => $p) {
            $mod = $p['module'];
            if (! isset($seen[$mod])) {
                // وحدةٌ مجهولة عيبُ حمولةٍ لا مسارٌ مفقود — ٤٢٢ لا ٤٠٤
                if (! hub_mod($mod) || $mod === 'users') {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "points.$i.module" => 'وحدة غير معروفة: «' . $mod . '»',
                    ]);
                }
                [$def, $class] = $this->resolveApi($mod, 'e');   // القياس تعديلٌ على السجل
                $seen[$mod] = $class;
            }
            $class = $seen[$mod];
            if (! hub_scope($class::query(), $mod)->whereKey($p['record_id'])->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "points.$i.record_id" => 'سجل غير موجود أو خارج نطاقك في وحدة «' . $mod . '»',
                ]);
            }
        }

        // معاملةٌ تلفّ الكتابة كلها: تصدّق ضمان «دفعةٌ نصفها خطأ لا تُكتب نصفها»
        // المعلن أعلاه — عطلٌ في نقطةٍ (بعد التحقق) كان يُبقي ما قبلها مكتوباً
        $saved = \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            $n = 0;
            foreach ($data as $p) {
                hub_metric_put($p['module'], $p['record_id'], $p['metric'], (float) $p['value'],
                    $p['at'] ?? null, $p['source'] ?? 'api', $p['meta'] ?? []);
                $n++;
            }

            return $n;
        });

        return response()->json(['saved' => $saved, 'at' => now()->toIso8601String()]);
    }

    /** GET /api/v1/metrics/{module}/{id}?metric=&days= — السلسلة والنمو */
    public function metricsShow(Request $r, string $module, string $id)
    {
        [$def, $class] = $this->resolveApi($module, 'v');
        hub_scope($class::query(), $module)->findOrFail($id);
        \App\Support\Access\RecordReads::saw($module, $id, 'api');

        $metric = trim(hub_str($r->query('metric')));
        $days = min(730, max(1, (int) $r->query('days', 90)));

        if ($metric === '') {
            return response()->json(['metrics' => \App\Models\MetricPoint::where('module', $module)
                ->where('record_id', $id)->distinct()->orderBy('metric')->pluck('metric')
                ->filter(fn ($m) => \App\Support\Insights\KrSource::seesMetric($module, (string) $m, auth()->user()))->values()]);
        }
        // هامشُ المشروع من دفاتر المالية: من يرى المشروعَ لا يراه من هنا إن لم يره في شاشته
        if (! \App\Support\Insights\KrSource::seesMetric($module, $metric, auth()->user())) {
            \App\Support\Platform\Api::abort(\App\Support\Platform\Api::FORBIDDEN, 403,
                $module === 'projects' ? 'هذا المقياس محسوب من المالية، وليست في صلاحيتك' : 'هذا المقياس محجوب عن دورك',
                ['module' => $module, 'metric' => $metric]);
        }

        $series = hub_metric_series($module, $id, $metric, $days);

        return response()->json([
            'module' => $module, 'record_id' => $id, 'metric' => $metric, 'days' => $days,
            'latest' => hub_metric_latest($module, $id, $metric),
            'growth' => hub_metric_growth($module, $id, $metric, $days),
            'series' => array_map(fn ($p) => [
                'at' => $p['at']->toIso8601String(), 'value' => $p['value'], 'source' => $p['source'],
            ], $series),
        ]);
    }

    /** حل الوحدة لطلبات API برسائل JSON */
    /**
     * **جولةُ القراءة ثم الكتابة تعمل كما توثّقها الوثائق** (v2.399): القراءةُ تُخرج
     * أسماءَ الأعمدة (`owner_id`, `next_step`) والكتابةُ تقرأ مفاتيحَ السجلّ (`ownerId`,
     * `nextStep`) — فكان PUT بجسم GET يُصفّر ٥٦٢ حقلاً من ١٣٨٣ صامتاً. هنا يُقبل
     * الاسمان: إن غاب المفتاحُ وحضر العمودُ نُسخت قيمتُه إلى المفتاح قبل التحقق.
     */
    protected function aliasColumns(Request $r, array $def): void
    {
        $merge = [];
        foreach ($def['fields'] ?? [] as $f) {
            $k = (string) ($f['key'] ?? ''); $c = (string) ($f['col'] ?? '');
            if ($k === '' || $c === '' || $k === $c) continue;
            if (! $r->has($k) && $r->has($c)) $merge[$k] = $r->input($c);
        }
        if ($merge) $r->merge($merge);
    }

    protected function resolveApi(string $module, string $op): array
    {
        $def = hub_mod($module);
        if (! $def || $module === 'users') {
            \App\Support\Platform\Api::abort(\App\Support\Platform\Api::RESOURCE_NOT_FOUND, 404, 'وحدة غير معروفة', ['kind' => 'module', 'module' => $module]);
        }
        // عزلُ العميل خادميّاً لا بمصفوفة الدور (§14/§120.6): مجموعةُ `/api/v1` لا تمرّ
        // بـ`PortalGuard` (وسيطُ الويب)، فيُطبَّق حجزُ العميلِ نفسُه هنا صراحةً — فحسابُ
        // عميلٍ (ولو مُنِح دوراً) لا يبلغ إلا وحداتِه المسموحة، ٤٠٤ لغيرها (لا كشفَ وجود).
        if (hub_is_client(auth()->user())
            && ! in_array($module, \App\Http\Middleware\PortalGuard::MODULE_ALLOW, true)) {
            \App\Support\Platform\Api::abort(\App\Support\Platform\Api::RESOURCE_NOT_FOUND, 404, 'وحدة غير معروفة', ['kind' => 'module', 'module' => $module]);
        }
        // أسطولُ النقاطِ الطرفيّة: **السلطةُ نفسُها التي تسألها الشاشة** (F-02) — لا نسخةٌ
        // ثانيةٌ من الشرط، فالنسخُ هو ما ولّد التفاوتَ أوّلَ مرّة.
        if ($module === 'endpoints' && ! hub_fleet_ok(auth()->user())) {
            \App\Support\Platform\Api::abort(\App\Support\Platform\Api::FORBIDDEN, 403,
                'أسطولُ النقاطِ الطرفيّة للمالكِ أو حاملِ مجموعةِ الأمن (secOps)',
                ['module' => $module, 'op' => $op]);
        }
        if (! hub_can(auth()->user(), $module, $op)) {
            \App\Support\Platform\Api::abort(\App\Support\Platform\Api::FORBIDDEN, 403,
                \App\Support\Access\CompanyAuthority::why(auth()->user(), $module, $op, 'لا تملك هذه الصلاحية على الوحدة'), ['module' => $module, 'op' => $op]);
        }
        if (! ModuleGate::isOn(auth()->user(), $module)) {
            \App\Support\Platform\Api::abort(\App\Support\Platform\Api::RESOURCE_NOT_FOUND, 404, 'هذه الوحدة غير مفعَّلة لأي من شركاتك', ['kind' => 'module', 'module' => $module]);
        }

        // نطاقات المفتاح: مفتاح مقيد لا يتجاوز قيده حتى لو كان صاحبه يستطيع
        $token = request()->attributes->get('api_token');
        if ($token && ! $token->allows($module, $op)) {
            \App\Support\Platform\Api::abort(\App\Support\Platform\Api::INSUFFICIENT_SCOPE, 403,
                'نطاق هذا المفتاح لا يشمل «' . $module . ':' . $op . '» — أنشئ مفتاحاً بنطاق أوسع أو عدّل النطاقات',
                ['module' => $module, 'op' => $op, 'scopes' => (string) $token->scopes]);
        }

        $class = '\\App\\Models\\' . $def['model'];
        abort_unless(class_exists($class), 404);

        return [$def, $class];
    }

    /**
     * حجز مفتاح Idempotency قبل التنفيذ. يعيد:
     *  null  — لا مفتاح في الطلب، امضِ عادياً
     *  true  — حُجز الآن، نفّذ ثم idempotentFinish (أو Release عند الفشل)
     *  Response — إما إعادة الرد المخزن (تنفيذ سابق مكتمل) أو 409 (تنفيذ متزامن جارٍ)
     */
    protected function idempotentBegin(Request $r)
    {
        [$tokenId, $ikey] = $this->ikeyOf($r);
        if (! $ikey) return null;
        $fp = $this->fingerprintOf($r);

        for ($try = 0; $try < 2; $try++) {
            try {
                \Illuminate\Support\Facades\DB::table('idempotency_keys')->insert([
                    'id' => (string) \Illuminate\Support\Str::uuid(),
                    'token_id' => $tokenId, 'ikey' => $ikey, 'fingerprint' => $fp,
                    'code' => null, 'response' => null,           // يُملآن عند الإتمام
                    'created_at' => now(),
                ]);

                return true;
            } catch (\Illuminate\Database\QueryException $e) {
                $row = \Illuminate\Support\Facades\DB::table('idempotency_keys')
                    ->where('token_id', $tokenId)->where('ikey', $ikey)->orderBy('id')->first();
                if (! $row) continue;                             // حُذف تحتنا (تنظيف) — أعد المحاولة

                // مفتاحٌ أُعيد بطلبٍ مختلف (مسار/جسم): لا نعيد ردَّ الأول (بيانات وحدةٍ
                // أخرى) ولا نُسقط الثاني بصمت — نرفض صراحةً كي يتبيّن العميلُ خطأه.
                if (($row->fingerprint ?? null) !== null && ! hash_equals((string) $row->fingerprint, $fp)) {
                    return \App\Support\Platform\Api::error(\App\Support\Platform\Api::IDEMPOTENCY_KEY_REUSED, 422,
                        'مفتاح idempotency أُعيد بطلبٍ مختلف — استعمل مفتاحاً جديداً لكل طلب');
                }

                if ($row->response !== null) {
                    return response(\App\Support\Platform\Idempotency::again($r, (string) $row->response, (string) $row->created_at, $row->rights ?? null), $row->code)
                        ->header('Content-Type', 'application/json')
                        ->header('X-Idempotent-Replay', 'true');
                }

                // (ERR-09) تنفيذٌ اكتمل لكنّ تخزينَ ردّه في الجدول فشل: الردُّ في المخزن
                // الاحتياطيّ — يُعاد كما هو، ولا يُعدّ الحجزُ «يتيماً» فيُنفَّذ مرّةً ثانية
                $fallback = $this->idempotentFallbackGet($tokenId, $ikey);
                if ($fallback && hash_equals((string) ($fallback['fp'] ?? ''), $fp)) {
                    return response(\App\Support\Platform\Idempotency::again($r, (string) $fallback['response'], (string) $row->created_at, $fallback['rights'] ?? null), $fallback['code'])
                        ->header('Content-Type', 'application/json')
                        ->header('X-Idempotent-Replay', 'true');
                }

                // حجز يتيم من محاولة ماتت قبل الإتمام: بعد دقيقة يجوز الاستيلاء عليه
                if (\Illuminate\Support\Carbon::parse($row->created_at)->lt(now()->subMinute())) {
                    \Illuminate\Support\Facades\DB::table('idempotency_keys')
                        ->where('id', $row->id)->whereNull('response')->delete();
                    continue;
                }

                return \App\Support\Platform\Api::error(\App\Support\Platform\Api::IDEMPOTENCY_IN_PROGRESS, 409,
                    'الطلب نفسه قيد المعالجة الآن — أعد المحاولة بعد لحظات', null, [], ['Retry-After' => '5']);
            }
        }

        // (ERR-09) تعذّر الحجزُ مرّتين ولا صفَّ يُفسّره: إمّا مخزنٌ معطوب وإمّا تنظيفٌ انزلق
        // تحتنا مرّتين. كان يمضي **بلا حجز** («لا نعطّل العميل») — فتحٌ عند العطل يسمح
        // بتنفيذٍ مكرّر. الآن يُغلَق: رفضٌ صريحٌ قابلٌ للإعادة، والطلبُ لم يُنفَّذ.
        return \App\Support\Platform\Api::error(\App\Support\Platform\Api::SERVICE_UNAVAILABLE, 503,
            'تعذّر حجزُ مفتاح idempotency الآن فلم يُنفَّذ الطلب — أعد المحاولة بالمفتاح نفسِه بعد لحظات',
            null, [], ['Retry-After' => '5']);
    }

    /** إتمام الحجز: يُملأ الرد المخزن تحت المفتاح (مع تنظيف ما جاوز يومين) */
    protected function idempotentFinish(Request $r, $resp): void
    {
        [$tokenId, $ikey] = $this->ikeyOf($r);
        if (! $ikey) return;

        try {
            \Illuminate\Support\Facades\DB::table('idempotency_keys')
                ->where('token_id', $tokenId)->where('ikey', $ikey)
                ->update(['code' => $resp->getStatusCode(), 'response' => $resp->getContent()]
                    + (hub_has_col('idempotency_keys', 'rights') ? ['rights' => \App\Support\Platform\Idempotency::rights($r)] : []));
            \Illuminate\Support\Facades\DB::table('idempotency_keys')
                ->where('created_at', '<', now()->subDays(2))->delete();
        } catch (\Throwable $e) {
            // فشل التخزين لا يكسر الرد (التنفيذُ تمّ ولا رجعةَ فيه) — ويُبلَّغ (v2.399).
            // (ERR-09) والإبلاغُ وحده لا يمنع تنفيذاً ثانياً: الحجزُ بلا ردٍّ يُعدّ «يتيماً» بعد
            // دقيقة فيُستولى عليه. فيُحفظ الردُّ في مخزنٍ احتياطيّ (الكاش) يقرؤه idempotentBegin
            // قبل أيّ استيلاء — فتصير إعادةُ المحاولة إعادةَ ردٍّ لا تنفيذاً.
            report($e);
            $this->idempotentFallbackPut($tokenId, $ikey, $this->fingerprintOf($r), $resp, \App\Support\Platform\Idempotency::rights($r));
        }
    }

    /** مفتاحُ المخزن الاحتياطيّ لردِّ idempotency (ERR-09) — مجزّأٌ فلا يحمل المفتاحَ خاماً */
    protected function idempotentFallbackKey(string $tokenId, string $ikey): string
    {
        return 'idem:fallback:' . hash('sha256', $tokenId . "\0" . $ikey);
    }

    /** حفظُ الردّ احتياطياً حين يفشل جدولُ idempotency_keys — بعمر تنظيف الجدول نفسِه (يومان) */
    protected function idempotentFallbackPut(string $tokenId, string $ikey, string $fp, $resp, ?string $rights = null): void
    {
        try {
            \Illuminate\Support\Facades\Cache::put($this->idempotentFallbackKey($tokenId, $ikey), [
                'fp' => $fp, 'code' => $resp->getStatusCode(), 'response' => $resp->getContent(), 'rights' => $rights,
            ], now()->addDays(2));
        } catch (\Throwable $e) {
            report($e);   // المخزنان معطوبان معاً: يبقى الأثرُ في السجلّ على الأقلّ
        }
    }

    /** قراءةُ الردّ الاحتياطيّ — null إن لم يوجد أو تعذّرت القراءة */
    protected function idempotentFallbackGet(string $tokenId, string $ikey): ?array
    {
        try {
            $v = \Illuminate\Support\Facades\Cache::get($this->idempotentFallbackKey($tokenId, $ikey));

            return is_array($v) && isset($v['code'], $v['response']) ? $v : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** تحرير حجز لم يكتمل — كي لا يظل المفتاح محجوباً بعد طلب فاشل */
    protected function idempotentRelease(Request $r): void
    {
        [$tokenId, $ikey] = $this->ikeyOf($r);
        if (! $ikey) return;

        try {
            \Illuminate\Support\Facades\DB::table('idempotency_keys')
                ->where('token_id', $tokenId)->where('ikey', $ikey)->whereNull('response')->delete();
        } catch (\Throwable $e) {
            // الحجز اليتيم يُستولى عليه بعد دقيقة على كل حال
        }
    }

    protected function ikeyOf(Request $r): array
    {
        // مالكُ المفتاح عبر سكّةٍ مشتركة (Critic F1): `api_token->id` لسطح التكامل
        // (كما كان حرفاً بحرف — السمةُ مضمونةٌ في مجموعة ApiAuth فيفوز الفرعُ الأوّل)،
        // و`mobile_session->id` لسطح الجوال (كلُّ جلسةٍ مالكٌ مستقلٌّ — لا إعادةَ ردٍّ
        // عبر المستخدمين). لا NULL لطلبٍ مُصادَق — فلا حجزٌ صامتٌ متجاوَزٌ في الجوال.
        $ikey  = trim((string) $r->header('Idempotency-Key'));
        $owner = \App\Support\Platform\Idempotency::owner($r);
        if ($ikey === '' || mb_strlen($ikey) > 120 || ! $owner) return [null, null];

        return [$owner, $ikey];
    }

    /**
     * بصمةُ الطلب: مفتاحٌ واحد لا يخدم إلا طلباً واحداً (مسار + جسم).
     *
     * **متعدّدُ الأجزاء (multipart · Mobile F · LOW-1):** يُفرّغ PHP الجسمَ الخام إلى
     * `$_FILES`/`$_POST` فيعود `getContent()` فارغاً — فطلبان مختلفان (ملفٌّ آخرُ أو
     * سجلٌّ آخر) بالمفتاح نفسِه يتطابقان في البصمة، فيُعاد ردُّ الأوّل **زائفاً** بدل
     * `IDEMPOTENCY_KEY_REUSED`. لذا **عند وجودِ ملفٍّ فقط** نطوي هويّةَ الملفّات
     * (اسمٌ + حجم) وحقولَ النموذج (مرتَّبةً للحتميّة) في البصمة — فطلبُ JSON يبقى
     * حرفاً بحرف (لا ملفَ ⇒ لا إضافة)، وإعادةُ المحاولةِ المشروعة (الطلبُ نفسُه)
     * تبقى بصمةً واحدةً فتُعاد كردٍّ مخزَّن.
     */
    protected function fingerprintOf(Request $r): string
    {
        $base = $r->method() . '|' . $r->path() . '|' . (string) $r->getContent();

        $files = $r->allFiles();
        if ($files) {
            $names = [];
            array_walk_recursive($files, function ($f) use (&$names) {
                if ($f instanceof \Illuminate\Http\UploadedFile) {
                    $names[] = $f->getClientOriginalName() . ':' . (int) $f->getSize();
                }
            });
            sort($names);                                  // ترتيبُ الملفّات لا يغيّر الطلب
            $post = $r->post();
            ksort($post);                                  // حتميّةٌ لا قرعةَ ترتيبِ مفاتيح
            $base .= '|files:' . implode(',', $names)
                   . '|post:' . hash('sha256', (string) json_encode($post));
        }

        return hash('sha256', $base);
    }

    /**
     * قيدُ تدقيقٍ لقراءة الأسرار عبر API — كما يُدقَّق كل كشفٍ في الويب (revealSecret).
     * يُسجَّل فقط حين تُعاد أسرارٌ صريحة فعلاً: وحدةٌ فيها حقل sec ومستخدمٌ يملك كشفها.
     */
    protected function auditApiSecretRead(array $def, int $count, ?string $recordId = null): void
    {
        if ($count < 1) return;
        $hasSec = collect($def['fields'] ?? [])->contains(fn ($f) => ($f['type'] ?? '') === 'sec');
        if (! $hasSec || ! hub_copy_secrets(auth()->user())) return;
        hub_audit('عرض حساس عبر API', (string) ($def['key'] ?? ''), $recordId, $count . ' سجلّ أسرار');
    }

    /**
     * تشكيل السجل قبل إخراجه — يمرّ به **كل** رد يحمل سجلاً (قراءةً وكتابةً):
     *  ١) يُسقط الحقول المخفية بصلاحيات مستوى الحقل،
     *  ٢) يُسقط حقول الأسرار عمّن لا يملك علم رؤيتها (كما تُقنّعها الواجهة تماماً)
     *     — إسقاطاً لا تقنيعاً، فإعادة إرسال السجل بـ PUT لا تدهس السر بقيمة قناع،
     *  ٣) ثم يطبّق اختيار الحقول ?fields=.
     * لا مسار يعيد السجل خاماً بعد اليوم.
     */
    protected function shape(array $def, $row, ?string $fields = null)
    {
        $module = (string) ($def['key'] ?? '');
        $u = auth()->user();
        $canSec = hub_copy_secrets($u);
        $arr = is_array($row) ? $row : $row->toArray();
        // عمودٌ لا يعلنه السجلُّ ويقول محجوباً (`quotes.tcv` من الإجماليّ) يسقط معه
        $arr = array_diff_key($arr, array_flip(UndeclaredColumns::off($module, $arr, $u)));

        // «المستخدمون المخولون» في الخزنة تسري على الـ API كما تسري على الواجهة:
        // قائمة غير فارغة تحجب السر عمّن ليس فيها (والمالك محصّن)
        $allowed = array_values(array_filter(array_map('strval', (array) ($arr['allowed_ids'] ?? []))));
        $inAllowed = ! $allowed || hub_is_owner($u) || in_array((string) $u?->id, $allowed, true);

        foreach ($def['fields'] as $f) {
            $hidden = hub_field_mode($u, $module, $f['key']) === 'hide';
            $secret = ($f['type'] ?? '') === 'sec' && (! $canSec || ! $inAllowed);
            // **SEC-1: حقلٌ يعلن `stepup` (كـPUK) لا يُكشَف عبر مسارِ القراءة دون تصعيدٍ طازج.**
            // الويب يفرض التصعيدَ في `ModuleController::revealSecret` حتّى للمالك؛ وسطحُ التكامل
            // (رمزُ API) لا يملك آليّةَ تصعيدٍ تفاعليّةً أصلاً — فيُسقَط الحقلُ. وسطحُ الجوال يُكشَف
            // فقط بمنحةِ تصعيدٍ ساريةٍ للغرض (mobileStepUpFresh)، وإلا أُسقِط. لا يُقرأ عمّن يقدر
            // على نسخِ الأسرار وحده كما كان — بل يُقرأ التصعيدُ المُعلَنُ على الحقل نفسِه.
            $needStepup = ! empty($f['stepup']) || (string) setting('security.stepup_secrets', '0') === '1';
            if (! $secret && $needStepup && ($f['type'] ?? '') === 'sec') {
                $ms = request()->attributes->get('mobile_session');
                $fresh = $ms instanceof \App\Models\MobileSession
                    && \App\Support\Mobile\MobileSessionService::mobileStepUpFresh($ms, 'reveal:' . $module . ':' . $f['key']);
                if (! $fresh) $secret = true;
            }
            if ($hidden || $secret) { unset($arr[$f['col']]); continue; }
            // **حقلُ التاريخ يوماً لا لحظةً** (v2.399): كان يُسلسَل `2026-01-05` طابعَ UTC
            // `2026-01-04T21:00:00Z` (المنطقة +٣) فتُعيده جولةُ القراءة/الكتابة يوماً إلى الوراء.
            // المواصفةُ تعلنه `format: date` — والإخراجُ يطابقها.
            if (($f['type'] ?? '') === 'date' && ! empty($arr[$f['col']]) && is_string($arr[$f['col']])) {
                try {
                    $d = \Illuminate\Support\Carbon::parse($arr[$f['col']]);
                    $arr[$f['col']] = (str_ends_with($arr[$f['col']], 'Z') || str_contains($arr[$f['col']], '+'))
                        ? $d->setTimezone(config('app.timezone'))->toDateString() : $d->toDateString();
                } catch (\Throwable $e) {
                }
            }
        }

        // **لا تسريبَ لعمودٍ غيرِ مُعلَن** (Permissions 360 · 11.1): shape يُسقط الحقولَ
        // المُعلَنةَ المخفيّة/السرّية، لكنّ عمودَ `meta` (يحمل تكلفةً وبياناتٍ غيرَ مُشكَّلة —
        // يُكتَب من QuoteController/ChangeOrderController) كان يُعاد خاماً حين لا `?fields`.
        // يُسقَط ما لم تُعلِنه الوحدةُ حقلاً باسمِه. ومثلُه `payload` في الموافقات: ما كتبه
        // الطالبُ لحقولٍ قد لا يراها قارئُ الطلب.
        foreach (['meta', 'payload'] as $raw) {
            if (! in_array($raw, array_map(fn ($f) => (string) ($f['col'] ?? ''), $def['fields']), true)) unset($arr[$raw]);
        }

        $want = preg_split('/[،,\s]+/u', (string) $fields, -1, PREG_SPLIT_NO_EMPTY);
        if (! $want) {
            \App\Support\Access\RecordReads::handed($def, $arr, false);

            return $arr;
        }

        $out = ['id' => $arr['id'] ?? null];
        foreach ($def['fields'] as $f) {
            if (in_array($f['key'], $want, true) && array_key_exists($f['col'], $arr)) {
                $out[$f['key']] = $arr[$f['col']];
            }
        }
        \App\Support\Access\RecordReads::handed($def, $out, true);

        return $out;
    }

    /** نطاق المفتاح لمسار لا يمرّ بـ resolveApi (التقارير والفهرس) — مفتاح بلا نطاق يمرّ */
    protected function tokenAllows(string $module, string $op = 'v'): bool
    {
        $t = request()->attributes->get('api_token');

        return ! $t || $t->allows($module, $op);
    }

    /**
     * GET /api/v1/identity/resolve/{q} — المحلّل الموحّد عبر الـAPI: كودُ
     * عهدة/منتج، باركود عالمي، سيريال… الحمولةُ معرِّفاتٌ لا حقولُ سجلٍّ
     * كاملة — تفاصيلُ السجل من مساره القياسي `GET /{module}/{id}` بحقول دوره.
     */
    public function identityResolve(string $q)
    {
        $hit = \App\Support\Security\Identity::resolve($q);
        // العقدُ ثلاثةُ أنواع: خطُّ اتصالٍ (ICCID/MSISDN) يعرفه المحلّلُ ولا يعرفه العقد، فكان مسحُه يُسقط النقطة
        if ($hit['type'] === 'phone') $hit = ['type' => 'none', 'gtin' => false];
        if ($hit['type'] !== 'none') {
            $module = ['asset' => 'assets', 'product' => 'products', 'stock' => 'stock'][$hit['type']];
            abort_unless($this->tokenAllows($module, 'v'), 403, "نطاق هذا المفتاح لا يشمل «{$module}:v»");
        }

        return response()->json(match ($hit['type']) {
            'asset', 'product', 'stock' => [
                'type' => $hit['type'], 'via' => $hit['via'] ?? null,
                'module' => $module,
                'id' => $hit['row']->id,
                'code' => FieldMask::hidden($module, 'code') ? null : ($hit['row']->code ?? null),
                'name' => FieldMask::title($module, $hit['row']),
            ],
            default => ['type' => 'none', 'gtin' => (bool) ($hit['gtin'] ?? false)],
        });
    }

    /** ردُّ سجلٍّ واحد: `data` + `request_id`، وترويسة ETag بنسخته للقفل التفاؤليّ (If-Match) */
    protected function one(array $def, $row, ?string $fields = null, int $status = 200)
    {
        $resp = response()->json([
            'data' => $this->shape($def, $row, $fields),
            'request_id' => \App\Support\Platform\Api::requestId(),
        ], $status);
        if (isset($row->version)) $resp->header('ETag', '"' . (int) $row->version . '"');

        return $resp;
    }

    /**
     * GET /api/v1/openapi.json — مواصفةُ OpenAPI 3.1 **مولَّدةٌ من سجل الوحدات** لا
     * مكتوبةٌ باليد (فلا تتقادم)، مقصورةً على الوحدات التي يراها صاحبُ المفتاح
     * ونطاقُه — فلا يُوثَّق لعميلٍ ما لا يستطيع.
     */
    public function openapi()
    {
        $u = auth()->user();
        $mods = [];
        foreach (hub_modules() as $key => $def) {
            if ($key === 'users' || ! hub_can($u, $key, 'v') || ! ModuleGate::isOn($u, $key) || ! $this->tokenAllows($key, 'v')) continue;
            $mods[] = $key;
        }

        return response()->json(\App\Support\Platform\OpenApi::spec($mods, $u), 200, [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /* ────────── تتبّع المسار الميدانيّ (الجوال) ────────── */

    /**
     * موظفُ المستخدمِ صاحبِ المفتاح — الجلساتُ لصاحبها حصراً، لا يتتبّع أحدٌ غيرَه.
     * ويجب أن يكون «مندوباً ميدانياً» (field_role) — لا تتبّعَ لمن ليس ميدانياً.
     */
    protected function fieldEmp(): \App\Models\Employee
    {
        $emp = \App\Support\Workforce\Workday::emp(auth()->user());
        abort_unless($emp, 403, 'لا ملفَ موظفٍ نشطاً مربوطاً بحسابك');
        abort_if(empty($emp->field_role) || $emp->field_role === '—', 403,
            'التتبّع الميدانيّ لأصحاب الدور الميدانيّ — يُضبط من ملف الموظف');

        return $emp;
    }

    /** بدءُ جلسةٍ بموافقةٍ صريحة — لا تتبّعَ بلا إقرار */
    public function trackStart(Request $r)
    {
        $emp = $this->fieldEmp();
        abort_unless($r->boolean('consent'), 422, 'التتبّع يتطلب موافقةً صريحة (consent=true)');

        $s = \App\Support\Workforce\Tracking::start($emp, [
            'user_id' => auth()->id(),
            'field_day' => $r->input('field_day'),
            'device' => $r->header('X-Device', $r->userAgent()),
        ]);
        hub_audit('بدء جلسة تتبّع ميدانيّ', 'tracks', $s->id, $emp->name);

        return response()->json(['session' => $s->id, 'status' => $s->status, 'started_at' => $s->started_at?->toIso8601String()], 201);
    }

    /** استيعابُ دفعةِ نقاطٍ — للجلسة النشطة لصاحبها حصراً */
    public function trackIngest(Request $r, string $session)
    {
        $emp = $this->fieldEmp();
        $s = \App\Models\TrackSession::where('id', $session)->where('emp_id', $emp->id)->first();
        abort_unless($s, 404);

        $points = $r->input('points', []);
        abort_if(! is_array($points), 422, 'points يجب أن تكون مصفوفة');
        abort_if(count($points) > \App\Support\Workforce\Tracking::BATCH_MAX, 422,
            'الدفعةُ تتجاوز الحدّ (' . \App\Support\Workforce\Tracking::BATCH_MAX . ' نقطة)');

        $res = \App\Support\Workforce\Tracking::ingest($s, $points);

        return response()->json($res + ['session' => $s->id]);
    }

    /** إنهاءُ الجلسة — يبسّط المسار ويحسب المسافة */
    public function trackEnd(Request $r, string $session)
    {
        $emp = $this->fieldEmp();
        $s = \App\Models\TrackSession::where('id', $session)->where('emp_id', $emp->id)->first();
        abort_unless($s, 404);

        \App\Support\Workforce\Tracking::end($s);
        hub_audit('إنهاء جلسة تتبّع ميدانيّ', 'tracks', $s->id, $emp->name . " — {$s->point_count} نقطة");

        return response()->json([
            'session' => $s->id, 'status' => $s->status,
            'points' => $s->point_count, 'distance_m' => $s->distance_m,
        ]);
    }
}
