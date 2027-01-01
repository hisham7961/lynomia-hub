<?php

namespace App\Support\Platform\Outward;

use App\Models\ContractSigner;
use App\Models\OutboxMessage;
use App\Models\OutwardDecision as Decision;
use App\Models\SignRequest;
use Illuminate\Database\Eloquent\Model;

/** دفعةُ رسائل: تُقرأ قراراتُها وما يرسلها مرّةً لا مرّةً لكلِّ رسالة. وتُقرأ من جديدٍ إن طالت، فما أُوقف أثناءها لا يخرج */
final class OutwardBatch
{
    private const FRESH_SECONDS = 15;

    /** @var array<string, Decision> */
    private array $decisions = [];

    /** @var array<string, Model> الجدولُ:المعرّف ⇒ ما يرسل */
    private array $subjects = [];

    /** @var array<string, Decision> الجدولُ:المعرّف:البصمة ⇒ القرارُ على ما كان كذلك */
    private array $decided = [];

    /** @var array<string, ?Decision> */
    private array $signing = [];

    /** @var array<string, array<string, true>> طلبُ التوقيع ⇒ وجهاتُ موقّعيه */
    private array $signers = [];

    private float $read = 0.0;

    /** @param iterable<OutboxMessage> $all */
    public function __construct(private readonly iterable $all) {}

    public function whyNot(OutboxMessage $m): ?string
    {
        if (! Outward::ready() || ! Outward::needed($m)) return null;
        if (microtime(true) - $this->read > self::FRESH_SECONDS) $this->load();

        if ($m->outward_id === null && $m->outward_for !== null) {
            [$table, $id] = explode(':', $m->outward_for) + [1 => ''];
            $d = $this->decided[$m->outward_for] ?? null;
            if ($d === null) return Outward::HELD;
            $m->outward_id = $d->id;
            $this->decisions[$d->id] = $d;
        }
        $d = $m->outward_id === null ? null : ($this->decisions[$m->outward_id] ?? null);
        if ($d === null) {   // كُتبت في الصفّ بغير هذا الباب: يُكتب من أين جاءت وتخرج
            $d = Outward::letter(Decision::UNSEEN, $m, null);
            $m->outward_id = $d->id;
            $this->decisions[$d->id] = $d;
        }

        $alone = in_array($d->subject_type, Outward::RUNS, true) && $d->basis !== Decision::PERSON;
        if (! $d->reaches(Outward::address((string) $m->channel, (string) $m->target))) return Outward::OTHER;
        if (! $alone && $d->digest !== null && ! hash_equals($d->digest, Outward::said((string) $m->channel, (string) $m->target, (string) $m->text))) return Outward::OTHER;

        return in_array($d->subject_type, Outward::RUNS, true) ? $this->sender($m, $d->subject_type . ':' . $d->subject_id) : null;
    }

    /** ما صُفّ بقرارٍ يخرج وإن غُيّر ما أرسله بعده: قرارُه قرارُ ساعته. إلا أن يُوقف */
    private function sender(OutboxMessage $m, string $key): ?string
    {
        $of = $this->subjects[$key] ?? null;
        // حُذف المسارُ ولا يعود، فلا «تُعاد بعد تشغيله»: ينظر فيها المالك
        if ($of === null) return str_starts_with($key, 'flows:') ? Outward::GONE : Outward::STOPPED;
        if (! Outward::runs($of)) return Outward::STOPPED;
        if (! $of instanceof SignRequest) return null;
        // الرابطُ يفتح الوثيقةَ كما هي الآن لا كما كانت ساعةَ صُفّت الرسالة
        if (! array_key_exists($key, $this->signing)) $this->signing[$key] = Outward::standing($of);
        if ($this->signing[$key] === null) return Outward::HELD;

        return isset($this->signers[(string) $of->id][mb_strtolower(trim((string) $m->target))]) ? null : Outward::OTHER;
    }

    private function load(): void
    {
        [$ids, $waits, $of] = [[], [], []];
        $this->decided = $this->subjects = $this->signing = $this->signers = [];
        foreach ($this->all as $m) {
            if ($m->outward_id !== null) $ids[] = $m->outward_id;
            elseif ($m->outward_for !== null) $waits[] = $m->outward_for;
        }
        $this->decisions = $ids === [] ? [] : Decision::query()->where(fn ($q) => $q->whereIn('id', array_values(array_unique($ids))))->get()->keyBy('id')->all();
        foreach ($this->decisions as $d) if ($d->subject_id !== null) $of[(string) $d->subject_type][] = (string) $d->subject_id;
        foreach ($waits as $one) {
            [$table, $id] = explode(':', $one) + [1 => ''];
            $of[$table][] = $id;
        }
        foreach (Outward::RUNS as $class => $table) {
            $its = array_values(array_unique($of[$table] ?? []));
            if ($its === []) continue;
            foreach ($class::query()->where(fn ($q) => $q->whereIn('id', $its))->get() as $m) $this->subjects[$table . ':' . $m->getKey()] = $m;
            if ($waits !== []) {
                foreach (Decision::query()->where('subject_type', $table)->where(fn ($q) => $q->whereIn('subject_id', $its))->where('basis', '!=', Decision::PERSON)->oldest('seq')->get() as $d) $this->decided[$table . ':' . $d->subject_id . ':' . substr((string) $d->digest, 0, 32)] = $d;
            }
            if ($class === SignRequest::class) {
                foreach (ContractSigner::query()->where(fn ($q) => $q->whereIn('request_id', $its)->whereNotNull('email'))->get(['request_id', 'email']) as $s) $this->signers[(string) $s->request_id][mb_strtolower(trim((string) $s->email))] = true;
            }
        }
        $this->read = microtime(true);
    }
}
