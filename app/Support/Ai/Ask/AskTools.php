<?php

namespace App\Support\Ai\Ask;

use App\Models\Document;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Documents\DocumentPolicy;
use Illuminate\Support\Str;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\Redactor;

/**
 * **طبقةُ أدواتِ القراءةِ المحكومة — قلبُ المرحلة ٣** (P3-W3).
 *
 * ── **القاعدةُ التي يقوم عليها الملفُّ كلُّه** ──
 *
 * > **لا اتصالَ حرٍّ بالقاعدةِ ولا SQL عامّ.** كلُّ قراءةٍ تمرّ بأداةٍ مُعرَّفةٍ
 * > بوسائطَ مُحقَّقةٍ من **سجلِّ الوحدات**، وتُنفَّذ عبر `hub_can` + `hub_scope`
 * > + `hub_visible_fields` — **الآليّةُ نفسُها التي تحرس الشاشات، لا نسخةٌ منها**.
 *
 * ── **ولمَ خمسُ أدواتٍ عامّةٍ لا أداةٌ لكلِّ وحدة؟** ──
 *
 * سجلُّ الوحداتِ الخمسُ والثمانون **بشكلٍ واحد** (`key · table · model ·
 * display · columns · fields · search`). فخمسُ أدواتٍ تكفيها جميعاً.
 *
 * **والأهمُّ ليس الاختصار:** أداةٌ لكلِّ وحدةٍ تعني ٨٥ سطحَ هجومٍ يُراجَع كلٌّ
 * منها وحدَه، **ووحدةً جديدةً تُنسى فيها الحراسةُ فتُسرّب**. أمّا هنا فوحدةٌ
 * تُضاف غداً تعمل بلا سطرٍ يُكتَب، **وتُحرَس بالحارسِ نفسِه بالضرورة**.
 *
 * ── **والحارسُ الأوّلُ: النموذجُ لا يعرف ما لا يملكه صاحبُ الجلسة** ──
 *
 * `catalog()` تُبنى **لهذا المستخدمِ بعينِه**: وحدةٌ لا يملك `v` عليها **لا
 * تظهر في وصفِ الأدواتِ المُسلَّمِ للنموذجِ أصلاً**. فلا يُمنَع منها — **لا
 * يعرف أنّها موجودة**. وهذا يُبطل صنفَ «حقنِ الأداة» عند منبعِه.
 *
 * **والحارسُ الثاني عند التنفيذ** يبقى قائماً حزاماً ثانياً: نداءٌ بوحدةٍ خارجَ
 * القائمةِ يُرَدّ — **ولا يُصحَّح ولا يُخمَّن**.
 */
final class AskTools
{
    /**
     * الأدواتُ — **قراءةٌ محضةٌ كلُّها، ولا أداةَ تكتب.** الخمسُ الأولى على سجلِّ الوحدات،
     * والسادسةُ (`hub_findings` · المرحلة ٢ في `docs/ai-hub/46-ai-roadmap.md`) تقرأ نتائجَ المدقّق
     * **عبر `AuditorSignals` نفسِه** — بشروطه الخمسة لكلِّ مشاهد، فلا قاعدةَ رؤيةٍ ثانية.
     */
    public const TOOLS = ['hub_modules', 'hub_search', 'hub_list', 'hub_record', 'hub_count', 'hub_findings', 'hub_semantic',
        'hub_report_compliance'];

    /**
     * **الأدواتُ الكاتبة: فارغةٌ بقرارِ مالكٍ محسوم.**
     *
     * والثابتُ كان مكتوباً في خمسِ وثائقَ وغيرَ موجودٍ في الشيفرةِ سطراً —
     * **وعدٌ بلا حارس**. فمن يقرأ الوثيقةَ يطمئنّ، ومن يُضيف أداةً كاتبةً غداً
     * لا يصطدم بشيء. وكتابتُه هنا تجعله **قابلاً للفحصِ آليّاً**: حارسٌ يقرأ
     * هذا الثابتَ ويقرأ ما خرج إلى البوّابةِ فعلاً، فلا يُوسَّع صمتاً.
     *
     * وتوسيعُه **قرارُ مالكٍ لا تفصيلُ تنفيذ**.
     */
    public const WRITE_TOOLS = [];

    /** كلُّ ما يُقبَل اسماً لأداة: الثماني والمسجَّلةُ بعقدِ `AskTool` @return list<string> */
    public static function names(): array
    {
        return [...self::TOOLS, ...AskToolRegistry::current()->keys()];
    }

    /** مفرداتُ الترشيحِ المغلقة — **لا عاملَ خارجَها يُقبَل** */
    public const OPS = ['eq', 'ne', 'contains', 'gt', 'lt'];

    /** سقفُ الصفوفِ لكلِّ نداء — يُقصّ ولا يُرفَض */
    public const MAX_ROWS = AskPolicy::MAX_ROWS_PER_TOOL;

    /** أطولُ قيمةِ حقلٍ تُسلَّم — نصٌّ طويلٌ يُغرِق السياقَ ويُنفق */
    public const MAX_VALUE_CHARS = 300;

    /** @var array<string, true> حقولُ آخر `project` التي قُصّت */
    private static array $clipped = [];

    /** أكثرُ مَن يُفحَص امتثالُهم في نداءٍ واحد — وما فوقَه يُعلَن */
    public const MAX_STAFF = 500;

    /** أكثرُ المرشِّحاتِ في نداءٍ واحد، وأطولُ قيمةِ مرشِّح — وما فوقَهما يُرَدّ لا يُقصّ */
    public const MAX_FILTERS = 5;
    public const MAX_FILTER_CHARS = 120;

    /** **الحدُّ الأدنى للبحثِ** — حرفٌ واحدٌ يُعيد الجدولَ كلَّه فعليّاً */
    public const MIN_SEARCH_CHARS = 2;

    // ── ① الكتالوجُ — يُبنى لهذا المستخدمِ وحدَه ────────────────────────

    /**
     * **الوحداتُ التي يملك هذا المستخدمُ عرضَها** — ولا شيءَ سواها.
     *
     * @return array<string, array{label: string, fields: list<string>, searchable: bool}>
     */
    public static function catalog(mixed $user = null): array
    {
        $u   = $user ?? auth()->user();
        $out = [];

        foreach (hub_modules() as $key => $def) {
            if (! is_array($def) || ! hub_can($u, $key, 'v') || ! ModuleGate::isOn($u, $key) || ModuleGate::isPrivate($key)) continue;
            if (! self::modelOf($key)) continue;

            $fields = array_values(array_unique(array_map(
                static fn ($f) => (string) ($f['key'] ?? ''),
                self::readableFields($u, $key, $def)
            )));
            $fields = array_values(array_filter($fields, static fn ($f) => $f !== ''));

            $out[$key] = [
                'label'      => (string) ($def['label'] ?? $key),
                'fields'     => $fields,
                'searchable' => ! empty($def['search']),
            ];
        }

        ksort($out);   // **ترتيبٌ حتميّ** — فوصفُ الأدواتِ لا يتبدّل بين نداءين

        return $out;
    }

    /**
     * **وصفُ الأدواتِ بشكلِ البوّابة** — من الكتالوجِ نفسِه لا من قائمةٍ ثانية.
     *
     * الشكلُ شكلُ «وصفِ أداةٍ» في الواجهةِ القياسيّة كما قُرئ من عقدِ الإصدارِ
     * المثبَّت (المرجعُ بالملفِّ والسطرِ في `docs/ai-hub/24-litellm-chat-contract.md`
     * §٢)، **وهو عقدُ البوّابةِ لا عقدُ مزوّدٍ بعينِه**: البوّابةُ تترجمه إلى
     * شكلِ كلِّ مزوّدٍ عندها، فنحن نكتبه مرّةً واحدة.
     *
     * **والمرجعُ في الوثيقةِ لا هنا عمداً**: حارسُ «لا طبقةَ نقلٍ لمزوّدٍ داخل
     * Hub» يمسح `app/` على أسماءِ المزوّدين، **ويصدق في منعِه**. فاسمُ نوعٍ
     * أو مسارُ ملفٍّ يحمل اسمَ مزوّدٍ يبقى في الوثيقةِ حيث يفيد، ولا يدخل
     * الشيفرةَ حيث يُضعِف حارساً قائماً.
     *
     * ── **ولمَ تُبنى القائمةُ من الكتالوجِ في كلِّ نداء؟** ──
     *
     * لأنّ `enum` الوحداتِ هنا **هو الحارسُ الأوّلُ في شكلٍ يفهمه النموذج**:
     * وحدةٌ لا يملكها صاحبُ الجلسةِ **لا تظهر في المفرداتِ المتاحةِ للاختيار**.
     * فلا يُمنَع منها — لا يعرف أنّها موجودة. وقائمةٌ ثابتةٌ مكتوبةٌ في مكانٍ
     * آخرَ كانت ستنحرف عن الكتالوجِ بعد أوّلِ وحدةٍ تُضاف، **وتُفشي أسماءَ ما
     * لا يملكه السائل**.
     *
     * **ولا وسيطَ يُعلَن ولا يُنفَّذ.** لا `limit` ولا `page` هنا لأنّ
     * `hub_list` لا يقرؤهما — سقفُ الصفوفِ ثابتٌ في الخادم. وإعلانُ وسيطٍ
     * مُتجاهَلٍ يجعل النموذجَ يظنّ أنّه ضيّق نتيجةً وهو لم يضيّق شيئاً.
     *
     * @param  array<string, array{label:string, fields:list<string>, searchable:bool}>  $catalog
     * @param  list<string>  $without  ما لا يلزم هذا السؤال (`AskSpecialists`)
     * @return list<array{type:string, function:array}>
     */
    public static function schema(array $catalog, mixed $user = null, array $without = []): array
    {
        $modules = array_keys($catalog);

        $moduleArg = ['type' => 'string', 'description' => 'مفتاحُ الوحدة'];
        // **مصفوفةٌ فارغةٌ ليست `enum` صالحاً** — ومن لا وحدةَ له لا يُرسَل له قيدٌ فاسد
        if ($modules !== []) $moduleArg['enum'] = array_values($modules);

        $filters = [
            'type'        => 'array',
            'description' => 'ترشيحٌ بحقلٍ مرئيٍّ وعاملٍ من المفرداتِ المغلقة',
            'items'       => [
                'type'       => 'object',
                'properties' => [
                    'field' => ['type' => 'string', 'description' => 'حقلٌ من `fields` المُعلَنةِ للوحدة'],
                    'op'    => ['type' => 'string', 'enum' => self::OPS],
                    'value' => ['type' => 'string'],
                ],
                'required'   => ['field', 'op', 'value'],
            ],
        ];

        $fn = static function (string $name, string $desc, array $props, array $required = []): array {
            $params = [
                'type'       => 'object',
                // **كائنٌ فارغٌ لا مصفوفةٌ فارغة**: `[]` يُسلسَل `[]` في JSON،
                // و`properties` يجب أن يكون كائناً — ومزوّدٌ صارمٌ يردّه ٤٠٠
                'properties' => $props === [] ? new \stdClass() : $props,
            ];

            // **ولا `required` فارغةٌ تُرسَل**: مسموحةٌ في المسوّداتِ المتأخّرةِ
            // ومرفوضةٌ في المبكّرة، وإرسالُها بلا حاجةٍ يشتري خطرَ رفضٍ بلا مقابل
            if ($required !== []) $params['required'] = array_values($required);

            return ['type' => 'function',
                    'function' => ['name' => $name, 'description' => $desc, 'parameters' => $params]];
        };

        $out = [
            $fn('hub_modules', 'فهرسُ الوحداتِ المتاحةِ لصاحبِ الجلسة (مفتاحٌ وعنوان). '
                . 'ومع `module` يعيد حقولَ تلك الوحدةِ وحدَها. '
                . 'ولعدِّ صفوفِ وحدةٍ لا تحتج إليه: نادِ `hub_count` بمفتاحِ الوحدةِ مباشرةً.',
                ['module' => ['type' => 'string', 'description' => 'مفتاحُ وحدةٍ لطلبِ حقولِها وحدَها']]),
            $fn('hub_search', 'بحثٌ نصّيٌّ عبر الوحداتِ المتاحة. حرفان على الأقلّ.',
                ['q' => ['type' => 'string', 'minLength' => self::MIN_SEARCH_CHARS]], ['q']),
            $fn('hub_list', 'يعيد صفوفَ وحدةٍ داخلَ نطاقِ صاحبِ الجلسة. السقفُ '
                . self::MAX_ROWS . ' صفّاً ويُعلَن القصُّ في النتيجة.',
                ['module' => $moduleArg, 'filters' => $filters], ['module']),
            $fn('hub_record', 'يعيد سجلّاً واحداً بمعرّفِه — إن كان داخلَ نطاقِ صاحبِ الجلسة.',
                ['module' => $moduleArg, 'id' => ['type' => 'string']], ['module', 'id']),
            $fn('hub_count', 'يعيد عدَّ الصفوفِ داخلَ النطاقِ بلا تسليمِ صفٍّ واحد. '
                . '**استعملها لكلِّ سؤالِ «كم»** — ولا تجلب صفوفاً لتعدَّها بنفسِك.',
                ['module' => $moduleArg, 'filters' => $filters], ['module']),
            $fn('hub_findings', 'ملاحظاتُ «المدقّق» المفتوحةُ التي يراها صاحبُ الجلسة: ما رصده على عملِ الفريق '
                . '(تقاريرُ منسوخة · عائقٌ متكرّر · ساعاتٌ بلا تقدّم · قرارٌ بلا مهمّة…) مع سجلِّه. '
                . 'ومع `module` تقتصر على ما موضوعُه تلك الوحدة. **رصدٌ آليٌّ يُتحقَّق منه لا حكم.**',
                ['module' => $moduleArg]),
            // **العقلُ الثاني يُعلَن حين يعمل فقط** — أداةٌ تُعلَن ولا تعمل تُنفق خطوةَ نموذجٍ على لا شيء
            ...(\App\Support\Ai\Brain\Brain::ready() ? [$fn('hub_semantic', 'بحثٌ **بالمعنى** في نصوص النظام المفهرسة (المعرفة والمحاضر والقرارات والمشاريع والمهامّ '
                . 'والمشاكل والتذاكر — وكاملِ النظام ومنه التقاريرُ اليوميّة إن وُسّع النطاق) — لسؤالٍ لا تعرف كلماتِه الحرفيّة («ما قرّرناه بشأن المورّدين؟»). '
                . 'يعيد سجلّاتٍ يراها صاحبُ الجلسة مرتّبةً بالقرب؛ اقرأ تفاصيلَها بـhub_record.',
                ['q' => ['type' => 'string', 'minLength' => self::MIN_SEARCH_CHARS]], ['q'])] : []),
            // **مَن سلّم تقريرَه ومَن لم يسلّم** — سؤالٌ عن غائبٍ لا صفَّ له، فلا يُجاب بالعدّ.
            // يُعلَن لمن يرى الموارد البشرية وحدَه (`hr` في كتالوجه) — كما يُملأ امتثالُ الفريق على الجوال
            ...(isset($catalog['hr']) ? [$fn('hub_report_compliance', 'امتثالُ التقارير اليوميّة ليومٍ واحد: '
                . 'كم موظّفاً سلّم تقريرَه، ومَن **لم يسلّم** (بالاسم)، ومَن في إجازة أو لا يلزمه تقرير — من المُحلِّل '
                . 'المركزيّ نفسِه الذي تبني عليه شاشةُ التقارير. **استعملها لكلِّ سؤالٍ عن تقريرٍ لم يُسلَّم أو التزامِ الفريق.** '
                . '`date`: `today` أو `yesterday` أو تاريخٌ بصيغة YYYY-MM-DD.',
                ['date' => ['type' => 'string', 'description' => 'today | yesterday | YYYY-MM-DD']])] : []),
            // **والمسجَّلةُ بعقدِ `AskTool`** — لصاحبِ الجلسةِ وحدَه، وبلا كتالوجٍ لا أداة
            ...($catalog === [] ? [] : array_values(AskToolRegistry::current()->offered($user ?? auth()->user(), $catalog, $without))),
        ];

        // ما أسقطه `AskSpecialists` لهذا السؤال: يُنقص من المتاح ولا يزيد فيه
        return $without === [] ? $out : array_values(array_filter($out, fn (array $t) => ! in_array($t['function']['name'], $without, true)));
    }

    // ── ② التنفيذُ — بابٌ واحدٌ لكلِّ الأدوات ──────────────────────────

    /**
     * **ينفّذ أداةً بوسائطَ غيرِ موثوقة** — والجوابُ موحَّدُ الشكل.
     *
     * والوسائطُ **تأتي من النموذجِ فهي مدخلُ مهاجم**: تُحقَّق كما يُحقَّق طلبُ
     * HTTP، **لا كما تُقرَأ قيمةٌ داخليّة**.
     *
     * @return array{ok: bool, tool: string, module: ?string, rows: list<array<string,mixed>>,
     *               count: ?int, error: ?string, truncated: bool}
     */
    public static function run(string $tool, array $args, mixed $user = null,
                               int $maxValue = self::MAX_VALUE_CHARS): array
    {
        $u = $user ?? auth()->user();

        if (AskToolRegistry::current()->has($tool)) return AskToolRegistry::current()->run($tool, $args, $u);
        if (! in_array($tool, self::TOOLS, true)) {
            return self::fail($tool, 'أداةٌ غيرُ معروفة');
        }
        if ($u === null || ! AskPolicy::canAsk($u)) {
            return self::fail($tool, 'لا صلاحيّةَ لاستعمالِ المساعد');
        }

        return match ($tool) {
            'hub_modules' => self::toolModules($u, $args),
            'hub_search'  => self::toolSearch($u, $args),
            'hub_list'    => self::toolList($u, $args) + self::said($u, $args),
            // **وسقفُ القيمة من الخادم لا من الوسائط**: المساعدُ التنفيذيّ يقرأ المحضرَ كاملاً
            // (مسودةُ القرارات من أوّل ٣٠٠ حرفٍ تُسقط ما بعدها صامتةً)، والنموذجُ لا يختاره
            'hub_record'  => self::toolRecord($u, $args, max(self::MAX_VALUE_CHARS, $maxValue)),
            'hub_count'   => self::toolCount($u, $args) + self::said($u, $args),
            'hub_findings' => self::toolFindings($u, $args),
            'hub_semantic' => self::toolSemantic($u, $args),
            'hub_report_compliance' => self::toolReportCompliance($u, $args),
        };
    }

    // ── الأدوات ────────────────────────────────────────────────────────

    /** **ما الذي يمكن سؤالي عنه؟** — أسماءٌ ووسومٌ، **ولا صفَّ بيانات** */
    /**
     * **فهرسُ الوحدات — كاملاً ومُقتضَباً معاً** (إصلاحُ قبولِ الإنتاج `71b0059e`).
     *
     * ── **العطبُ الذي كان** ──
     *
     * كان الفهرسُ يحمل **أسماءَ حقولِ كلِّ وحدة**: ألفٌ وأربعُمئةٍ وسبعةٌ
     * وأربعون اسمَ حقلٍ عبر خمسٍ وثمانين وحدة — **تسعةَ عشرَ ألفَ حرفٍ** من
     * أربعةٍ وعشرين ألفاً هي ميزانيّةُ السياقِ كلُّها. ثمّ يقصّه وعاءُ السياقِ
     * إلى **خمسةٍ وعشرين صفّاً** بحدِّ صفوفِ **البيانات**، فيصل النموذجَ
     * خمسٌ وعشرون وحدةً أبجديّاً — و`projects` التاسعةُ والخمسون.
     *
     * **فالسائلُ يسأل عن المشاريعِ ودليلُه لا يذكرها.**
     *
     * ── **والعلاجُ بنيويٌّ لا سقفٌ أكبر** ──
     *
     *  · الفهرسُ **مفتاحٌ وعنوانٌ فقط** — فيسع الخمسَ والثمانين في أقلَّ من
     *    ربعِ الميزانيّة، وهو نفسُه ما تُعلنه مفرداتُ `enum` فلا يكشف جديداً.
     *  · **والحقولُ تُطلَب لوحدةٍ بعينِها** — من يريد أن يُرشِّح يسأل عن حقولِ
     *    وحدتِه وحدَها، ولا يُحمَّل الجميعُ ثمنَ حاجةِ واحد.
     *  · وهو **فهرسٌ لا بيانات**، فلا يُقصّ بحدِّ صفوفِ البيانات.
     */
    private static function toolModules(mixed $u, array $args = []): array
    {
        $catalog = self::catalog($u);
        $one     = trim((string) ($args['module'] ?? ''));

        // **حقولُ وحدةٍ بعينِها** — والوحدةُ تُتحقَّق من الكتالوجِ لا من قولِ النموذج
        if ($one !== '') {
            if (! isset($catalog[$one])) {
                return self::fail('hub_modules', 'وحدةٌ غيرُ متاحةٍ لصاحبِ الجلسة');
            }

            return self::ok('hub_modules', $one, [[
                'module' => $one,
                'label'  => $catalog[$one]['label'],
                'fields' => implode(',', $catalog[$one]['fields']),
            ]], false, true);
        }

        $rows = [];
        foreach ($catalog as $key => $meta) {
            $rows[] = ['module' => $key, 'label' => $meta['label']];
        }

        return self::ok('hub_modules', null, $rows, false, true);
    }

    /**
     * **بحثٌ عبر الوحدات** — بمسارِ البحثِ المحكومِ القائم.
     *
     * ولا يُكتَب بحثٌ ثانٍ: `AskSearch` يلفّ منطقَ `SearchController` نفسَه،
     * **فبحثٌ ثانٍ ينحرف عن الأوّلِ بعد شهرٍ ويُسرّب حيث لا يُسرّب الأوّل**.
     */
    private static function toolSearch(mixed $u, array $args): array
    {
        $q = trim((string) ($args['q'] ?? ''));
        if (mb_strlen($q) < self::MIN_SEARCH_CHARS) {
            return self::fail('hub_search', 'نصُّ البحثِ أقصرُ من حرفين');
        }

        $allowed = self::catalog($u);
        $rows    = [];

        foreach (AskSearch::across($q, $u, self::MAX_ROWS) as $hit) {
            // **حزامٌ ثانٍ**: ما ليس في كتالوجِ هذا المستخدمِ لا يمرّ ولو أعاده البحث
            if (! isset($allowed[$hit['module']])) continue;

            $rows[] = [
                'module' => (string) $hit['module'],
                'label'  => (string) $hit['label'],
                'id'     => (string) $hit['id'],
                'name'   => self::clip((string) $hit['name']),
            ];
        }

        return self::ok('hub_search', null, $rows);
    }

    /** **صفوفُ وحدةٍ داخلَ نطاقِ المستخدم** — بترشيحٍ من مفرداتٍ مغلقة */
    private static function toolList(mixed $u, array $args): array
    {
        [$module, $def, $err] = self::resolveModule($u, $args);
        if ($err !== null) return self::fail('hub_list', $err);

        $q = self::scopedQuery($u, $module);
        if ($q === null) return self::fail('hub_list', 'تعذّر بناءُ استعلامٍ لهذه الوحدة');

        $fields = self::fieldMap($u, $module, $def);

        // ── الترشيح: حقلٌ من المرئيِّ وعاملٌ من المفردات، **وما عداهما يُرَدّ** ──
        [$filters, $bad] = self::filters($args);
        if ($bad !== null) return self::fail('hub_list', $bad);
        foreach ($filters as $f) {
            $col = $fields[$f['field']] ?? null;
            if ($col === null) {
                return self::fail('hub_list', 'حقلٌ غيرُ متاحٍ للترشيح: ' . $f['field']);
            }
            self::applyFilter($q, $col, $f['op'], $f['value']);
        }

        if (($co = self::picked($u, $module, $args)) !== null) $q->where((string) hub_company_col($module), $co);

        // **ترتيبٌ حتميٌّ ينتهي بـ`id`** — وإلّا فأيُّ صفوفٍ تظهر قرعةٌ بين المحرّكَين
        $rows = $q->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::MAX_ROWS + 1)->get();

        $truncated = $rows->count() > self::MAX_ROWS;
        self::read($u, $module, $rows->take(self::MAX_ROWS)->pluck('id'), $fields);

        return ['level' => self::askedBy($u, $module, $filters, $fields), 'filters' => $filters] + self::ok('hub_list', $module,
            self::project($rows->take(self::MAX_ROWS), $fields), $truncated);
    }

    /** **صفٌّ واحدٌ بمعرّفِه** — و٤٠٤ خارجَ النطاقِ كما في الشاشةِ سواءً بسواء */
    private static function toolRecord(mixed $u, array $args, int $max = self::MAX_VALUE_CHARS): array
    {
        [$module, $def, $err] = self::resolveModule($u, $args);
        if ($err !== null) return self::fail('hub_record', $err);

        $id = trim((string) ($args['id'] ?? ''));
        if ($id === '') return self::fail('hub_record', 'لا معرّفَ للسجلّ');

        $q = self::scopedQuery($u, $module);
        if ($q === null) return self::fail('hub_record', 'تعذّر بناءُ استعلامٍ لهذه الوحدة');

        $row = $q->whereKey($id)->first();
        if ($row === null) {
            // **ولا يُقال «ممنوع»**: التفريقُ بين «غيرُ موجود» و«ليس لك» يُفشي الوجود
            return self::fail('hub_record', 'لا سجلَّ بهذا المعرّفِ في نطاقِك');
        }

        self::$clipped = [];
        $fields = self::fieldMap($u, $module, $def);
        self::read($u, $module, (string) $row->id, $fields);
        $res = self::ok('hub_record', $module, self::project(collect([$row]), $fields, $max));

        // **الحقولُ التي قُصّت** — تُقال عند القصّ نفسِه لا بطول الناتج (القصُّ على فراغٍ يُقلّم ويُخفي نفسَه)
        return $res + ['clipped' => array_keys(self::$clipped)];
    }

    /** حقولُ السجلِّ سُلّمت للسائل: تُسجَّل قراءتُه إن كانت الوحدةُ متتبَّعة (D-032) */
    private static function read(mixed $u, string $module, iterable|string $ids, array $fields): void
    {
        if ($u instanceof \App\Models\User) \App\Support\Access\RecordReads::note($module, $ids, 'ask', array_keys($fields), $u);
    }

    /** **عدٌّ داخلَ النطاق** — ولا صفَّ يُسلَّم، فالعددُ وحدَه جوابُ سؤالٍ كثير */
    private static function toolCount(mixed $u, array $args): array
    {
        [$module, $def, $err] = self::resolveModule($u, $args);
        if ($err !== null) return self::fail('hub_count', $err);

        $q = self::scopedQuery($u, $module);
        if ($q === null) return self::fail('hub_count', 'تعذّر بناءُ استعلامٍ لهذه الوحدة');

        $fields = self::fieldMap($u, $module, $def);
        [$filters, $bad] = self::filters($args);
        if ($bad !== null) return self::fail('hub_count', $bad);
        foreach ($filters as $f) {
            $col = $fields[$f['field']] ?? null;
            if ($col === null) {
                return self::fail('hub_count', 'حقلٌ غيرُ متاحٍ للترشيح: ' . $f['field']);
            }
            self::applyFilter($q, $col, $f['op'], $f['value']);
        }

        if (($co = self::picked($u, $module, $args)) !== null) $q->where((string) hub_company_col($module), $co);

        $r = self::ok('hub_count', $module, []);
        $r['count'] = (int) $q->count();
        $r['level'] = self::askedBy($u, $module, $filters, $fields);
        $r['by'] = self::spell($filters, $def);
        $r['filters'] = $filters;

        return $r;
    }

    /**
     * بِمَ رُشِّح العدُّ، بأسماء حقوله: «الحالة = نشط». يُكتب تحت بطاقة الرقم (`AskBlocks`) فلا يُقرأ عددٌ ضُيِّق على أنه الكل
     *
     * @param  list<array{field:string, op:string, value:string}>  $filters
     */
    public static function spell(array $filters, array $def): string
    {
        $labels = array_column((array) ($def['fields'] ?? []), 'label', 'key');
        $ops = ['eq' => '=', 'ne' => 'غير', 'contains' => 'يحوي', 'gt' => 'أكبر من', 'lt' => 'أقل من'];

        return implode('، ', array_map(fn (array $f) => ($labels[$f['field']] ?? 'المعرّف') . ' ' . $ops[$f['op']] . ' «'
            . (Str::isUuid($f['value']) ? 'سجلّ محدّد' : self::clip(Redactor::text($f['value']), 60)) . '»', $filters));
    }

    /**
     * درجةُ ما رُشِّح به (`Sensitivity`): «كم إجازةً لفلان؟» عددٌ يقول إجازتَه، و«من راتبُه فوق ألفين؟» قائمةُ أسماءٍ تقول الراتب.
     * وفي وحدةٍ بعضُ سجلّاتها رواتبُ وإجازات يُسأل عمّا سُمّي بلا مقارنتِه: «راتبُ سالم فوق ثلاثة آلاف؟ صفر» جوابٌ عن راتبه أيضاً.
     *
     * @param  list<array{field:string, op:string, value:string}>  $filters
     * @param  array<string, string>  $fields
     */
    private static function askedBy(mixed $u, string $module, array $filters, array $fields): string
    {
        $by = array_values(array_filter($filters, fn (array $f) => $f['field'] !== 'id'));
        $level = Sensitivity::of($module, ...array_column($by, 'field'));
        if (($raises = Sensitivity::raises($module)) === []) return $level;

        $named = array_filter($filters, fn (array $f) => ! in_array($f['op'], ['gt', 'lt'], true) && ($f['field'] === 'id'
            || isset($raises[$fields[$f['field']]]) || Classification::exceeds(Sensitivity::field($module, $f['field']), Classification::INTERNAL)));
        $q = $named === [] ? null : self::scopedQuery($u, $module);
        if ($q === null) return $level;
        foreach ($named as $f) self::applyFilter($q, $fields[$f['field']], $f['op'], $f['value']);

        return Sensitivity::raising($q, $module)->exists() ? Classification::RESTRICTED : $level;
    }

    // ── الداخل ─────────────────────────────────────────────────────────

    /**
     * **يفكّ اسمَ الوحدةِ ويتحقّق من حقِّ هذا المستخدمِ فيها.**
     *
     * @return array{0: string, 1: array, 2: ?string}
     */
    /**
     * **ملاحظاتُ المدقّق كما يراها هذا المشاهدُ في مركز الفعل — لا أكثر.**
     *
     * لا استعلامَ على `ai_findings` هنا: القراءةُ كلُّها عبر `AuditorSignals::visibleTo` — الشروطُ
     * الخمسة (سجلّاتُ الشاهد مرئيّة · لا حقلَ محجوب · **ليس عملَه هو** · بوّابةُ الموضوع · لا حسابَ
     * عميل) — ثمّ يُسقَط ما رفضه مديرٌ أو أجّله كما في الملخّص. فالموظّفُ لا يقرأ هنا حكمَ الآلة على
     * عمله (قرارُ المالك §٣.٦)، والمسودةُ ورابطُها لا يُسلَّمان (للمدير في شاشته).
     */
    /**
     * **امتثالُ التقارير ليومٍ** — من `DailyWorkCompliance::resolveMany` (المُحلِّلُ المركزيّ) بنطاق `hr`
     * كما يبنيه تقريرُ الفريق (`MobileTeamReportsController::compliance`)، والاسمُ والقسمُ بحجب الحقول.
     * الصفُّ الأوّل ملخّصٌ بلا معرّف، ثمّ صفٌّ لكلِّ مَن لم يسلّم أوّلاً (بمعرّف الموظّف مرجعاً).
     */
    private static function toolReportCompliance(mixed $u, array $args): array
    {
        if (! $u instanceof \App\Models\User || ! hub_can($u, 'hr', 'v')) {
            return self::fail('hub_report_compliance', 'لا صلاحيّةَ لقراءة امتثالِ الموظّفين');
        }
        $today = \App\Support\Platform\BusinessDate::today();
        $raw = strtolower(trim((string) ($args['date'] ?? 'today')));
        try {
            $date = match (true) {
                $raw === '' || $raw === 'today' => $today,
                $raw === 'yesterday' => \Illuminate\Support\Carbon::parse($today)->subDay()->toDateString(),
                (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) => \Illuminate\Support\Carbon::parse($raw)->toDateString(),
                default => null,
            };
        } catch (\Throwable $e) {
            $date = null;
        }
        if ($date === null) return self::fail('hub_report_compliance', 'تاريخٌ غيرُ مفهوم — today أو yesterday أو YYYY-MM-DD');

        $emps = hub_company_scope(hub_scope(\App\Models\Employee::query(), 'hr'), 'hr')
            ->whereNull('deleted_at')->where('status', 'نشط')
            ->orderBy('name')->orderBy('id');
        $total = (clone $emps)->count();
        $emps = $emps->limit(self::MAX_STAFF)->get(['id', 'name', 'dept', 'user_id']);
        // قُدِّم أو لم يُقدَّم تُحسب من يوم التقرير ومن الإجازة، فمن حُجب عنه أحدُهما لا يُجاب بها
        if ((new \App\Support\Workforce\DayMask($u))->hides('report') || (new \App\Support\Workforce\DayMask($u))->hides('leave')) {
            return self::fail('hub_report_compliance', 'امتثال التقارير محجوب عن دورك');
        }
        $comp = \App\Support\Workforce\DailyWorkCompliance::resolveMany($emps, $date);
        $showName = hub_field_mode($u, 'hr', 'name') !== 'hide';
        $showDept = hub_field_mode($u, 'hr', 'dept') !== 'hide';

        $tally = ['submitted' => 0, 'missing' => 0, 'pending' => 0, 'on_leave' => 0, 'not_required' => 0];
        $people = [];
        foreach ($emps as $e) {
            $c = (array) ($comp[$e->id] ?? []);
            [$key, $label] = match (true) {
                (bool) ($c['on_leave'] ?? false) => ['on_leave', 'إجازة'],
                ! ($c['report_required'] ?? true) => ['not_required', 'لا يلزمه تقرير'],
                (bool) ($c['report_submitted'] ?? false) => ['submitted', 'سلّم'],
                (bool) ($c['verdict_pending'] ?? false) => ['pending', 'لم يحن الموعد'],
                default => ['missing', 'لم يسلّم'],
            };
            $tally[$key]++;
            $people[] = ['id' => (string) $e->id, 'name' => $showName ? $e->name : null,
                'dept' => $showDept ? $e->dept : null, 'status' => $label, 'rank' => $key === 'missing' ? 0 : 1];
        }
        // مَن لم يسلّم أوّلاً — فسقفُ الصفوفِ لا يُسقط الجوابَ المطلوب
        usort($people, fn ($a, $b) => [$a['rank'], (string) $a['name'], $a['id']] <=> [$b['rank'], (string) $b['name'], $b['id']]);
        $people = array_map(function ($p) { unset($p['rank']); return $p; }, $people);

        $summary = ['date' => $date, 'employees' => $emps->count()] + $tally;
        // فوق السقفِ يُقال كم الباقي — فالأعدادُ أعلاه لمن فُحص لا للمنشأة كلِّها
        if ($total > $emps->count()) $summary += ['employees_total' => $total, 'note' => 'الأعدادُ لأوّلِ ' . $emps->count() . ' موظّفاً من ' . $total];
        $rows = array_merge([$summary], array_slice($people, 0, self::MAX_ROWS - 1));

        return self::ok('hub_report_compliance', 'hr', $rows, count($people) > self::MAX_ROWS - 1 || $total > $emps->count());
    }

    /** **العقلُ الثاني** — أقربُ السجلّات بالمعنى، محكومةً بنطاق السائل وحقوله (`Brain::search`) */
    private static function toolSemantic(mixed $u, array $args): array
    {
        $q = trim((string) ($args['q'] ?? ''));
        if (mb_strlen($q) < self::MIN_SEARCH_CHARS) return self::fail('hub_semantic', 'نصُّ البحثِ أقصرُ من حرفين');
        if (! $u instanceof \App\Models\User || ! \App\Support\Ai\Brain\Brain::ready()) {
            return self::fail('hub_semantic', 'البحثُ بالمعنى غيرُ مفعّل — استعمل hub_search');
        }
        $res = \App\Support\Ai\Brain\Brain::search($u, $q, min(8, self::MAX_ROWS));
        if (! $res['ok']) return self::fail('hub_semantic', 'تعذّر البحثُ بالمعنى الآن — استعمل hub_search');

        $rows = array_map(fn ($h) => ['id' => $h['id'], 'module' => $h['module'], 'label' => $h['label'],
            'title' => $h['title'], 'score' => (string) $h['score']], $res['hits']);

        return self::ok('hub_semantic', null, $rows, (bool) $res['partial']);
    }

    private static function toolFindings(mixed $u, array $args): array
    {
        $module = null;
        if (trim((string) ($args['module'] ?? '')) !== '') {
            [$module, , $err] = self::resolveModule($u, $args);
            if ($err !== null) return self::fail('hub_findings', $err);
        }
        if (! $u instanceof \App\Models\User) return self::fail('hub_findings', 'لا صلاحيّةَ لاستعمالِ المساعد');

        $all = \App\Support\Ai\Auditor\AuditorSignals::visibleTo($u);
        $hide = \App\Support\Ai\Auditor\AuditorSignals::hiddenKeys(array_values(array_filter(array_column($all, 'key'))));

        $rows = [];
        foreach ($all as $sig) {
            if (isset($hide[$sig['key'] ?? ''])) continue;
            // وملاحظةُ الدفاتر موضوعُها شركة، وتُسأل عنها بوحدات المال التي بُنيت عليها
            if ($module !== null && ($sig['module'] ?? null) !== $module && ! in_array($module, $sig['areas'] ?? [], true)) continue;
            $rows[] = [
                'id'       => (string) ($sig['record_id'] ?? ''),
                'module'   => (string) ($sig['module'] ?? ''),
                'detector' => self::clip(Redactor::text((string) ($sig['label'] ?? ''))),
                'severity' => (string) ($sig['sev'] ?? ''),
                'finding'  => self::clip(Redactor::text((string) preg_replace('/^🔎\s*/u', '', (string) ($sig['title'] ?? '')))),
                'context'  => self::clip(Redactor::text((string) ($sig['why'] ?? ''))),
                // هويّةُ الملاحظة — لتُعاد مصادقةُ الجواب المحفوظ عليها بعينها (`AskMemory`)
                'key'      => (string) ($sig['key'] ?? ''),
            ];
        }

        // **والقصُّ صادق:** `visibleTo` يقف عند `AuditorSignals::MAX` قبل إسقاطِ المرفوض والترشيحِ
        // بالوحدة — فبلوغُه يعني أنّ ما بعده لم يُقرأ، ولا يُقال «كاملٌ» عمّا لم يُقرأ
        $truncated = count($rows) > self::MAX_ROWS || count($all) >= \App\Support\Ai\Auditor\AuditorSignals::MAX;

        return self::ok('hub_findings', $module, array_slice($rows, 0, self::MAX_ROWS), $truncated);
    }

    /**
     * **أما زالت هذه السجلّاتُ كلُّها في نطاقه، وهذه الحقولُ كلُّها مرئيّةً له — الآن؟**
     *
     * لذاكرةِ المحادثة (`AskMemory`): جوابٌ حُفظ بصلاحيّاتِ أمس لا يُعرَض بصلاحيّاتِ اليوم ما لم
     * تجتز مصادرُه **الحارسَ نفسَه** الذي قرأها — الكتالوجُ ثمّ الاستعلامُ المُنطَّق. فلا قاعدةَ رؤيةٍ ثانية.
     *
     * @param  list<string|int>  $ids
     * @param  list<string>  $fields
     */
    public static function stillVisible(mixed $u, string $module, array $ids, array $fields = []): bool
    {
        $catalog = self::catalog($u);
        if (! isset($catalog[$module])) return false;
        if (array_diff($fields, $catalog[$module]['fields']) !== []) return false;

        $ids = array_values(array_unique(array_map('strval', $ids)));
        if ($ids === []) return true;

        $q = self::scopedQuery($u, $module);

        return $q !== null && $q->whereKey($ids)->count() === count($ids);
    }

    /**
     * **أيُّ هذه السجلّات في نطاقه الآن؟** — الاستعلامُ المُنطَّقُ نفسُه (للعقل الثاني: الحكمُ وقتَ الاستعلام
     * على مرشَّحي البحث الدلاليّ قبل أن يبلغوا النموذج). وحدةٌ خارج كتالوجه ⇒ لا شيء.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function visibleIds(mixed $u, string $module, array $ids): array
    {
        if ($ids === [] || ! isset(self::catalog($u)[$module])) return [];
        $q = self::scopedQuery($u, $module);
        if ($q === null) return [];

        return $q->whereKey(array_values(array_unique(array_map('strval', $ids))))
            ->orderBy('id')->pluck('id')->map(fn ($x) => (string) $x)->all();
    }

    /** أيرى هذا السجلَّ الآن؟ بالاستعلامِ المُنطَّقِ نفسِه وبلا بناءِ الكتالوج: لزرٍّ يُعرض في صفحة السجل */
    public static function sees(mixed $u, string $module, string $id): bool
    {
        return hub_can($u, $module, 'v') && (self::scopedQuery($u, $module)?->whereKey($id)->exists() ?? false);
    }

    /**
     * عناوينُ سجلّاتٍ **يراها** — بحقل العرض إن لم يُحجب عنه، وإلّا وسمُ الوحدة. منقّحةٌ مقصوصة.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public static function titles(mixed $u, string $module, array $ids): array
    {
        $def = (array) hub_mod($module);
        $label = (string) ($def['label'] ?? $module);
        $display = (string) ($def['display'] ?? '');
        $fields = self::catalog($u)[$module]['fields'] ?? [];
        $col = null;
        foreach ((array) ($def['fields'] ?? []) as $f) {
            if (($f['key'] ?? '') === $display && in_array($display, $fields, true)) $col = (string) ($f['col'] ?? $display);
        }
        $out = [];
        $q = self::scopedQuery($u, $module);
        if ($q === null || $ids === []) return $out;
        foreach ($q->whereKey($ids)->orderBy('id')->get() as $row) {
            $t = $col !== null ? trim((string) ($row->{$col} ?? '')) : '';
            $out[(string) $row->id] = self::clip(Redactor::text($t !== '' ? $t : $label));
        }

        return $out;
    }

    /**
     * **ملاحظاتُ المدقّق الحيّةُ لهذا المشاهد الآن** — المفاتيحُ التي كان `hub_findings` سيُسلّمها:
     * `visibleTo` بشروطه الخمسة ناقصاً ما رفضه مديرٌ أو أجّله. لإعادة مصادقة جوابٍ محفوظ (`AskMemory`).
     *
     * @return array<string, true>
     */
    public static function liveFindingKeys(mixed $u): array
    {
        if (! $u instanceof \App\Models\User) return [];
        $all = \App\Support\Ai\Auditor\AuditorSignals::visibleTo($u);
        $keys = array_values(array_filter(array_column($all, 'key')));
        $hide = \App\Support\Ai\Auditor\AuditorSignals::hiddenKeys($keys);
        $out = [];
        foreach ($keys as $k) if (! isset($hide[$k])) $out[$k] = true;

        return $out;
    }

    /**
     * **شكلُ نطاقِ الصفوف لهذا المستخدم الآن** — مدخلاتُ `hub_scope` + `hub_client_scope` كما هي:
     * المشاريعُ المرئيّة (إن كان محدودَ النطاق) والشركاتُ وعدسةُ العميل. `null` = بلا تقييد.
     * لجوابٍ محفوظٍ بلا معرّفاتٍ يُعاد فحصُها (عدٌّ · قائمةٌ فارغة): يُعرَض فقط ما دام النطاقُ يشمل ما كان.
     *
     * @return array{p: ?list<string>, c: ?list<string>, k: ?string}
     */
    public static function scopeShape(mixed $u): array
    {
        $sorted = static function (?array $ids): ?array {
            if ($ids === null) return null;
            $ids = array_values(array_unique(array_map('strval', $ids)));
            sort($ids);

            return $ids;
        };
        $kid = (string) session('hub.client', '');

        return [
            'p' => hub_scoped($u) ? $sorted((array) $u->visibleProjectIds()) : null,
            'c' => $sorted(hub_company_ids($u)),
            'k' => $kid === '' ? null : $kid,
        ];
    }

    /** هل يشمل النطاقُ الآن كلَّ ما شمله حينها؟ (توسيعٌ يُبقي الجواب، وأيُّ تضييقٍ يُخفيه) */
    public static function scopeCovers(array $then, mixed $u): bool
    {
        $now = self::scopeShape($u);
        foreach (['p', 'c'] as $k) {
            $a = $then[$k] ?? null;
            $b = $now[$k];
            if ($b === null) continue;                 // بلا تقييدٍ الآن ⇒ يشمل كلَّ شيء
            if ($a === null) return false;             // كان بلا تقييدٍ وصار مقيَّداً ⇒ ضاق
            if (array_diff((array) $a, $b) !== []) return false;
        }
        $a = $then['k'] ?? null;

        return $now['k'] === null || $now['k'] === $a;  // عدسةُ عميلٍ الآن لم تكن أو غيرُها ⇒ ضاق
    }

    private static function resolveModule(mixed $u, array $args): array
    {
        $module = trim((string) ($args['module'] ?? ''));
        if ($module === '') return ['', [], 'لا وحدةَ مُحدَّدة'];

        $catalog = self::catalog($u);
        if (! isset($catalog[$module])) {
            // الرسالةُ واحدةٌ سواءٌ أكانت الوحدةُ غيرَ موجودةٍ أم غيرَ مسموحة —
            // **فالتفريقُ يرسم للمهاجمِ خريطةَ ما يملكه غيرُه**
            return ['', [], 'وحدةٌ غيرُ متاحةٍ لك'];
        }

        return [$module, (array) hub_mod($module), null];
    }

    /** استعلامٌ **مُنطَّقٌ بالكامل** — ولا استعلامَ يُبنى خارجَ هذا الموضع */
    private static function scopedQuery(mixed $u, string $module)
    {
        $class = self::modelOf($module);
        if ($class === null) return null;

        // والورقةُ السريةُ مهنياً لا يسمع بها نموذج، ولو كان السائلُ يقرؤها
        $rows = $module === Document::MODULE ? DocumentPolicy::outward($class::query(), 'documents') : $class::query();

        // **وعدسةُ الجوال فوق النطاق** (`X-Lynomia-Company`/`X-Lynomia-Client`) كما في البحث: تضييقٌ
        // لا توسيع، ولا أثرَ لها على الويب ولا في الطرفيّة (سماتُ الطلب غائبة)
        return \App\Http\Middleware\MobileContext::apply(
            hub_client_scope(hub_scope($rows, $module, $u), $module), $module);
    }

    /**
     * الشركةُ المختارةُ من مبدّل الويب، تُضيَّق بها القائمةُ والعدُّ كقوائم Hub: من اختار «ألفا» وسأل «كم مشروعاً؟» يقرأ عددَها، لا
     * عددَ شركتيه تحت اسمها. ومن سمّى شركةً في سؤاله تُقرأ هي، فلا يُقال له «صفر» لأن غيرَها مختارة.
     * وهو تضييقُ عرضٍ لا حقّ، فلا يدخل `scopedQuery` التي يُعاد بها فحصُ جوابٍ محفوظ. ووحدةٌ لا يُكتب لصفوفها شركةٌ تُقرأ كما هي.
     */
    private static function picked(mixed $u, string $module, array $args): ?string
    {
        $id = session('hub.company');
        $col = hub_company_col($module);
        if (! is_string($id) || $id === '' || $col === null || $module === 'companies' || hub_company_null_is_unowned($module)) return null;
        $own = hub_company_ids($u);
        if ($own !== null && ! in_array($id, $own, true)) return null;

        $asked = array_column(array_filter((array) ($args['filters'] ?? []), 'is_array'), 'field');
        foreach ((array) (hub_mod($module)['fields'] ?? []) as $f) if (($f['col'] ?? '') === $col && in_array($f['key'] ?? null, $asked, true)) return null;

        return $id;
    }

    /** ويُقال للنموذج عمّن قرأ @return array{only?: string} */
    private static function said(mixed $u, array $args): array
    {
        $id = self::picked($u, trim((string) ($args['module'] ?? '')), $args);

        return $id === null ? [] : ['only' => self::clip((string) (hub_ref_labels('companies', [$id])[$id] ?? ''))];
    }

    /**
     * **ما يجوز أن يبلغ النموذج**: المرئيُّ للمستخدم **ناقصَ كلِّ حقلٍ سرّيّ**.
     *
     * رؤيةُ السرّ على الشاشة تمرّ بعلم الأسرار والتصعيد وأثر الكشف، ولا شيءَ من ذلك يصحّ لنصٍّ
     * يخرج إلى مزوّد. والكاستُ يفكّ التشفيرَ عند القراءة و`Redactor` يعرف أنماطَ المفاتيح لا
     * القيم — فالاستثناءُ هنا، قبل القراءة، ولكلِّ دورٍ حتى المالك (يحرسه `AskSecretFieldsTest`).
     *
     * @return list<array<string, mixed>>
     */
    private static function readableFields(mixed $u, string $module, array $def): array
    {
        $class  = self::modelOf($module);
        $secret = $class !== null && defined($class . '::AUDIT_SECRET') ? (array) constant($class . '::AUDIT_SECRET') : [];

        return array_values(array_filter(hub_visible_fields($u, $module, $def), static fn ($f) => ($f['type'] ?? '') !== 'sec'
            && ! in_array((string) ($f['col'] ?? $f['key'] ?? ''), $secret, true)));
    }

    /** `field => column` للحقولِ **المرئيّةِ لهذا المستخدم** وحدَها — والأسرارُ خارجَها دائماً */
    private static function fieldMap(mixed $u, string $module, array $def): array
    {
        $map = ['id' => 'id'];
        foreach (self::readableFields($u, $module, $def) as $f) {
            $k = (string) ($f['key'] ?? '');
            if ($k === '') continue;
            $map[$k] = (string) ($f['col'] ?? $k);
        }
        // الصفُّ يُقصّ بعد حقولٍ معدودة: عملتُه تُقدَّم كي لا يصل مبلغُه بلا عملة
        if (isset($map['currency']) && array_search('currency', array_keys($map), true) >= AskContext::MAX_FIELDS_PER_ROW) {
            $map = array_slice($map, 0, 3, true) + ['currency' => $map['currency']] + $map;
        }

        return $map;
    }

    /**
     * الترشيحاتُ المُحقَّقةُ شكلاً — والمعنى يُحقَّق عند الاستعمال.
     *
     * **والفاسدُ يُرَدّ بسببِه ولا يُسقَط**: مرشِّحٌ يسقط صامتاً يعيد عدَّ الكلِّ جواباً عن سؤالٍ أضيق.
     *
     * @return array{0: list<array{field:string, op:string, value:string}>, 1: ?string}
     */
    private static function filters(array $args): array
    {
        $in  = $args['filters'] ?? [];
        $out = [];
        if (! is_array($in)) return [[], 'شكلُ تصفيةٍ غيرُ صالح'];
        if (count($in) > self::MAX_FILTERS) return [[], 'مرشِّحاتٌ أكثرُ من ' . self::MAX_FILTERS . ' — ادمج السؤالَ أو قسِّمه'];

        foreach ($in as $f) {
            if (! is_array($f) || ! is_string($f['field'] ?? null) || trim($f['field']) === '') return [[], 'مرشِّحٌ بلا حقل — الشكلُ {field, op, value}'];
            $op = $f['op'] ?? null;
            if (! is_string($op) || ! in_array($op, self::OPS, true)) return [[], 'عاملُ ترشيحٍ غيرُ معروف — المتاح: ' . implode(' · ', self::OPS)];
            $v = $f['value'] ?? null;
            if (! is_scalar($v)) return [[], 'مرشِّحٌ بلا قيمةٍ مفردة على الحقل'];
            if (mb_strlen((string) $v) > self::MAX_FILTER_CHARS) return [[], 'قيمةُ مرشِّحٍ أطولُ من ' . self::MAX_FILTER_CHARS . ' محرفاً'];
            $out[] = ['field' => trim($f['field']), 'op' => $op, 'value' => is_bool($v) ? ($v ? '1' : '0') : (string) $v];
        }

        return [$out, null];
    }

    /** **العاملُ يُترجَم بـ`match` لا بتركيبِ نصّ** — فلا سبيلَ لحقنِ SQL */
    private static function applyFilter($q, string $col, string $op, string $value): void
    {
        match ($op) {
            'eq'       => $q->where($col, '=', $value),
            'ne'       => $q->where($col, '!=', $value),
            'gt'       => $q->where($col, '>', $value),
            'lt'       => $q->where($col, '<', $value),
            'contains' => $q->where($col, 'like', '%' . self::escapeLike($value) . '%'),
        };
    }

    /**
     * **يُهرّب محارفَ النمطِ في `LIKE`** — `%` و`_` و`\`.
     *
     * وبدونه يصير `%` في مُدخلِ النموذجِ **بدلَ أيِّ شيء**: ترشيحٌ يُفترَض أنّه
     * يضيّق يصير يُوسّع. ولا يكسر العزلَ (النطاقُ فوقَه) لكنّه يُغرِق السياقَ
     * بصفوفٍ لا علاقةَ لها بالسؤال.
     */
    private static function escapeLike(string $v): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $v);
    }

    /** يُسقِط الصفوفَ على الحقولِ المرئيّةِ **ويطمس ويقصّ** */
    private static function project($rows, array $fields, int $max = self::MAX_VALUE_CHARS): array
    {
        $out = [];
        foreach ($rows as $row) {
            $r = [];
            foreach ($fields as $key => $col) {
                $v = $row->{$col} ?? null;
                // التاريخُ بتوقيت التطبيق كما تعرضه الشاشة — لا نصُّ JSON مقتبسٌ بتوقيتٍ عالميٍّ يُزيحه يوماً
                if ($v instanceof \DateTimeInterface) {
                    $c = \Illuminate\Support\Carbon::instance($v);
                    $v = $c->format('H:i:s') === '00:00:00' ? $c->toDateString() : $c->toDateTimeString();
                }
                if ($v === null || is_array($v) || is_object($v)) {
                    $v = $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE);
                }
                if ($v === null) continue;
                $raw = Redactor::text((string) $v);
                $r[$key] = self::clip($raw, $max);
                if ($r[$key] !== $raw) self::$clipped[$key] = true;
            }
            $out[] = $r;
        }

        return $out;
    }

    private static function clip(string $v, int $max = self::MAX_VALUE_CHARS): string
    {
        return Str::limit($v, $max, '…');
    }

    /** صنفُ الموديلِ إن وُجد — ووحدةٌ بلا موديلٍ لا أداةَ لها */
    private static function modelOf(string $module): ?string
    {
        $name = (string) (hub_mod($module)['model'] ?? '');
        if ($name === '') return null;
        $class = 'App\\Models\\' . $name;

        return class_exists($class) ? $class : null;
    }

    /**
     * @param  bool  $directory  **أفهرسٌ هذا أم صفوفُ بيانات؟**
     *   الفهرسُ أسماءُ وحداتٍ وعناوينُها — **لا معرّفَ ولا قيمةَ سجلٍّ فيه**،
     *   وهو نفسُه ما تُعلنه مفرداتُ `enum` في وصفِ الأدوات. فقصُّه بحدِّ صفوفِ
     *   **البيانات** يُخفي عن النموذجِ وحداتٍ يملكها صاحبُ الجلسةِ فعلاً.
     */
    private static function ok(string $tool, ?string $module, array $rows,
                               bool $truncated = false, bool $directory = false): array
    {
        return ['ok' => true, 'tool' => $tool, 'module' => $module, 'rows' => $rows,
                'count' => null, 'error' => null, 'truncated' => $truncated,
                'directory' => $directory];
    }

    private static function fail(string $tool, string $why): array
    {
        return ['ok' => false, 'tool' => $tool, 'module' => null, 'rows' => [],
                'count' => null, 'error' => $why, 'truncated' => false,
                'directory' => false];
    }
}
