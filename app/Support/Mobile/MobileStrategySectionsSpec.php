<?php

namespace App\Support\Mobile;

use App\Support\Insights\Strategy\Capital\CapitalDesk;
use App\Support\Insights\Strategy\Capital\CapitalTies;
use App\Support\Insights\Strategy\Entry\EntryBook;
use App\Support\Insights\Strategy\Entry\Facts;
use App\Support\Insights\Strategy\Entry\Partners;
use App\Support\Insights\Strategy\Entry\Questions;
use App\Support\Insights\Strategy\Flow\FlowBook;
use App\Support\Insights\Strategy\Flow\Stages;
use App\Support\Insights\Strategy\Market\PageLook;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Insights\Strategy\Market\RivalAnswers;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Insights\Strategy\Worth\Stage;
use App\Support\Insights\Strategy\Worth\Work;

/**
 * وصفاتُ OpenAPI لمسارات `ops/strategy/*` — تُضمّ عبر `MobileOperationsSpec` (وصفٌ لا تخويل). المالُ والأرقامُ المقيسة نصوصٌ
 * عشرية، وما لا يُعرف `null` بسببه لا صفر، وما حُجب يُقال إنه محجوب. و`said` جملةٌ تُعرض كما هي.
 */
final class MobileStrategySectionsSpec
{
    private const NEEDS = ['down', 'cert', 'domain', 'twice', 'unwatched', 'quiet', 'tm', 'brand_site'];

    private const SITES = ['up', 'down', 'shaky', 'shut', 'unread', 'unwatched', 'hidden'];

    /** @return array<string, mixed> */
    public static function schemas(): array
    {
        [$s, $sN, $b, $i, $iN, $obj, $arr, $enum, $maybe] = self::shapes();
        $money = $obj(['amount' => $s, 'currency' => $s, 'said' => $s]);
        $span = $obj(['seconds' => $i, 'said' => $s]);
        $price = $obj(['id' => $i, 'money' => $money, 'kind' => $enum(PriceBeside::KINDS), 'kind_label' => $s, 'tax_label' => $s, 'seen_on' => $s, 'age' => $i + ['description' => 'بالأيام'], 'starts_on' => $sN, 'ends_on' => $sN, 'url' => $s, 'note' => $sN, 'by' => $s + ['description' => 'من رآه'],
            'not_now' => $sN + ['description' => 'لماذا لا يدخل مقارنةَ اليوم، و`null` = يدخلها'], 'withdrawn' => $sN + ['description' => 'سُحب بهذا السبب']]);
        $offer = ['module' => $sN, 'id' => $sN, 'name' => $sN, 'price' => $maybe($money), 'price_why' => $sN + ['description' => 'لماذا لا سعر'], 'period_label' => $sN];
        $counts = $obj(['known' => $i, 'assumed' => $i, 'unknown' => $i]);
        $fact = $obj(['id' => $i, 'said' => $s, 'kind' => $enum(Questions::KINDS), 'kind_label' => $s, 'source' => $sN, 'url' => $sN, 'seen_on' => $s, 'by' => $s]);
        $found = ['kind' => $s, 'kind_label' => $s, 'said' => $s, 'source' => $s, 'url' => $sN, 'seen_on' => $s];
        $brief = ['id' => $s, 'version' => $i, 'on' => $sN, 'verdict' => $enum(EntryBook::VERDICTS, true), 'verdict_label' => $s, 'decided_on' => $sN, 'moved' => $arr($s) + ['description' => 'أسئلةٌ تغيّر ما نعرفه عنها بعد كتابة الورقة']];
        $paper = $obj($brief + ['offer' => $s, 'asks' => $arr($obj(['key' => $s, 'label' => $s, 'state' => $enum(Questions::ASK_STATES), 'state_label' => $s, 'note' => $sN])), 'stops' => $arr($s) + ['description' => 'متى نتوقف'], 'note' => $sN, 'by' => $s, 'stood' => $counts + ['description' => 'ما كنا نعرفه يومَ كُتبت'],
            'stood_said' => $s, 'decided_by' => $sN, 'decision' => $maybe($obj(['id' => $s, 'name' => $s]))]);
        $market = ['id' => $s, 'company_id' => $s, 'name' => $s, 'country' => $s, 'about' => $sN, 'buyers' => $enum(Questions::BUYERS), 'buyers_label' => $s, 'state' => $enum(['open' => 1, 'aside' => 1]), 'state_why' => $sN, 'state_on' => $sN, 'said' => $s, 'counts' => $counts];
        $change = ['id' => $i, 'version' => $i, 'said' => $s, 'on' => $sN, 'by' => $sN, 'note' => $sN, 'current' => $b];
        $improvement = ['id' => $s, 'company_id' => $s, 'name' => $s, 'stage' => $enum(Stage::NAMES), 'stage_label' => $s, 'said' => $s, 'module' => $enum(Work::KINDS), 'record_id' => $s, 'kind' => $s, 'record' => $sN + ['description' => '`null` = اسمُه محجوب'], 'numbers' => $b + ['description' => '`false` = لا يقرأ هذا الحسابُ المقياس، فكلُّ رقمٍ بعده `null`'],
            'gauge' => $sN, 'days' => $i, 'done_on' => $sN, 'from' => $sN, 'to' => $sN, 'expected' => $sN, 'measured' => $sN, 'attested' => $sN + ['description' => 'المتحقِّق. و`null` = لم يُصدَّق، لا صفر'], 'yours' => $b + ['description' => 'ينتظر تصديقَ هذا الحساب']];
        $took = ['count' => $i + ['description' => 'عددُ ما قيس'], 'median' => $maybe($span) + ['description' => '`null` = ما قيس أقلُّ من ' . FlowBook::FEW], 'mean' => $maybe($span), 'was' => $maybe($span) + ['description' => 'الوسيطُ في مثل المدة قبلها'], 'was_count' => $i];

        return [
            'OpsRivalPrice' => $price,
            'OpsRivalItem' => $obj(['id' => $s, 'name' => $s, 'size' => $sN, 'period' => $enum(PriceBeside::PERIODS), 'period_label' => $s, 'country' => $sN, 'url' => $sN, 'state' => $enum(['shown' => 1, 'gone' => 1]), 'state_on' => $sN, 'rival_id' => $s, 'rival' => $s, 'price' => ['allOf' => [self::ref('OpsRivalPrice')], 'nullable' => true], 'price_hidden' => $b + ['description' => 'السعرُ محجوبٌ عن الدور، لا غائب'],
                'moved' => $maybe($obj(['was' => $money, 'was_on' => $s, 'on' => $s, 'percent' => $sN])), 'ours' => $maybe($obj(['state' => $enum(['linked' => 1, 'gone' => 1, 'hidden' => 1])] + $offer + ['our_qty' => $sN, 'their_qty' => $sN, 'unit' => $sN, 'note' => $sN, 'by' => $sN, 'on' => $sN])),
                'beside' => $maybe($obj(['compared' => $b, 'said' => $s, 'why' => $arr($s) + ['description' => 'لماذا لا يُقارن'], 'notes' => $arr($s), 'theirs' => $maybe($money) + ['description' => 'سعرُهم بعملتنا وكميتنا'], 'percent' => $sN]))]),
            'OpsRivalAhead' => $obj(['ahead' => $maybe($obj(['state' => $enum(['ok' => 1, 'short' => 1, 'steady' => 1, 'moved' => 1, 'old' => 1, 'unsure' => 1]), 'said' => $s, 'basis' => $sN + ['description' => 'الطريقةُ وعددُ الأشهر ومتوسطُ الخطأ'], 'missing' => $i + ['description' => 'كم شهراً ينقص التوقعَ'],
                    'months' => $arr($obj(['month' => $s, 'expected' => $money, 'low' => $money, 'high' => $money]))])) + ['description' => '`null` = السعرُ محجوبٌ أو لم يعد معروضاً. و`months` فارغةٌ ما لم تكن `state` هي `ok`'],
                'answers' => $arr($obj(['id' => $s, 'name' => $s, 'why' => $s, 'beware' => $s, 'success' => $s, 'state' => $enum(RivalAnswers::STATES), 'state_label' => $s, 'by' => $s, 'on' => $sN, 'look_on' => $s, 'due' => $b, 'done_on' => $sN, 'outcome' => $sN, 'price_then' => $money,
                    'came' => $arr($obj(['month' => $s, 'expected' => $money, 'low' => $money, 'high' => $money, 'seen' => $maybe($money) + ['description' => '`null` = لم يسجّل أحدٌ سعرَ ذلك الشهر'], 'within' => $b + ['nullable' => true]]))])) + ['description' => 'الأحدثُ أولاً، ويُكتب في الويب']]),
            'OpsOffer' => $obj(['ours' => $obj($offer), 'among' => $maybe($obj(['count' => $i, 'middle' => $money, 'low' => $money, 'high' => $money])) + ['description' => '`null` = ما يُقارَن أقلُّ من ' . PriceBeside::ENOUGH], 'items' => $arr(self::ref('OpsRivalItem'))]),
            'OpsRival' => $obj(['id' => $s, 'name' => $s, 'status' => $sN, 'market' => $sN, 'undated' => $sN + ['description' => 'سعرٌ في السجل بلا تاريخ: يُعرض ولا يُقارن'], 'items' => $i, 'last_seen_on' => $sN]),
            'OpsWatchedPage' => $obj(['id' => $s, 'name' => $s, 'url' => $s, 'site' => $s, 'words' => $sN + ['description' => 'ما يُراقَب من الصفحة، و`null` = كلُّها'], 'every' => $enum(['day' => 1, 'week' => 1]), 'on' => $b, 'rival_id' => $sN, 'rival' => $sN, 'state' => $enum(PageLook::STATES, true) + ['description' => 'آخرُ محاولة. و`null` = لم تُقرأ بعد'], 'said' => $s,
                'miss' => $b + ['description' => 'تعذّرت قراءتُها: ليس تغيُّراً ولا «كما هي»'], 'read_on' => $sN, 'waiting' => $i, 'prices' => $arr($obj(['id' => $s, 'rival_id' => $s, 'name' => $s, 'price' => $s, 'seen_on' => $s])),
                'news' => $arr($obj(['id' => $i, 'kind' => $enum(['text' => 1, 'back' => 1, 'gone' => 1]), 'said' => $s, 'seen_on' => $s, 'added' => $arr($s) + ['description' => 'نصٌّ من خارج Hub: يُعرض كما هو'], 'was' => $arr($s), 'more' => $i, 'done' => $sN]))]),
            'OpsMarket' => $obj($market + ['paper' => $maybe($obj($brief))]),
            'OpsMarketEntry' => $obj($market + ['parts' => $arr($obj(['key' => $enum(['unknown' => 1, 'assumed' => 1, 'known' => 1]), 'label' => $s, 'questions' => $arr($obj(['key' => $s, 'ask' => $s, 'state' => $enum(Facts::STATES), 'state_label' => $s, 'lines' => $arr($obj(['state' => $s, 'state_label' => $s, 'facts' => $arr($fact)]))]))])) + ['description' => 'بترتيب عرضها: ما لا نعرفه أولاً'],
                'paper' => $maybe($paper), 'older' => $arr($paper), 'rivals' => $arr($obj(['id' => $s, 'name' => $s, 'items' => $arr($obj(['id' => $s, 'name' => $s, 'price' => $sN, 'seen_on' => $sN]))])),
                'official' => $maybe($obj(['country' => $sN, 'why_not' => $sN + ['description' => 'لماذا لا تُقرأ أو لا تُحدَّث الآن'], 'asked' => $b, 'source' => $s, 'rows' => $arr($obj(['key' => $s, 'label' => $s, 'said' => $sN + ['description' => '`null` = لا رقمَ نقوله، والسببُ في `note`'], 'year' => $iN, 'read_on' => $sN, 'published_on' => $sN, 'url' => $s, 'note' => $sN]))])) + ['description' => 'إحصاءٌ رسميٌّ عن البلد كلِّه. `null` = القدرةُ مطفأةٌ للشركة'],
                'gaps' => $arr($obj(['id' => $s, 'offer' => $sN + ['description' => 'ما نستطيعه فيها'], 'stands' => $b + ['description' => '`false` = لم يعد سببُها في السجل'], 'by' => $s] + $found)), 'found_gaps' => $arr($obj($found)) + ['description' => 'وجدها Hub ولم يقل فيها إنسانٌ كلمتَه'],
                'partners' => $arr($obj(['id' => $s, 'name' => $s, 'role' => $enum(Partners::ROLES), 'role_label' => $s, 'source' => $s, 'url' => $sN, 'seen_on' => $s, 'note' => $sN, 'state' => $enum(Partners::STATES), 'state_label' => $s, 'why' => $sN, 'left' => $arr($s) + ['description' => 'ما بقي أن يُثبت'], 'lapsed' => $b + ['description' => 'اتُّفق معه وانتهى بعضُ أوراقه'],
                    'checks' => $arr($obj(['key' => $enum(Partners::CHECKS), 'label' => $s, 'state' => $enum(Partners::ANSWERS + ['past' => 1]), 'said' => $s, 'paper' => $sN, 'until' => $sN]))])),
                'decide' => $obj(['may' => $arr($enum(EntryBook::VERDICTS)), 'why_not' => $sN, 'go_why_not' => $arr($s) + ['description' => 'لماذا لا يُكتب «ندخل» الآن'], 'seen' => $sN + ['description' => 'يُعاد كما هو مع القرار']])]),
            'OpsPresence' => $obj(['companies' => $arr(self::pair()), 'company' => $s, 'stand' => $obj(['of' => $i, 'up' => $i, 'unknown' => $i, 'last' => $sN]), 'needs' => $arr($obj(['kind' => $enum(array_flip(self::NEEDS)), 'id' => $sN, 'module' => $sN, 'said' => $s, 'why' => $s])),
                'sites' => $arr($obj(['id' => $s, 'name' => $s, 'host' => $sN, 'url' => $sN, 'status' => $sN, 'works' => $b + ['description' => 'يُنتظر منه أن يعمل'], 'state' => $enum(array_flip(self::SITES)), 'said' => $s, 'since' => $sN, 'last' => $sN, 'percent' => $sN, 'checks' => $i, 'downs' => $i + ['description' => 'في 90 يوماً'], 'down_last' => $sN,
                    'cert' => $maybe($obj(['to' => $sN, 'near' => $b, 'past' => $b, 'said' => $s, 'typed' => $sN, 'differs' => $b])), 'domain' => $maybe($obj(['id' => $s, 'name' => $sN, 'said' => $s, 'until' => $s, 'near' => $b, 'past' => $b])), 'audit' => $sN])),
                'accounts' => $arr($obj(['id' => $s, 'name' => $s, 'url' => $sN, 'status' => $sN, 'followers' => $maybe($obj(['n' => $i, 'on' => $sN, 'exact' => $b, 'was' => $iN, 'was_on' => $sN])), 'said' => $sN, 'post_on' => $sN, 'post_said' => $sN, 'quiet' => $b])) + ['nullable' => true, 'description' => '`null` = لا يقرأ هذه الوحدة، لا قائمةٌ خالية'],
                'brands' => $arr($obj(['id' => $s, 'name' => $s, 'status' => $sN, 'host' => $sN, 'tm' => $sN, 'tm_near' => $b, 'tm_past' => $b])) + ['nullable' => true], 'twice' => $arr($obj(['host' => $s, 'rows' => $arr($obj(['id' => $s, 'name' => $s, 'url' => $s, 'here' => $b, 'said' => $s]))])), 'ownerless' => $arr($obj(['id' => $s, 'name' => $s, 'host' => $sN])) + ['description' => 'مواقعُ لا شركةَ لها'], 'ownerless_more' => $i + ['description' => 'ما بقي منها ولم يُعرض']]),
            'OpsImprovement' => $obj($improvement),
            'OpsImprovementRecord' => $obj($improvement + ['base' => $maybe($obj(['said' => $s, 'from' => $sN, 'to' => $s])) + ['description' => 'خطُّ الأساس، كُتب قبل التنفيذ'], 'by' => $sN, 'on' => $sN,
                'values' => $obj(['expected' => $arr($obj($change)), 'measured' => $arr($obj($change + ['before' => $s, 'after' => $s, 'from' => $s, 'to' => $s, 'was_from' => $sN, 'was_to' => $s, 'notes' => $arr($s), 'moved_to' => $sN, 'moved_on' => $sN])),
                    'attested' => $arr($obj($change + ['beside' => $sN, 'cost' => $sN + ['description' => '`null` = غيرُ معلومة، لا صفر'], 'outcome' => $enum(['won' => 1, 'lost' => 1, 'nothing' => 1]), 'net' => $sN]))]) + ['description' => 'نسخُ كلِّ قولٍ، الأحدثُ أولاً. ثلاثةٌ لا تُجمع'],
                'blocked' => $sN + ['description' => 'لماذا لم يُقَس'], 'near' => $arr($obj(['name' => $sN, 'id' => $sN, 'from' => $s, 'to' => $s])) + ['description' => 'تحسيناتٌ بالمقياس نفسِه في أيامٍ مشتركة'], 'meanwhile' => $arr($obj(['name' => $s, 'on' => $s])) + ['description' => 'تغييراتٌ نُفِّذت في أيامه'], 'meanwhile_more' => $i + ['description' => 'ما بقي منها ولم يُعرض'],
                'attest' => $obj(['may' => $b, 'why_not' => $sN, 'most' => $sN + ['description' => 'أكثرُ ما يُصدَّق'], 'unit' => $sN, 'seen' => $sN + ['description' => 'يُعاد كما هو مع التصديق']])]),
            'OpsProcess' => $obj(['module' => $enum(Stages::ALL), 'name' => $s, 'standing' => $i, 'late' => $i, 'now' => $s, 'where' => $sN + ['description' => 'أين يمرُّ أكثرُ الوقت'], 'passed' => $i, 'back' => $i, 'whole' => $obj($took),
                'stages' => $arr($obj(['name' => $s, 'others' => $b + ['description' => 'ننتظر فيها غيرَنا'], 'standing' => $i, 'share' => $iN + ['description' => 'نصيبُها من الوقت بالمئة'], 'limit' => $iN + ['description' => 'المهلةُ بالأيام'], 'late' => $i, 'kept' => $iN, 'said' => $s, 'oldest' => $maybe($span)] + $took)),
                'oldest' => $arr($obj(['id' => $s, 'title' => $sN, 'stage' => $s, 'late' => $b, 'age' => $span])), 'unmeasured' => $arr($s) + ['description' => 'ما نقصه وقتٌ أو شركة، ولماذا']]),
        ];
    }

    /** @return array<string, mixed> */
    public static function opMeta(): array
    {
        [$s, $sN, $b, $i, $iN, $obj, $arr, $enum] = self::shapes();
        $company = ['name' => 'company', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'معرّفُ الشركة، والأولى إن لم يُرسل'];
        $days = ['name' => 'days', 'in' => 'query', 'schema' => ['type' => 'integer', 'enum' => array_keys(FlowBook::DAYS)], 'description' => 'المدةُ التي يُقاس ما خرج فيها، و90 إن لم تُرسل'];
        $op = fn (string $sum, array $ok, array $err = ['403', '404'], array $more = []) => ['tag' => 'operations', 'summary' => $sum, 'errors' => $err, 'ok' => ['type' => 'object', 'properties' => ['data' => $ok, 'request_id' => $sN]]] + $more;
        $list = fn (string $sum, array $ok, array $params = []) => $op($sum, $obj(['companies' => $arr(self::pair()), 'company' => $s] + $ok), ['403', '404'], ['params' => [$company, ...$params]]);
        $writes = fn (array $body, array $must, bool $new = true) => ['created' => $new, 'bodyRequired' => true, 'params' => ['Idempotency-Key'], 'body' => $obj($body) + ['required' => $must]];
        $item = self::ref('OpsRivalItem');
        $whole = ['allOf' => [$item, $obj(['history' => $arr(self::ref('OpsRivalPrice')) + ['description' => 'الأحدثُ أولاً، وفيه ما سُحب بسببه']])]];
        $ahead = ['allOf' => [$whole, self::ref('OpsRivalAhead')]];
        $page = self::ref('OpsWatchedPage');
        $process = self::ref('OpsProcess');
        $window = ['days' => $i, 'periods' => $arr(self::pair())];

        return [
            'mobile.ops.strategy.market' => $list('أسعارُ المنافسين بجانب أسعارنا: كلُّ سعرٍ بيومه ورابطه ومن رآه، وما لا يُقارن بسببه',
                ['sentence' => $s, 'prices_hidden' => $b, 'price_days' => $i + ['description' => 'عمرُ السعر عندنا بالأيام'], 'gaps' => $obj(['loose' => $i, 'old' => $i, 'none' => $i, 'again' => $i]), 'offers' => $arr(self::ref('OpsOffer')), 'loose' => $arr($item) + ['description' => 'لم يُربط بما نبيعه'], 'more' => $i, 'rivals' => $arr(self::ref('OpsRival')), 'may_price' => $b]),
            'mobile.ops.strategy.rival' => $list('منافسٌ بأصنافه وتاريخ أسعارها وصفحاته المراقَبة', ['id' => $s, 'name' => $s, 'status' => $sN, 'market' => $sN, 'undated' => $sN, 'prices_hidden' => $b, 'items' => $arr($ahead), 'more' => $i, 'pages' => $arr($page), 'may_price' => $b]),
            'mobile.ops.strategy.price' => $op('سعرٌ رآه من يسجّله، بيومه ورابطه (Idempotency). السابقُ يبقى في تاريخه', $obj(['price_id' => $i, 'item' => $whole]), ['403', '404', '422'],
                $writes(['amount' => $s + ['description' => 'نصٌّ عشريّ'], 'currency' => ['type' => 'string', 'enum' => RivalDesk::CURRENCIES], 'seen_on' => $s, 'price_url' => $s, 'kind' => $enum(PriceBeside::KINDS), 'tax' => $enum(PriceBeside::TAXES), 'starts_on' => $sN, 'ends_on' => $sN, 'note' => $sN], ['amount', 'currency', 'seen_on', 'price_url'])),
            'mobile.ops.strategy.pages' => $list('صفحاتٌ يكتب عناوينَها إنسانٌ وتُقرأ في موعدها: ما تغيّر، وما تعذّرت قراءتُه', ['text_hidden' => $b + ['description' => 'ما تغيّر نصّاً محجوبٌ عمّن لا يقرأ الأسعار'], 'items' => $arr($page), 'may_read' => $b]),
            'mobile.ops.strategy.page_read' => $op('قُرئ ما تغيّر حتى هذا الخبر (Idempotency). وما جاء بعده يبقى منتظراً', $page, ['403', '404', '422'], $writes(['change' => $i + ['description' => '`news[].id` لأحدث ما رآه']], ['change'], false)),
            'mobile.ops.strategy.capital' => $op('أين نضع المال: خياراتُ شركاته مرتّبةً بكم سنةً يعود ما وُضع، وصلاتُها، وشركاتُ كلِّ مجموعةٍ من آخر قوائم اعتُمدت. ومن لا يرى شركةً لا يُذكر له أثرُها',
                $obj(['money_hidden' => $b, 'currency' => $s, 'currency_label' => $s, 'total' => $sN + ['description' => '`null` = لا يُجمع، وأسبابُه في `missing`'], 'missing' => $arr($s), 'left' => $sN + ['description' => 'ما يبقى من `available`'],
                    'options' => $arr($obj(['id' => $s, 'company' => $s, 'act' => $enum(CapitalDesk::ACTS), 'act_label' => $s, 'title' => $s, 'what' => $sN, 'basis' => $enum(CapitalDesk::BASES), 'basis_label' => $s, 'source' => $s, 'need' => $sN, 'yearly_return' => $sN + ['description' => '`null` = لا يُعرف'], 'currency' => $s,
                        'rank' => $iN, 'years' => $sN, 'need_shown' => $sN + ['description' => 'بعملة العرض'], 'why' => $sN + ['description' => 'لماذا لا رتبة'], 'fits' => $b + ['nullable' => true], 'ties' => $arr($obj(['kind' => $enum(CapitalTies::KINDS), 'said' => $s, 'note' => $sN]))])),
                    'groups' => $arr($obj(['name' => $s, 'run' => $s, 'from' => $s, 'to' => $s, 'currency' => $s, 'changed' => $arr($s) + ['description' => 'ما تبدّل تحت القوائم منذ أُعدّت'], 'rows' => $arr($obj(['name' => $s, 'whole' => $b + ['description' => 'المجموعةُ بعد استبعاد ما بينها'], 'income' => $s, 'profit' => $s, 'assets' => $s, 'equity' => $s, 'margin' => $sN, 'grew' => $sN,
                        'options' => $obj(['count' => $i, 'need' => $sN, 'why' => $sN, 'of_equity' => $sN]) + ['nullable' => true, 'description' => 'ما تطلبه خياراتُها المطروحة. و`null` = المبالغُ محجوبة']]))]))]), ['403', '404', '422'],
                ['params' => [['name' => 'available', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'المتاحُ لها كلِّها، نصٌّ عشريّ'], ['name' => 'currency', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'عملةُ العرض']]]),
            'mobile.ops.strategy.markets' => $list('الأسواقُ التي ندرسها: كم لا نعرف منها، وأين وقفت ورقتُها', ['items' => $arr(self::ref('OpsMarket')), 'more' => $i, 'places' => $arr($obj(['country' => $s, 'name' => $s, 'again' => $sN + ['description' => 'رُدّ من قبل وظهر سببٌ من نوعٍ آخر'], 'reasons' => $arr($obj(['kind' => $enum(['customers' => 1, 'rivals' => 1, 'pages' => 1]), 'label' => $s, 'said' => $s, 'source' => $s, 'url' => $sN, 'on' => $s]))])) + ['description' => 'بلادٌ قد تُدرس، كلُّ سببٍ بمصدره ويومه. ليست توصية']]),
            'mobile.ops.strategy.entry' => $op('سوقٌ وورقةُ دخوله: ما لا نعرفه أولاً، ثم المفترضُ موسوماً، ثم ما نعرفه بمصدره ويومه', self::ref('OpsMarketEntry')),
            'mobile.ops.strategy.decide' => $op('قرارٌ في آخر نسخةٍ من الورقة (Idempotency). و`go` يطلب تأكيدَ الهوية بالغرض `action:competitors:enter_market`، ولا يكتبه من كتب الورقة', self::ref('OpsMarketEntry'), ['403', '404', '422', '428'],
                $writes(['verdict' => $enum(EntryBook::VERDICTS), 'why' => $s, 'due' => $sN, 'seen' => $s + ['description' => '`decide.seen` كما وصل']], ['verdict', 'why', 'seen'])),
            'mobile.ops.strategy.presence' => $op('المواقعُ وما يُجيب منها، والشهاداتُ والنطاقات، والحساباتُ والعلامات، وما له أكثرُ من سجلّ', self::ref('OpsPresence'), ['403', '404'], ['params' => [$company]]),
            'mobile.ops.strategy.value' => $list('التحسيناتُ بحالها: ما ينتظر تصديقاً أولاً. المتوقَّعُ والمتحقِّقُ لا يُجمعان', ['groups' => $arr($obj(['stage' => $enum(Stage::NAMES), 'label' => $s, 'count' => $i, 'items' => $arr(self::ref('OpsImprovement'))])), 'more' => $i]),
            'mobile.ops.strategy.improvement' => $op('تحسينٌ بخطِّ أساسه وما قيس وما صُدِّق، وما حدث في أيامه غيرُه', self::ref('OpsImprovementRecord')),
            'mobile.ops.strategy.attest' => $op('تصديقُ قيمةٍ قيست ممّن لم يعمل فيها (Idempotency)، بعد تأكيد الهوية بالغرض `action:okrs:attest_value`', self::ref('OpsImprovementRecord'), ['403', '404', '422', '428'],
                $writes(['amount' => $s + ['description' => 'نصٌّ عشريّ، ولا يجاوز `attest.most`'], 'beside' => $s + ['description' => 'ما الذي قد يكون سببَه غيرُ هذا التحسين'], 'cost' => $sN, 'cost_currency' => ['type' => 'string', 'nullable' => true, 'enum' => [...RivalDesk::CURRENCIES, null]], 'note' => $sN, 'seen' => $s + ['description' => '`attest.seen` كما وصل']], ['amount', 'beside', 'seen'])),
            'mobile.ops.strategy.processes' => $list('أين يقف العملُ وكم يبقى في كلِّ مرحلة، من أوقات السجلات نفسِها. بلا أسماءِ أشخاص', $window + ['reads' => $b + ['description' => '`false` = لا يقرأ هذا الحسابُ أيّاً من سجلات العمليات'], 'items' => $arr($process)], [$days]),
            'mobile.ops.strategy.process' => $op('عمليةٌ واحدةٌ بمراحلها وأقدمِ ما يقف فيها', ['allOf' => [$obj(['companies' => $arr(self::pair()), 'company' => $s] + $window), $process]], ['403', '404'], ['params' => [$company, $days]]),
        ];
    }

    /** @return array<string, string> */
    private static function ref(string $name): array
    {
        return ['$ref' => '#/components/schemas/' . $name];
    }

    /** @return array<string, mixed> */
    private static function pair(): array
    {
        return ['type' => 'object', 'properties' => ['key' => ['type' => 'string'], 'label' => ['type' => 'string']]];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: \Closure, 6: \Closure, 7: \Closure, 8: \Closure} */
    private static function shapes(): array
    {
        return [['type' => 'string'], ['type' => 'string', 'nullable' => true], ['type' => 'boolean'], ['type' => 'integer'], ['type' => 'integer', 'nullable' => true], fn (array $p) => ['type' => 'object', 'properties' => $p], fn (array $x) => ['type' => 'array', 'items' => $x],
            fn (array $of, bool $none = false) => ['type' => 'string'] + ($none ? ['nullable' => true, 'enum' => [...array_map('strval', array_keys($of)), null]] : ['enum' => array_map('strval', array_keys($of))]), fn (array $x) => $x + ['nullable' => true]];
    }
}
