<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\AiVoice;
use App\Models\Decision;
use App\Models\EvidenceLink;
use App\Models\Meeting;
use App\Models\User;
use App\Support\Ai\Ask\Tools\DecisionMatterTool;
use App\Support\Ai\Ask\Tools\MeetingMatterTool;
use App\Support\Insights\Decisions\DecisionCase;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **رأيُ الموظفين الرقميين في قرار (E-019)، وورقتُهم لاجتماع (E-013).** كلُّ واحدٍ يكتب في مهمّةٍ عادية: بحقِّ مسؤوله وسقفه وحكمه نفسِه، وقولُه بلا
 * مصدرٍ موسوم. ولا يُكتب في القرار شيءٌ ولا في الاجتماع. وما يقترحه للاجتماع لا يصير قراراً إلا حين يقرّه إنسان، وعندها يُكتب باسمه في سجلّ القرارات.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/{Strategy/Board/BoardRoom,Workforce/Talk/MeetingDesk}.php (أُعيدت كتابتُه)
 */
final class Voices
{
    public const AUDIT_ASK = 'سؤال موظفين رقميين';

    public const AUDIT_ADOPT = 'إقرار مقترح موظف رقمي قراراً';

    /** أكثرُ من يُسأل معاً */
    public const MOST = 5;

    private const LINE = 280;

    private const SKILLS = ['decisions' => DecisionMatterTool::KEY, 'meetings' => MeetingMatterTool::KEY];

    private const TITLES = ['decisions' => 'رأي في قرار معروض', 'meetings' => 'ورقة لاجتماع'];

    private const ASKS = [
        'decisions' => "اقرأ القرار المعروض عليك وما في مهاراتك مما يخصه، ثم اكتب رأيك من موقع دورك: أي خيار ترجّح ولماذا، وأسوأ ما قد يقع فيه، وما لا يُعرف بعد. رأيك استشاري، والاختيار لإنسان.",
        'meetings' => "اقرأ جدول أعمال الاجتماع وما في مهاراتك مما يخصه، ثم اكتب ورقة قصيرة للحاضرين: الأرقام التي يحتاجونها، ثم ما تقترح أن يُقرّ، كل مقترح في سطر. لا يُعد شيء منها قراراً حتى يقره إنسان.",
    ];

    public static function ready(): bool
    {
        return SchemaCache::hasColumn('ai_voices', 'question');
    }

    /** أيقرأ الآراءَ في هذه الوحدة؟ والسجلُّ بعينه يُسأل عنه `record` */
    public static function opens(User $u, string $module): bool
    {
        return isset(self::SKILLS[$module]) && ! hub_is_client($u) && hub_can($u, $module, 'v');
    }

    /** السجلُّ ممّا يراه القارئ @return Decision|Meeting|null */
    public static function record(User $u, string $module, string $id): ?Model
    {
        if (! self::opens($u, $module)) return null;

        return $module === 'decisions' ? hub_scope(Decision::query(), 'decisions', $u)->where('id', $id)->first() : hub_scope(Meeting::query(), 'meetings', $u)->where('id', $id)->first();
    }

    /** لماذا لا يُسأل عنه أحدٌ الآن؟ null = يُسأل */
    private static function closed(string $module, Model $row): ?string
    {
        if (blank($row->getAttribute('company_id'))) return 'حدد شركته أولاً: كل موظف رقمي يعمل في شركة واحدة';
        if ($module === 'decisions' && DecisionCase::inForce((string) $row->getKey())) return 'القرار نافذ. أعد فتحه لتُسأل فيه الآراء';

        return $module === 'meetings' && $row->getAttribute('status') === 'مُلغى' ? 'أُلغي الاجتماع' : null;
    }

    /** من يستطيع هذا القارئُ أن يسأله الآن @return array<string, string> */
    public static function who(User $u, string $module, Model $row): array
    {
        if (! self::ready() || self::closed($module, $row) !== null) return [];
        $mine = AiDeployment::query()->with('version')->where('company_id', $row->getAttribute('company_id'))->where('state', 'active')->oldest('created_at')->oldest('id')->get()
            ->filter(fn (AiDeployment $d) => in_array(self::SKILLS[$module], (array) $d->version?->skills, true) && Orders::mayNotGive($u, $d) === null);
        $now = Judge::many($mine->pluck('id')->all(), Acts::DRAFT);

        return $mine->filter(fn (AiDeployment $d) => $now[$d->id]->ok())->mapWithKeys(fn (AiDeployment $d) => [$d->id => $d->name . '، ' . Roles::title($d->role_key)])->all();
    }

    /**
     * يُسألون معاً أو لا يُسأل أحد. والسقفُ للجلسة كلِّها: يُقسم عليهم، ولا يأخذ أحدُهم ما لم ينفقه غيرُه.
     *
     * @param  array<string, mixed>  $in  employees[], cap, question, project
     * @return array{ok:bool, why?:string, asked?:int}
     */
    public static function ask(User $u, string $module, Model $row, array $in): array
    {
        if (! self::ready() || ! TwoPeople::isPerson($u) || self::record($u, $module, (string) $row->getKey()) === null) return ['ok' => false, 'why' => 'هذا السجل خارج ما تراه'];
        if (($no = self::closed($module, $row)) !== null) return ['ok' => false, 'why' => $no];
        $ids = array_values(array_unique(array_filter((array) ($in['employees'] ?? []), 'is_string')));
        if ($ids === [] || count($ids) > self::MOST) return ['ok' => false, 'why' => 'اختر من واحد إلى ' . self::MOST];
        if (array_diff($ids, array_keys(self::who($u, $module, $row))) !== []) return ['ok' => false, 'why' => 'أحد من اخترتهم لا يُسأل الآن. حدّث الصفحة'];
        $cap = Money::micro(is_string($in['cap'] ?? null) ? $in['cap'] : '');
        if ($cap === null || ($each = intdiv($cap, count($ids))) < 1) return ['ok' => false, 'why' => 'اكتب سقف كلفة الجلسة مبلغاً موجباً بالدولار'];
        $first = AiDeployment::query()->findOrFail($ids[0]);
        $projects = Orders::projects($u, $first);
        $project = is_string($in['project'] ?? null) && $in['project'] !== '' ? $in['project'] : (string) $row->getAttribute('project_id');
        if (! isset($projects[$project])) $project = null;
        if ($project === null && Orders::needsProject()) return ['ok' => false, 'why' => 'اختر المشروع الذي تُكتب فيه المهام'];
        $ask = mb_substr(trim(Redactor::text(is_string($in['question'] ?? null) ? $in['question'] : '')), 0, 1000);

        try {
            return self::seat($u, $module, $row, $ids, $each, $project, $ask);
        } catch (\DomainException $e) {
            return ['ok' => false, 'why' => $e->getMessage()];
        }
    }

    /** @param non-empty-list<string> $ids @return array{ok:bool, why?:string, asked?:int} @throws \DomainException من لم تُسند إليه يُلغي ما قبله */
    private static function seat(User $u, string $module, Model $row, array $ids, int $each, ?string $project, string $ask): array
    {
        return DB::transaction(function () use ($u, $module, $row, $ids, $each, $project, $ask) {
            // الحالُ يُقرأ بعد القفل: قرارٌ اعتُمد أو اجتماعٌ أُلغي في هذه اللحظة لا يُسأل عنه
            $now = $row->newQuery()->whereKey($row->getKey())->tap(fn ($q) => $q->lockForUpdate())->first();
            if ($now === null || ($no = self::closed($module, $now)) !== null) return ['ok' => false, 'why' => $no ?? 'هذا السجل خارج ما تراه'];
            if (self::busy($module, (string) $row->getKey(), $ids)) return ['ok' => false, 'why' => 'أحدهم سُئل عنه ولم يُحسم ما كتبه بعد'];
            $session = (string) Str::uuid();
            $round = $module === 'decisions' ? DecisionCase::current((string) $row->getKey())?->round : null;
            foreach ($ids as $id) {
                $r = Orders::give($u, AiDeployment::query()->findOrFail($id), self::TITLES[$module] . ' — ' . BusinessDate::today(), self::ASKS[$module], null, $project, $each);
                if (! $r['ok'] || ! isset($r['task'])) throw new \DomainException((string) ($r['why'] ?? 'تعذّر الإسناد'));
                AiVoice::create(['module' => $module, 'record_id' => (string) $row->getKey(), 'company_id' => (string) $row->getAttribute('company_id'), 'session_id' => $session, 'round' => $round, 'deployment_id' => $id, 'task_id' => (string) $r['task']->id, 'asked_by' => $u->id, 'question' => $ask === '' ? null : $ask]);
            }
            hub_audit(self::AUDIT_ASK, $module, (string) $row->getKey(), null, ['after' => ['session' => $session, 'asked' => count($ids)]]);

            return ['ok' => true, 'asked' => count($ids)];
        });
    }

    /** @param list<string> $ids */
    private static function busy(string $module, string $record, array $ids): bool
    {
        $tasks = AiVoice::query()->where('module', $module)->where('record_id', $record)->tap(fn ($q) => $q->whereIn('deployment_id', $ids))->pluck('task_id');

        return $tasks->isNotEmpty() && AiRun::query()->tap(fn ($q) => $q->whereIn('task_id', $tasks)->whereIn('state', AiRun::OPEN))->exists();
    }

    // ── ما يقرؤه العامل ──

    public static function ofTask(string $taskId): ?AiVoice
    {
        return self::ready() ? AiVoice::query()->where('task_id', $taskId)->oldest('id')->first() : null;
    }

    /** السجلُّ أوّلاً ثم أرقامُ دوره @param list<array{0:string, 1:array<string, string>}> $plan @return list<array{0:string, 1:array<string, string>}> */
    public static function reads(AiVoice $v, array $plan): array
    {
        return [[self::SKILLS[$v->module], ['id' => $v->record_id]], ...array_slice($plan, 0, Runner::MAX_READS - 2)];
    }

    public static function skillOf(AiVoice $v): string
    {
        return self::SKILLS[$v->module];
    }

    // ── ما يُعرض ──

    /** السؤالُ يقول ما في السجلّ: لمن يراه ويرى ما كُتب فيه */
    private static function question(User $u, AiVoice $v): ?string
    {
        foreach ($v->module === 'decisions' ? ['title', 'reason'] : ['title', 'agenda'] as $f) if (hub_field_mode($u, $v->module, $f) === 'hide') return null;

        return $v->question;
    }

    /**
     * أقوالُهم في هذا السجلّ بعين القارئ، الأحدثُ أوّلاً. ومن لا يرى المهمّةَ لا يُقال له إنها موجودة.
     *
     * @return list<array{id:string, name:?string, at:string, round:?int, question:?string, changed:bool, run:array<string, mixed>, lines:list<array{text:string, key:string, adopted:bool, bare:bool}>, long:int}> `changed` سُحب دليلٌ بُني عليه، و`long` سطورٌ أطولُ من أن تُقرّ
     */
    public static function of(User $u, string $module, Model $row): array
    {
        if (! self::ready() || self::record($u, $module, (string) $row->getKey()) === null) return [];
        $out = [];
        $adopts = $module === 'meetings' && self::closed($module, $row) === null && self::mayNotAdopt($u) === null;
        $made = $adopts ? Decision::query()->where('meeting_id', $row->getKey())->oldest('id')->pluck('title')->flip()->all() : [];
        $all = AiVoice::query()->where('module', $module)->where('record_id', $row->getKey())->latest('created_at')->latest('id')->tap(fn ($q) => $q->limit(20))->get();
        $runs = $all->isEmpty() ? [] : Board::latest($u, array_values($all->pluck('task_id')->all()));
        $built = array_map(fn (array $x) => $x['row']['draft'] === null ? [] : DecisionMatterTool::evidenceIn((array) $x['run']->result_sources), $module === 'decisions' ? $runs : []);
        $ids = array_values(array_unique(array_merge([], ...array_values($built))));
        $live = $ids === [] ? [] : EvidenceLink::query()->tap(fn ($q) => $q->whereIn('id', $ids))->where('withdrawn_at', null)->oldest('id')->pluck('id')->map(strval(...))->all();
        foreach ($all as $v) {
            $run = $runs[$v->task_id]['row'] ?? null;
            if ($run === null) continue;
            $said = $adopts && $run['draft'] !== null && ($run['review']['waits'] ?? null) === null && in_array($run['state'], ['review', 'accepted'], true) ? self::lines((string) $run['draft']) : ['lines' => [], 'long' => 0];
            $lines = array_map(fn (array $s) => ['text' => $s['text'], 'key' => self::key($s['text']), 'adopted' => isset($made[$s['text']]), 'bare' => $s['bare']], $said['lines']);
            $out[] = ['id' => $v->id, 'name' => $run['deployment']['name'] ?? null, 'at' => $v->created_at->toIso8601String(), 'round' => $v->round, 'question' => self::question($u, $v), 'changed' => array_diff($built[$v->task_id] ?? [], $live) !== [], 'run' => $run, 'lines' => $lines, 'long' => $said['long']];
        }

        return $out;
    }

    /**
     * قسمُ صفحة السجلّ: ما قالوه، ومن يُسأل، ولماذا لا يُسأل أحد (لمن بيده موظفٌ يسأله وحدَه).
     *
     * @return array{voices:list<array<string, mixed>>, who:array<string, string>, projects:array<string, string>, needs_project:bool, why:?string}|null
     */
    public static function page(?User $u, string $module, Model $row): ?array
    {
        if ($u === null || ! self::ready() || self::record($u, $module, (string) $row->getKey()) === null) return null;
        $who = self::who($u, $module, $row);
        $any = $who === [] ? null : AiDeployment::query()->find(array_key_first($who));
        $projects = $any === null ? [] : Orders::projects($u, $any);
        // مشروعُ السجلّ نفسُه يكفي، فلا يُسأل عنه
        $own = isset($projects[(string) $row->getAttribute('project_id')]);
        $why = $who === [] && Staff::visible($u)->isNotEmpty() ? self::closed($module, $row) : null;

        return ['voices' => self::of($u, $module, $row), 'who' => $who, 'projects' => $own ? [] : $projects, 'needs_project' => ! $own && Orders::needsProject(), 'why' => $why];
    }

    /** لمن يقرأ المهمّة: السجلُّ الذي سُئل عنه إن رآه @return array{module:string, id:string, title:string, question:?string}|null */
    public static function about(User $u, string $taskId): ?array
    {
        $v = self::ofTask($taskId);
        $row = $v === null ? null : self::record($u, $v->module, $v->record_id);

        return $v === null || $row === null ? null : ['module' => $v->module, 'id' => $v->record_id, 'title' => hub_field_mode($u, $v->module, 'title') === 'hide' ? (string) (hub_mod($v->module)['label'] ?? '') : (string) $row->getAttribute('title'), 'question' => self::question($u, $v)];
    }

    // ── ما يصير قراراً ──

    /** أله أن يقرّ مقترحاً قراراً؟ null = له */
    public static function mayNotAdopt(User $u): ?string
    {
        if (! TwoPeople::isPerson($u) || hub_is_client($u) || ! hub_can($u, 'meetings', 'e') || ! hub_can($u, 'decisions', 'a')) return 'يقرّه من يعدّل الاجتماعات وينشئ القرارات';

        return hub_needs_approval($u, 'decisions', 'a') || hub_field_mode($u, 'decisions', 'title') !== '' ? 'إنشاء القرارات في دورك يمرّ بالموافقات' : null;
    }

    /** سطرٌ من ورقته كما قرأه من يقرّه، يُكتب قراراً باسمه @return array{ok:bool, why?:string} */
    public static function adopt(User $u, AiVoice $v, string $key): array
    {
        if (($no = self::mayNotAdopt($u)) !== null) return ['ok' => false, 'why' => $no];
        $m = $v->module === 'meetings' ? self::record($u, 'meetings', $v->record_id) : null;
        if (! $m instanceof Meeting) return ['ok' => false, 'why' => 'هذا الاجتماع خارج ما تراه'];

        return DB::transaction(function () use ($u, $v, $m, $key) {
            $m = Meeting::query()->whereKey($m->id)->tap(fn ($q) => $q->lockForUpdate())->first();
            if ($m === null || ($no = self::closed('meetings', $m)) !== null) return ['ok' => false, 'why' => $no ?? 'هذا الاجتماع خارج ما تراه'];
            $r = AiRun::query()->with('deployment')->where('task_id', $v->task_id)->latest('number')->latest('id')->first();
            if ($r === null || ! in_array($r->state, ['review', 'accepted'], true) || ! Drafts::readable($u, $r)) return ['ok' => false, 'why' => 'لا ورقة هنا تراها الآن'];
            $said = array_values(array_filter(self::lines((string) $r->result)['lines'], fn (array $s) => hash_equals(self::key($s['text']), $key)))[0] ?? null;
            $line = $said['text'] ?? null;
            if (Reviews::unchecked([$r]) !== []) return ['ok' => false, 'why' => 'تنتظر الورقة مراجعة مستقلة قبل أن يُقرّ منها شيء'];
            if ($line === null) return ['ok' => false, 'why' => 'تغيّرت الورقة بعد أن قرأتها. حدّث الصفحة'];
            if (Decision::query()->where('meeting_id', $m->id)->where('title', $line)->exists()) return ['ok' => false, 'why' => 'أُقرّ من قبل'];
            $d = Decision::create(['title' => $line, 'meeting_id' => $m->id, 'project_id' => $m->project_id, 'company_id' => $m->company_id, 'client_id' => $m->client_id, 'date' => BusinessDate::today(), 'status' => 'لم يبدأ',
                'owner_id' => $u->id, 'notes' => 'اقترحه «' . ($r->deployment->name ?? 'موظف رقمي') . '» (موظف رقمي) ' . ($said['bare'] ? 'بلا مصدر ' : '') . 'وأقرّه ' . $u->name]);
            hub_audit(self::AUDIT_ADOPT, 'decisions', (string) $d->id, $line, ['after' => ['meeting' => $m->id, 'run' => $r->id]]);

            return ['ok' => true];
        });
    }

    /**
     * سطورُ الورقة بلا مراجعها، وما ليس قولاً (عنوانٌ ينتهي بنقطتين) يُترك. وعلامةُ القائمة تُرفع وبعدها فراغ: «12.500» و«-3000» رقمان.
     *
     * @return array{lines:list<array{text:string, bare:bool}>, long:int}
     */
    private static function lines(string $text): array
    {
        $out = [];
        $long = 0;
        foreach (preg_split('/\R+/u', $text) ?: [] as $l) {
            $s = trim((string) preg_replace(['/\s*\[#\d{1,3}\]/u', '/\s*' . preg_quote(Mind::NO_SOURCE, '/') . '/u', '/^\s*(?:[-*•–#]+(?:\s+|(?=\p{L}))|\p{Nd}{1,2}[.)]\s+)/u'], '', $l));
            if (mb_strlen($s) < 5 || preg_match('/[:：]$/u', $s) === 1) continue;
            if (mb_strlen($s) > self::LINE) $long++;
            else $out[$s] = ['text' => $s, 'bare' => str_contains($l, Mind::NO_SOURCE)];
        }

        return ['lines' => array_values($out), 'long' => $long];
    }

    private static function key(string $line): string
    {
        return hash('sha256', $line);
    }
}
