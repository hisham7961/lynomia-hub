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
 * ليس مكتوباً في المقطع يُمحى. والمسودةُ اقتراحٌ واحدٌ للعقد في الطابور القائم، ولا يُنشأ منها سجلٌّ حتى يختار إنسانٌ بنودَه.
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

    private const MONTHS = [1 => 'يناير|كانون الثاني|january', 2 => 'فبراير|شباط|february', 3 => 'مارس|آذار|march', 4 => 'أبريل|ابريل|إبريل|نيسان|april', 5 => 'مايو|أيار|may', 6 => 'يونيو|يونيه|حزيران|june',
        7 => 'يوليو|يوليه|تموز|july', 8 => 'أغسطس|اغسطس|آب|august', 9 => 'سبتمبر|أيلول|september', 10 => 'أكتوبر|اكتوبر|تشرين الأول|october', 11 => 'نوفمبر|تشرين الثاني|november', 12 => 'ديسمبر|كانون الأول|december'];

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
        return DocumentPolicy::filterListable($u, Attachment::query()->where('module', 'contracts')->where('record_id', $c->getKey())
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
        $res = FollowUp::call($gc, self::SYSTEM, ['contract' => FollowUp::clip($text['text'], self::CHARS)]);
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
     * @return list<array{title: string, quote: string, due: ?string, every_months: ?int}>
     */
    public static function proven(array $items, string $text): array
    {
        $out = [];
        foreach (array_slice($items, 0, 40) as $i) {
            if (! is_array($i) || ! is_string($i['quote'] ?? null) || ! is_string($i['title'] ?? null)) continue;
            $quote = trim((string) preg_replace('/\s+/u', ' ', $i['quote']));
            $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $i['title'])), 0, 200);
            if ($title === '' || mb_strlen($quote) < 20 || mb_strlen($quote) > 600 || ! FollowUp::quoted($quote, $text) || isset($out[sha1($quote)])) continue;
            $every = is_numeric($i['every_months'] ?? null) && (int) $i['every_months'] >= 1 && (int) $i['every_months'] <= 120 ? (int) $i['every_months'] : null;
            $out[sha1($quote)] = ['title' => $title, 'quote' => $quote, 'due' => self::written($i['due'] ?? null, $quote), 'every_months' => $every];
            if (count($out) === self::MAX_ITEMS) break;
        }

        return array_values($out);
    }

    /** التاريخُ إن كان يومُه وشهرُه وسنتُه في المقطع نفسِه */
    private static function written(mixed $due, string $quote): ?string
    {
        if (! is_string($due) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $due, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;
        $q = mb_strtolower(strtr($quote, array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], array_map('strval', range(0, 9)))));
        preg_match_all('/\d+/', $q, $n);
        $n = array_count_values(array_map('intval', $n[0]));
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        // اليومُ والشهرُ رقمان مستقلّان ولو تساويا
        $month = preg_match('/' . self::MONTHS[$mo] . '/u', $q) === 1 || ($n[$mo] ?? 0) >= ($mo === $d ? 2 : 1);

        return isset($n[$y], $n[$d]) && $month ? $due : null;
    }

    public static function openFor(User $u, Contract $c): ?AiProposal
    {
        return ProposalService::openFor($u, 'contracts', (string) $c->getKey())->first(fn (AiProposal $p) => $p->kind === self::KIND);
    }

    /** @return array{attachment: string, checksum: string, items: list<array{title: string, quote: string, due: ?string, every_months: ?int}>} */
    public static function stored(AiProposal $p): array
    {
        $d = (array) json_decode((string) $p->proposed_value, true);

        return ['attachment' => (string) ($d['attachment'] ?? ''), 'checksum' => (string) ($d['checksum'] ?? ''), 'items' => array_values((array) ($d['items'] ?? []))];
    }

    // ── عقدُ الاقتراح ──

    public function canAct(User $u, AiProposal $p): bool
    {
        $c = Contract::query()->find($p->record_id);

        // المقاطعُ من نصّ الملفّ: من لا يراه لا يقرؤها
        return $c !== null && self::allowed($u, $c) && ($a = Attachment::query()->find(self::stored($p)['attachment'])) !== null && DocumentPolicy::listable($u, $a);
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
            $due = array_key_exists($i, (array) ($input['due'] ?? [])) ? trim((string) $input['due'][$i]) : (string) $item['due'];
            if ($due !== '' && ! CarbonImmutable::hasFormat($due, 'Y-m-d')) throw ValidationException::withMessages(['due' => 'اكتب الموعدَ تاريخاً صحيحاً.']);
            if (DB::table('contract_obligations')->where('contract_id', $c->id)->where('source', $item['quote'])->whereNull('deleted_at')->exists()) continue;
            $made[] = ContractObligation::create(['title' => mb_substr($title, 0, 200), 'contract_id' => $c->id, 'company_id' => $c->company_id, 'project_id' => $c->project_id, 'due' => $due === '' ? null : $due,
                'every_months' => $item['every_months'], 'source' => $item['quote'], 'status' => 'قائم'])->id;
        }

        return $made === [] ? ['ok' => false, 'why' => 'اختر بنداً واحداً على الأقلّ لم يُضف من قبل'] : ['ok' => true, 'value' => implode(',', $made)];
    }
}
