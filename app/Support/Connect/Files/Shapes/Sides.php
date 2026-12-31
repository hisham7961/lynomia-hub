<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\TableFile;
use App\Support\Connect\Files\Written\Amounts;
use App\Support\Connect\Files\Written\Digits;
use Closure;

/**
 * إلى أين ذهب المالُ في جدول حركات: عمودان لما دخل وما خرج، أو عمودٌ بجانب المبلغ يقول مدين أو دائن، أو إشارةُ المبلغ وحدَها.
 *
 * والسالبُ في عمود الخارج قولان: بنكٌ يكتب كلَّ خارجٍ بسالبه، وآخرُ يكتب به ما رُدّ. تحسمه بقيّةُ العمود: حيث يقف فيه موجبٌ أيضاً
 * فالسالبُ ردّ. ويُسأل عنه في الحالين ما لم تقله الأرصدة. من مراجعة ملفّات المصادر، وليس في الأصل.
 */
final class Sides
{
    public const IN = 'in';

    public const OUT = 'out';

    private const OURS = [
        self::OUT => ['debit', 'dr', 'd', 'db', 'dbit', 'withdrawal', 'withdraw', 'out', 'outgoing', 'outflow', 'paid out', 'money out', 'sent', '-', 'مدين', 'مدينة', 'سحب', 'خصم', 'صادر', 'صادرة', 'خارج', 'عليه', 'منه'],
        self::IN => ['credit', 'cr', 'c', 'crdt', 'deposit', 'in', 'incoming', 'inflow', 'paid in', 'money in', 'received', '+', 'دائن', 'دائنة', 'إيداع', 'إضافة', 'وارد', 'واردة', 'داخل', 'له'],
    ];

    /** @var array<string, string>|null الكلمةُ كما تُقارن => أيُّ الجانبين */
    private static ?array $words = null;

    /** @var array<string, array{plain: int, minus: int}> */
    private array $met = [self::IN => ['plain' => 0, 'minus' => 0], self::OUT => ['plain' => 0, 'minus' => 0]];

    /** @var array{?int, ?int} أوّلُ سطرٍ فيه سالبٌ في عموده وآخرُها */
    private array $at = [null, null];

    /** @var array{plain: int, minus: int} حيث لا يقول الجهةَ إلا الإشارة */
    private array $bare = ['plain' => 0, 'minus' => 0];

    /** @var array<string, true> أعمدةٌ لا تُقرأ ويبدو أنها تقول الجهة */
    private array $hints = [];

    /** @var array<string, true> ومنها ما قال غيرَ إشارةِ المبلغ بجانبه: مدين بلا سالب، أو دائن بسالب */
    private array $against = [];

    /** @var array<string, mixed> */
    private readonly array $told;

    /** @var list<string> */
    private readonly array $unread;

    public function __construct(private readonly Shape $shape)
    {
        $this->told = $shape->dataset === 'movements' ? $shape->columns['amount'] ?? [] : [];
        $unread = array_values(array_diff($shape->headings, $shape->used()));
        $names = array_flip([...Kinds::names('side'), ...Kinds::names(self::IN), ...Kinds::names(self::OUT)]);
        $this->unread = $unread;
        if (isset($this->told['from'])) foreach ($unread as $heading) if (isset($names[TableFile::plain($heading)])) $this->hints[$heading] = true;
    }

    /** أيُّ الجانبين تقوله هذه الكلمة، أو null */
    public static function of(string $said): ?string
    {
        if (self::$words === null) {
            self::$words = [];
            foreach (self::OURS as $side => $words) foreach ($words as $word) self::$words[TableFile::plain($word)] = $side;
        }

        return self::$words[rtrim(TableFile::plain($said), '.')] ?? null;
    }

    /** أيقول الشكلُ الجهةَ بعمود؟ */
    public function isToldByColumns(): bool
    {
        return isset($this->told['in']) || isset($this->told['out']) || isset($this->told['side']);
    }

    /** @param  array<string, string>  $cells */
    public function hear(array $cells, int $line): void
    {
        if ($this->told === []) return;
        if (! $this->isToldByColumns()) {
            $isLess = false;
            foreach ((array) ($this->told['from'] ?? []) as $heading) $this->bare[($isLess = $this->isLess($cells[$heading] ?? '')) ? 'minus' : 'plain']++;
            foreach ($this->unread as $heading) {
                $side = isset($this->against[$heading]) || (mb_strlen($cells[$heading] ?? '') < 2 && ! isset($this->hints[$heading])) ? null : self::of($cells[$heading] ?? '');
                if ($side === ($isLess ? self::IN : self::OUT)) $this->against[$heading] = true;
                if ($side === self::OUT) $this->hints[$heading] = true;
            }

            return;
        }

        $here = isset($this->told['side']) ? [[self::of($cells[$this->told['side']] ?? ''), $cells[((array) ($this->told['from'] ?? []))[0] ?? ''] ?? '']] : [[self::IN, $cells[$this->told['in'] ?? ''] ?? ''], [self::OUT, $cells[$this->told['out'] ?? ''] ?? '']];
        foreach ($here as [$side, $said]) {
            $amount = $side === null || trim($said) === '' ? null : Amounts::read($said, $this->shape->amounts ?? Amounts::POINT)[0];
            if ($amount === null || preg_match('/[1-9]/', $amount) !== 1) continue;
            $isLess = $amount[0] === '-';
            $this->met[$side][$isLess ? 'minus' : 'plain']++;
            if ($isLess) $this->at = [$this->at[0] ?? $line, $line];
        }
    }

    /** @return array{in: array{plain: int, minus: int}, out: array{plain: int, minus: int}}|null ما يُحفظ مع ما وُجد، وبه يُقرأ السالبُ بعدها */
    public function told(): ?array
    {
        return $this->isToldByColumns() ? $this->met : null;
    }

    /** @return array{?int, ?int} */
    public function lines(): array
    {
        return $this->at;
    }

    /**
     * أيُردّ السالبُ في عمود الخارج إلى الداخل؟
     *
     * @param  mixed  $told  {@see self::told()} كما حُفظ
     */
    public static function isBack(mixed $told): bool
    {
        return is_array($told) && ($told[self::OUT]['plain'] ?? 0) > 0 && ($told[self::OUT]['minus'] ?? 0) > 0;
    }

    /** سالبٌ في عموده يُقرأ ردّاً يعكس جهته */
    public function returned(): int
    {
        return $this->met[self::IN]['minus'] + (self::isBack($this->met) ? $this->met[self::OUT]['minus'] : 0);
    }

    /** كلُّ ما خرج كُتب بسالبه. ومع عمودٍ يقول مدين قالا الشيءَ نفسَه مرّتين */
    public function allLess(): int
    {
        return isset($this->told['side']) || self::isBack($this->met) ? 0 : $this->met[self::OUT]['minus'];
    }

    /** @return list<string> أعمدةٌ تقول الجهةَ ولا تُقرأ: حيث لا سالبَ في المبالغ كلِّها، أو حيث قال أحدُها غيرَ إشارة المبلغ */
    public function passedOver(): array
    {
        return array_map(strval(...), array_keys($this->against + ($this->bare['plain'] > 0 && $this->bare['minus'] === 0 ? $this->hints : [])));
    }

    /**
     * العمودُ الذي لا يقول إلا مدين ودائن، في الأرجح.
     *
     * @param  list<string>  $headings  ما قد يُقرأ من الأعمدة
     * @param  Closure(string): list<string>  $there
     */
    public static function columnAmong(array $headings, Closure $there): ?string
    {
        $names = array_flip(Kinds::names('side'));
        usort($headings, static fn (string $one, string $other): int => (int) isset($names[TableFile::plain($other)]) <=> (int) isset($names[TableFile::plain($one)]));
        foreach ($headings as $heading) {
            $said = array_filter($there($heading), static fn (string $one): bool => trim($one) !== '');
            if ($said !== [] && array_filter($said, static fn (string $one): bool => self::of($one) === null) === []) return $heading;
        }

        return null;
    }

    private function isLess(string $said): bool
    {
        $amount = Amounts::read(Digits::of(trim($said)), $this->shape->amounts ?? Amounts::POINT)[0];

        return $amount !== null && $amount[0] === '-';
    }
}
