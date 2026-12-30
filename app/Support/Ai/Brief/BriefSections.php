<?php

namespace App\Support\Ai\Brief;

use App\Models\Company;
use App\Models\User;
use App\Support\Ai\Ask\FigureAge;
use App\Support\Ai\Auditor\Text;
use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Collaboration\Inbox;
use App\Support\Insights\ActionCenter;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\KpiCentre;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Counted;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\SourceQuality;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * **أقسامُ الموجز، كلٌّ يُحسب وحدَه قبل أيِّ نداء** (C-039): قسمٌ تعذّرت قراءتُه يُسمّى ولا يُسقط غيرَه، ومصدرٌ
 * سقط داخلَ قسمٍ يُسمّى معه. وما ليس مفعَّلاً لا يُذكر: غيابُه ليس نقصاً. والحسابُ لمحرّكات الشاشات نفسِها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Executives/ExecutiveReview.php و Steps/{Evidence,Duties,Profitability,Risks,Actions}.php
 *
 * @phpstan-type Section array{key: string, label: string, state: string, says: ?string, lines: list<array{text: string, url: ?string}>, more: int, url: ?string, missing: list<string>, companies: list<string>}
 */
class BriefSections
{
    public const OK = 'ok';

    /** قُرئ وينقصه مصدرٌ سُمّي في `missing` */
    public const PARTIAL = 'partial';

    public const FAILED = 'failed';

    /** بترتيب العرض: حالُ البيانات قبل أرقامها */
    public const ALL = ['signals' => 'التنبيهات', 'waiting' => 'ما ينتظرك أنت', 'data' => 'البيانات المستوردة', 'profit' => 'الربح في الدفاتر، الشهرَ الماضي',
        'duties' => 'الالتزامات والمواعيد', 'kpis' => 'المؤشّرات', 'risks' => 'مخاطر في ملفّات فهم المشاريع', 'assistant' => 'ما ينتظر من المساعد'];

    private const LINES = 5;

    /** مصدرٌ لم يُقرأ: لا يُقال «لا شيء» مطلقاً */
    private const READ = ' فيما قُرئ';

    /** @var list<array<string, mixed>> إشاراتُ مركز الفعل، الأشدُّ أوّلاً */
    private array $signals = [];

    /** @var array<string, mixed> ما يُرسل مع الإشارات للصياغة. وأقسامُ المال والالتزامات وحال البيانات لا تُرسل */
    private array $ai = [];

    /**
     * @return array{sections: list<Section>, signals: list<array<string, mixed>>, ai: array<string, mixed>}
     */
    public function read(User $u): array
    {
        [$this->signals, $this->ai] = [[], []];
        $prev = Auth::user();
        Auth::setUser($u);   // قارئاتُ التنبيهات تقرأ صاحبَ الجلسة، والمجدولُ بلا جلسة
        $out = [];
        try {
            foreach (self::ALL as $key => $label) {
                try {
                    if (($s = $this->section($key, $u)) === null) continue;
                } catch (\Throwable $e) {
                    report($e);
                    $s = ['state' => self::FAILED];
                }
                $lines = $s['lines'] ?? [];
                $out[] = ['key' => $key, 'label' => $label, 'state' => $s['state'] ?? (($s['missing'] ?? []) === [] ? self::OK : self::PARTIAL), 'says' => $s['says'] ?? null,
                    'lines' => array_slice($lines, 0, self::LINES), 'more' => max(0, count($lines) - self::LINES), 'url' => $s['url'] ?? null,
                    'missing' => $s['missing'] ?? [], 'companies' => $s['companies'] ?? []];
            }
        } finally {
            $prev ? Auth::setUser($prev) : Auth::forgetUser();
        }

        return ['sections' => $out, 'signals' => $this->signals, 'ai' => $this->ai];
    }

    /**
     * ما حُفظ من قسمِ شركةٍ لا يبقى بعد إيقافها أو خروجها من نطاق القارئ.
     *
     * @param  array<string, mixed>  $s
     */
    public static function still(User $u, array $s): bool
    {
        $now = match ($s['key'] ?? '') {
            'profit' => array_keys(BooksScreen::companies($u)),
            'data' => array_keys(SourceQuality::companies($u)),
            'duties' => DutyBook::companies($u),
            default => null,
        };

        return $now === null || array_diff((array) ($s['companies'] ?? []), array_map('strval', $now)) === [];
    }

    /** @return ?array<string, mixed> `null` = ليس مفعَّلاً */
    protected function section(string $key, User $u): ?array
    {
        return match ($key) {
            'signals' => $this->signals(),
            'waiting' => $this->waiting($u),
            'data' => $this->data($u),
            'profit' => $this->profit($u),
            'duties' => $this->duties($u),
            'kpis' => $this->kpis($u),
            'risks' => $this->risks(),
            default => $this->assistant($u),
        };
    }

    /** @return array<string, mixed> */
    private function signals(): array
    {
        $r = ActionCenter::signals(true);
        $all = array_values($r['visible']);
        usort($all, fn ($a, $b) => (ActionCenter::RANK[$b['sev'] ?? ''] ?? 0) <=> (ActionCenter::RANK[$a['sev'] ?? ''] ?? 0));
        $this->signals = $all;
        $grave = count(array_filter($all, fn ($s) => ($s['sev'] ?? '') === 'حرج'));

        return ['says' => $all === [] ? 'لا تنبيهَ مفتوحاً' . ($r['failed'] === [] ? '' : self::READ) : Counted::of(count($all), 'alert') . ($grave > 0 ? "، والحرجُ منها {$grave}" : ''),
            'url' => route('recs'), 'missing' => array_values(array_unique($r['failed']))];
    }

    /** @return array<string, mixed> */
    private function waiting(User $u): array
    {
        $r = Inbox::read($u);
        $late = count(array_filter($r['items'], fn (array $i) => $i['bucket'] === 0));

        return ['says' => $r['items'] === [] ? 'لا شيءَ ينتظرك' . ($r['failed'] === [] ? '' : self::READ) : Counted::of(count($r['items']), 'matter') . ($r['full'] === [] ? '' : ' على الأقلّ') . ($late > 0 ? "، وما فات موعدُه منها {$late}" : ''),
            'url' => route('portal.me'), 'missing' => array_map(fn (string $src) => Inbox::SOURCES[$src][0], $r['failed'])];
    }

    /** @return ?array<string, mixed> */
    private function data(User $u): ?array
    {
        $companies = SourceQuality::companies($u);
        $lines = [];
        $on = 0;
        foreach ($companies as $id => $name) {
            foreach (SourceQuality::rows($u, (string) $id) as $p) {
                if (! $p['on']) continue;
                $on++;
                if ($p['tone'] !== 'ok') $lines[] = self::line("{$name}، {$p['label']}: {$p['state']}" . ($p['through'] === null ? '' : '، آخرُ ما وصل ' . $p['through']->format('Y-m-d H:i')), route('sources.quality', ['company' => (string) $id]));
            }
        }

        return $on === 0 ? null : ['says' => $lines === [] ? 'كلُّ ما استُورد مكتمل' : Counted::of(count($lines), 'part') . ' بحاجةٍ إلى نظر', 'lines' => $lines,
            'url' => route('sources.quality'), 'companies' => array_map('strval', array_keys($companies))];
    }

    /** @return ?array<string, mixed> */
    private function profit(User $u): ?array
    {
        $companies = BooksScreen::companies($u);
        $lines = [];
        foreach ($companies as $id => $name) {
            $pick = BooksScreen::filters(['company' => (string) $id, 'period' => 'last_month'], $companies);
            if ($pick === null) continue;
            $p = Statements::profit(Books::for($u, (string) $id), $pick['range'], $pick['f']['compare']);
            $lines[] = self::line($name . ': ' . self::result($p), route('companybooks.index', ['company' => (string) $id, 'period' => 'last_month'], false));
        }

        return $lines === [] ? null : ['lines' => $lines, 'companies' => array_map('strval', array_keys($companies))];
    }

    /** @param array<string, mixed> $p من `Statements::profit` */
    private static function result(array $p): string
    {
        $f = $p['figures'] ?? null;
        if (! is_array($f) || ($f['net'] ?? null) === null) return 'لا رقمَ له. ' . ($p['reason'] ?? 'الرقمُ غيرُ متاح');
        $money = fn (string $v) => "\u{2066}" . Money::group($v, str_starts_with($v, '-')) . "\u{2069} " . CurrencyCode::label((string) $p['currency']);
        $delta = $f['delta'] ?? null;
        $than = match (true) {
            $delta === null => 'ولا مقارنةَ بما قبله' . (($why = $p['comparison_reason'] ?? null) === null ? '' : ": {$why}"),
            BigDecimal::of($delta)->isZero() => 'كالشهر الذي قبله',
            default => (str_starts_with($delta, '-') ? 'أقلُّ' : 'أكثرُ') . ' من الشهر الذي قبله بـ' . $money(ltrim($delta, '-')),
        };
        $age = FigureAge::of(['as_of' => (string) ($p['complete_through'] ?? ''), 'period' => ['to' => (string) $p['period']['to']]]);

        return $money($f['net']) . '، ' . $than . '. ' . $age['as_of_text'];
    }

    /** @return ?array<string, mixed> */
    private function duties(User $u): ?array
    {
        $ids = DutyBook::companies($u);
        $names = Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id');
        $lines = [];
        $sum = [DutyJudge::LATE => 0, DutyJudge::SOON => 0, DutyJudge::UNKNOWN => 0];
        foreach ($names as $id => $name) {
            $n = array_intersect_key(DutyBook::counts(DutyBook::forReader($u, (string) $id)), $sum);
            foreach ($n as $state => $c) $sum[$state] += $c;
            if ($n[DutyJudge::LATE] + $n[DutyJudge::SOON] > 0) $lines[] = self::line("{$name}: " . self::due($n), route('compliance.board', ['company' => (string) $id, 'tab' => 'duties']));
        }

        return $names->isEmpty() ? null : ['says' => self::due($sum), 'lines' => count($names) > 1 ? $lines : [], 'url' => route('compliance.board', ['tab' => 'duties']), 'companies' => array_map('strval', $ids)];
    }

    /** @param array<string, int> $n */
    private static function due(array $n): string
    {
        $say = fn (string $state, string $what) => $n[$state] > 0 ? "{$what}: " . Counted::of($n[$state], 'duty') : null;
        $due = array_filter([$say(DutyJudge::LATE, 'المتأخّر'), $say(DutyJudge::SOON, 'ما يقترب موعدُه')]) ?: ['لا موعدَ فات ولا اقترب'];

        return implode('، و', array_filter([...$due, $say(DutyJudge::UNKNOWN, 'ما لا نعرف حالَه')]));
    }

    /** @return ?array<string, mixed> */
    private function kpis(User $u): ?array
    {
        $rows = KpiCentre::rows($u, false);
        $off = array_map(fn (array $r) => (string) $r['name'], KpiCentre::offTarget($rows));
        if ($off !== []) $this->ai['kpis_off_target'] = array_slice($off, 0, 10);
        $blind = KpiCentre::summary($rows)['nodata'];

        return $rows === [] ? null : ['says' => ($off === [] ? 'لا مؤشّرَ خارجَ هدفه' : Counted::of(count($off), 'kpi') . ' خارجَ الهدف') . ($blind > 0 ? '، وما لا يُحسب منها: ' . Counted::of($blind, 'kpi') : ''), 'lines' => array_map(fn (string $n) => self::line($n), $off), 'url' => route('kpis.index')];
    }

    /** @return ?array<string, mixed> */
    private function risks(): ?array
    {
        if (! SchemaCache::hasTable('project_understanding')) return null;
        $rows = DB::table('project_understanding')->join('projects', 'projects.id', '=', 'project_understanding.project_id')->whereNull('projects.deleted_at')->where('project_understanding.status', 'ok')
            ->orderByDesc('project_understanding.updated_at')->orderBy('project_understanding.id')->get(['projects.id', 'projects.name', 'project_understanding.sections']);
        if ($rows->isEmpty()) return null;
        $lines = $sent = [];
        foreach ($rows as $r) {
            $risks = array_values(array_filter((array) (json_decode((string) $r->sections, true)['risks'] ?? []), fn ($x) => is_string($x) && trim($x) !== ''));
            if ($risks === []) continue;
            $lines[] = self::line($r->name . ': ' . Text::clip($risks[0], 160), route('m.show', ['projects', $r->id]));
            $sent[] = ['project' => FollowUp::clip($r->name, 120), 'risks' => array_slice($risks, 0, 3)];
        }
        if ($sent !== []) $this->ai['project_risks'] = array_slice($sent, 0, 10);

        return ['says' => $lines === [] ? 'لا خطرَ مذكوراً فيها' : 'ما في ملفّه خطر: ' . Counted::of(count($lines), 'project'), 'lines' => $lines];
    }

    /** @return ?array<string, mixed> */
    private function assistant(User $u): ?array
    {
        $open = ProposalService::ready() ? ProposalService::countFor($u) : null;
        $raised = FollowUp::ready() ? DB::table('ai_commitments')->where('status', 'escalated')->count() : null;
        if ($open === null && $raised === null) return null;
        $this->ai += array_filter(['open_proposals' => $open, 'escalated_commitments' => $raised]);
        $lines = [];
        if ($open > 0) $lines[] = self::line(Counted::of($open, 'proposal') . ' بانتظار قرارك', route('ai.proposals'));
        if ($raised > 0) $lines[] = self::line('وعودٌ لم يُجب عنها أصحابُها ووصلت إلى مديريهم: ' . $raised, route('followups.team'));

        return ['says' => $lines === [] ? 'لا شيءَ ينتظر' : null, 'lines' => $lines];
    }

    /** @return array{text: string, url: ?string} */
    private static function line(string $text, ?string $url = null): array
    {
        return ['text' => $text, 'url' => $url];
    }
}
