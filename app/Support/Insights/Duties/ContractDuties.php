<?php

namespace App\Support\Insights\Duties;

use App\Models\AiProposal;
use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Assist\DraftAssistant;
use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Privacy\Classification;
use App\Support\Ai\Proposals\ActionProposal;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ai\Routing\AiPurposes;
use App\Support\Ai\Sources\DocumentText;
use App\Support\Documents\DocumentPolicy;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * **مسودةُ التزاماتٍ من عقدٍ مرفوع.** النموذجُ يقتبس والخادمُ يتحقّق: بندٌ لا يوجد مقطعُه حرفيّاً في نصّ الملفّ يُسقط، وتاريخٌ
 * ليس مكتوباً تاريخاً في المقطع يُمحى، وكذلك تكرارٌ لم يقله. وما يُقرأ تاريخين (`05/03/2027`) يُقال، ويكتبه إنسان
 * (`unsure`). والمسودةُ اقتراحٌ واحدٌ للعقد في الطابور القائم، ولا يُنشأ منها سجلٌّ حتى يختار إنسانٌ بنودَه.
 */
class ContractDuties implements ActionProposal
{
    public const KIND = 'contract_duties';

    /** ما يُقرأ من الملفّ في نداءٍ واحد */
    private const CHARS = 16000;

    private const MAX_ITEMS = 12;

    private const SYSTEM = 'أنت تقرأ نصَّ عقدٍ وتستخرج منه ما يجب على الشركة فعلُه أو دفعُه أو تقديمُه. لا تُفسّر القانون ولا تُبدِ رأياً ولا تُضف التزاماً ليس في النصّ. '
        . 'أعِد {"items":[{"title":"","quote":"","due":null,"every_months":null}]}. title جملةٌ قصيرةٌ بالعربية. quote مقطعٌ منسوخٌ حرفيّاً من النصّ يُثبت الالتزام، من عشرين حرفاً إلى أربعمئة. '
        . 'due بصيغة YYYY-MM-DD فقط إن كان اليومُ والشهرُ والسنةُ مكتوبةً في المقطع نفسِه، وإلا null. every_months رقمٌ فقط إن قال المقطعُ إنّه يتكرّر، وإلا null. إن لم تجد شيئاً فأعِد قائمةً فارغة.';

    /** بلا تشكيلٍ ولا همزات (`plainly`) */
    private const MONTHS = [1 => 'يناير|كانون الثاني|january|jan', 2 => 'فبراير|شباط|february|feb', 3 => 'مارس|اذار|march|mar', 4 => 'ابريل|نيسان|april|apr', 5 => 'مايو|ايار|may', 6 => 'يونيو|يونيه|حزيران|june|jun',
        7 => 'يوليو|يوليه|تموز|july|jul', 8 => 'اغسطس|اب|august|aug', 9 => 'سبتمبر|ايلول|september|sept|sep', 10 => 'اكتوبر|تشرين الاول|october|oct', 11 => 'نوفمبر|تشرين الثاني|november|nov', 12 => 'ديسمبر|كانون الاول|december|dec'];

    /** يملك أن يطلب المسودة: يرى العقدَ، ويضيف التزاماتٍ، والمساعدُ متاحٌ له */
    public static function may(?User $u, Contract $c): bool
    {
        return $u !== null && self::allowed($u, $c) && DraftAssistant::ready($u);
    }

    private static function allowed(User $u, Contract $c): bool
    {
        return ! hub_is_client($u) && filled($c->company_id) && CompanyFeatures::on(DutyBook::FEATURE, (string) $c->company_id) && hub_can($u, 'contracts', 'v')
            && hub_can($u, 'obligations', 'a') && ! hub_needs_approval($u, 'obligations', 'a') && hub_scope(Contract::query(), 'contracts', $u)->whereKey($c->getKey())->exists();
    }

    /** ملفّاتُ العقد التي يراها ويُقرأ نصُّها @return \Illuminate\Support\Collection<int, Attachment> */
    public static function files(User $u, Contract $c)
    {
        return DocumentPolicy::filterListable($u, DocumentPolicy::outward(Attachment::query(), 'attachments')->where('module', 'contracts')->where('record_id', $c->getKey())
            ->where(fn ($w) => $w->whereNull('av_status')->orWhere('av_status', '!=', 'infected'))->orderByDesc('created_at')->orderBy('id')->limit(30)->get())
            ->filter(fn (Attachment $a) => in_array(strtolower(pathinfo((string) $a->original_name, PATHINFO_EXTENSION)), ['pdf', 'docx', 'txt', 'md'], true))->values();
    }

    /** @return array{ok: bool, message: string} */
    public static function draft(User $u, Contract $c, string $attachmentId): array
    {
        abort_unless(self::may($u, $c), 403);
        $a = self::files($u, $c)->firstWhere('id', $attachmentId) ?? abort(404);
        $text = DocumentText::extract($a);
        if ($text['status'] !== 'ok' || trim($text['text']) === '') return ['ok' => false, 'message' => $text['status'] === 'scanned' ? 'الملفُّ صورٌ ممسوحةٌ بلا نصٍّ يُقرأ.' : 'تعذّرت قراءةُ نصّ هذا الملفّ.'];

        $profile = DraftAssistant::profile();
        $auth = $profile === null ? ['ok' => false, 'code' => AskFailures::MODEL_UNAVAILABLE] : GovernedCompletion::authorize($u, $profile, AiPurposes::ASSIST, 'duties:' . Str::uuid());
        if (! $auth['ok'] || $profile === null) return ['ok' => false, 'message' => AskFailures::message((string) $auth['code'])];
        $gc = GovernedCompletion::open($profile, $auth['gov'], ['feature' => AiPurposes::ASSIST, 'max_calls' => 1, 'max_output' => 2000, 'in_tokens' => 7000])->forCompany((string) $c->company_id);
        $res = FollowUp::call($gc->carrying(Classification::CONFIDENTIAL), self::SYSTEM, ['contract' => FollowUp::clip($text['text'], self::CHARS)]);
        if (! $res['ok']) return ['ok' => false, 'message' => AskFailures::message($res['code'])];

        $items = self::proven((array) ($res['json']['items'] ?? []), $text['text']);
        $cut = mb_strlen($text['text']) > self::CHARS ? ' قُرئ أوّلُ الملفّ لا كلُّه لطوله.' : '';
        if ($items === []) return ['ok' => false, 'message' => 'لم يُستخرج بندٌ له مقطعٌ في الملفّ يُستشهد به.' . $cut];
        $draft = ['attachment' => (string) $a->id, 'checksum' => (string) $a->checksum, 'items' => $items];
        $r = ProposalService::proposeAction(self::KIND, (string) $c->getKey(), sha1((string) json_encode($draft, JSON_UNESCAPED_UNICODE)), $draft, 'بنودٌ بمقاطعها من ملفّ العقد', 'contract-duties');

        return ['ok' => $r['ok'], 'message' => $r['ok'] ? 'مسودةٌ فيها ' . \App\Support\Platform\Counted::of(count($items), 'duty') . ' تنتظر اختيارَك.' . $cut : (string) ($r['why'] ?? '')];
    }

    /**
     * ما ثبت مقطعُه وحدَه. البصمةُ والتاريخُ من الخادم لا من النموذج.
     *
     * @param  array<int|string, mixed>  $items
     * @return list<array{title: string, quote: string, due: ?string, unsure: ?string, every_months: ?int}>
     */
    public static function proven(array $items, string $text): array
    {
        $out = [];
        foreach (array_slice($items, 0, 40) as $i) {
            if (! is_array($i) || ! is_string($i['quote'] ?? null) || ! is_string($i['title'] ?? null)) continue;
            $quote = trim((string) preg_replace('/\s+/u', ' ', $i['quote']));
            $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $i['title'])), 0, 200);
            if ($title === '' || mb_strlen($quote) < 20 || mb_strlen($quote) > 600 || ! FollowUp::quoted($quote, $text) || isset($out[sha1($quote)])) continue;
            $every = is_numeric($i['every_months'] ?? null) ? (int) $i['every_months'] : 0;
            [$due, $unsure] = self::written($i['due'] ?? null, $quote);
            $out[sha1($quote)] = ['title' => $title, 'quote' => $quote, 'due' => $due, 'unsure' => $unsure, 'every_months' => $every >= 1 && $every <= 120 && self::repeats($quote, $every) ? $every : null];
            if (count($out) === self::MAX_ITEMS) break;
        }

        return array_values($out);
    }

    /**
     * التاريخُ إن كان مكتوباً تاريخاً في المقطع: يومٌ يليه شهرُه وسنتُه. لا أرقامٌ متفرّقة ولا شهرٌ داخل كلمة.
     * والمكتوبُ بأرقامه يُقرأ يوماً فشهراً؛ فإن صحّ مقلوبُه أيضاً قيل ذلك وتُرك لإنسان.
     *
     * @return array{0: ?string, 1: ?string} التاريخ، وما فيه من لَبس
     */
    public static function written(mixed $due, string $quote): array
    {
        if (! is_string($due) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $due, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return [null, null];
        foreach (self::dates($quote) as [$day, $unsure]) if ($day === $due) return [$due, $unsure];

        return [null, null];
    }

    /**
     * كلُّ يومٍ كُتب كاملاً في النصّ، بترتيب صيغه، وما فيه من لَبس. والهجريُّ لا يُحوَّل.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public static function dates(string $quote): array
    {
        $q = self::plainly($quote);
        $found = [];
        foreach (self::MONTHS as $n => $names) {
            // ١٥ مايو ٢٠٢٧ · ١٥ من شهر مايو/أيار سنة ٢٠٢٧ · May 15, 2027
            $one = '(?:' . $names . ')(?![\p{L}\p{N}])(?:\s*[\/(]\s*(?:' . $names . ')\s*\)?)?';
            preg_match_all('/(?<![\p{L}\p{N}.\/-])(\d{1,2})(?:st|nd|rd|th)?\s+(?:من\s+|of\s+)?(?:شهر\s+)?' . $one . '\s*[,،.]?\s*(?:من\s+)?(?:ل?سنه\s+|ل?عام\s+)?(\d{4})(?!\d)/u', $q, $x, PREG_SET_ORDER);
            foreach ($x as $f) $found[] = [(int) $f[2], $n, (int) $f[1], null];
            preg_match_all('/(?<![\p{L}\p{N}])' . $one . '\s+(\d{1,2})(?:st|nd|rd|th)?\s*[,،]\s*(\d{4})(?!\d)/u', $q, $x, PREG_SET_ORDER);
            foreach ($x as $f) $found[] = [(int) $f[2], $n, (int) $f[1], null];
        }
        preg_match_all('~(?<![\d./-])(\d{4})([/.-])(\d{1,2})\2(\d{1,2})(?![\d/-])~', $q, $x, PREG_SET_ORDER);
        foreach ($x as $f) $found[] = [(int) $f[1], (int) $f[3], (int) $f[4], null];
        preg_match_all('~(?<![\d./-])(\d{1,2})([/.-])(\d{1,2})\2(\d{4})(?![\d/-])~', $q, $x, PREG_SET_ORDER);
        foreach ($x as $f) {
            [$d, $mo, $y] = [(int) $f[1], (int) $f[3], (int) $f[4]];
            if ($mo > 12) $found[] = [$y, $d, $mo, null];
            else $found[] = [$y, $mo, $d, $d <= 12 && $d !== $mo ? "«{$f[0]}» يُقرأ تاريخين: {$d}/{$mo} أو {$mo}/{$d}. اكتب الصحيح" : null];
        }

        return array_map(fn (array $f) => [sprintf('%04d-%02d-%02d', $f[0], $f[1], $f[2]), $f[3]], $found);
    }

    /** أقال المقطعُ إنّه يتكرّر كلَّ هذه الأشهر؟ */
    private static function repeats(string $quote, int $months): bool
    {
        $q = self::plainly($quote);
        $few = [2 => 'شهرين', 3 => 'ثلاثه', 4 => 'اربعه', 5 => 'خمسه', 6 => 'سته', 7 => 'سبعه', 8 => 'ثمانيه', 9 => 'تسعه', 10 => 'عشره'];
        $word = fn (string $w) => '(?<!\p{L})(?:و|ب|ل|ف)?(?:ال|لل)?(?:' . $w . ')(?:ا|ه)?(?!\p{L})';
        $says = array_filter([
            $months === 1 ? $word('شهري') . '|كل\s+(?:راس\s+)?شهر(?!\p{L})|monthly|every month|each month' : null,
            $months === 2 ? 'كل\s+شهرين|every two months' : null,
            $months === 3 ? $word('ربع\s*سنوي|فصلي|ربعي') . '|ربع\s+سنويه?|كل\s+ربع|quarterly|every quarter' : null,
            $months === 6 ? 'نصف\s*سنوي|كل\s+نصف\s+سنه|semi-?\s?annual|every six months|half-?yearly' : null,
            $months === 12 ? '(?<!نصف )(?<!نصف)(?<!ربع )(?<!ربع)' . $word('سنوي') . '|كل\s+(?:سنه|عام)(?!\p{L})|(?<!semi-)(?<!semi )(?<!semi)annual|(?<!half-)(?<!half )yearly|every year|each year' : null,
            $months === 24 ? 'كل\s+(?:سنتين|عامين)|every two years' : null,
            isset($few[$months]) && $months > 2 ? 'كل\s+' . $few[$months] . '\s+(?:اشهر|شهور)' : null,
            '(?:كل|every)\s+' . $months . '\s+(?:اشهر|شهرا|شهر|شهور|months?)(?!\p{L})',
            $months % 12 === 0 && $months > 12 ? '(?:كل|every)\s+' . intdiv($months, 12) . '\s+(?:سنوات|سنه|اعوام|years?)|كل\s+' . ($few[intdiv($months, 12)] ?? '~') . '\s+(?:سنوات|اعوام)' : null,
        ]);

        return preg_match('/' . implode('|', $says) . '/u', $q) === 1;
    }

    /** للمطابقة لا للعرض: أرقامٌ لاتينيّة، وبلا تشكيلٍ ولا فروقِ همزةٍ وتاء */
    private static function plainly(string $s): string
    {
        $s = mb_strtolower(strtr($s, array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], array_map('strval', range(0, 9))) + ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']));

        return trim((string) preg_replace(['/[\p{Mn}\x{0640}]+/u', '/\s+/u'], ['', ' '], $s));
    }

    public static function openFor(User $u, Contract $c): ?AiProposal
    {
        return ProposalService::openFor($u, 'contracts', (string) $c->getKey())->first(fn (AiProposal $p) => $p->kind === self::KIND);
    }

    /** @return array{attachment: string, checksum: string, items: list<array{title: string, quote: string, due: ?string, unsure?: ?string, every_months: ?int}>} */
    public static function stored(AiProposal $p): array
    {
        $d = (array) json_decode((string) $p->proposed_value, true);

        return ['attachment' => (string) ($d['attachment'] ?? ''), 'checksum' => (string) ($d['checksum'] ?? ''), 'items' => array_values((array) ($d['items'] ?? []))];
    }

    // ── عقدُ الاقتراح ──

    public function canAct(User $u, AiProposal $p): bool
    {
        $c = Contract::query()->find($p->record_id);

        // المقاطعُ من نصّ الملفّ: من لا يراه لا يقرؤها. وما صار سرياً مهنياً بعد استخراجه لا يُعرض اقتراحاً لأحد
        return $c !== null && self::allowed($u, $c) && ($a = Attachment::query()->find(self::stored($p)['attachment'])) !== null && DocumentPolicy::mayLeave($a) && DocumentPolicy::listable($u, $a);
    }

    public function summary(AiProposal $p): string
    {
        return 'إضافةُ ما تختاره من ' . \App\Support\Platform\Counted::of(count(self::stored($p)['items']), 'duty') . ' إلى التزامات العقد';
    }

    public function url(AiProposal $p): ?string
    {
        return route('m.show', ['contracts', $p->record_id]);
    }

    public function stale(AiProposal $p): ?string
    {
        $s = self::stored($p);
        $a = Attachment::query()->find($s['attachment']);

        return $a === null ? 'حُذف الملفُّ الذي استُخرجت منه' : ((string) $a->checksum !== $s['checksum'] ? 'تغيّر الملفُّ بعد الاستخراج' : null);
    }

    public function apply(User $u, AiProposal $p, array $input): array
    {
        $c = Contract::query()->findOrFail($p->record_id);
        $made = [];
        $picked = array_unique(array_map('strval', array_filter((array) ($input['items'] ?? []), 'is_scalar')));
        foreach (self::stored($p)['items'] as $i => $item) {
            if (! in_array((string) $i, $picked, true)) continue;
            $title = trim((string) ($input['title'][$i] ?? '')) ?: $item['title'];
            $due = array_key_exists($i, (array) ($input['due'] ?? [])) ? trim((string) $input['due'][$i]) : (($item['unsure'] ?? null) === null ? (string) $item['due'] : '');
            if ($due !== '' && ! CarbonImmutable::hasFormat($due, 'Y-m-d')) throw ValidationException::withMessages(['due' => 'اكتب الموعدَ تاريخاً صحيحاً.']);
            if (DB::table('contract_obligations')->where('contract_id', $c->id)->where('source', $item['quote'])->whereNull('deleted_at')->exists()) continue;
            $made[] = ContractObligation::create(['title' => mb_substr($title, 0, 200), 'contract_id' => $c->id, 'company_id' => $c->company_id, 'project_id' => $c->project_id, 'due' => $due === '' ? null : $due,
                'every_months' => $item['every_months'], 'source' => $item['quote'], 'status' => 'قائم'])->id;
        }

        return $made === [] ? ['ok' => false, 'why' => 'اختر بنداً واحداً على الأقلّ لم يُضف من قبل'] : ['ok' => true, 'value' => implode(',', $made)];
    }
}
