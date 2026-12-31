<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Made;
use App\Support\Connect\Manifest\Place;
use Carbon\CarbonImmutable;

/**
 * إلى أين وصل تقريرٌ يصنعه مزوّد. رقمُه يُحفظ مع مكان القراءة قبل أيِّ شيء، فمن يكمل القراءةَ يسأل عنه ولا يطلب ثانياً
 * للأيّام نفسِها. وما لم يصر إلى شيءٍ يُطلب مرّةً أخرى ولا يُطلب ثالثة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Making.php
 */
final class Making
{
    /** أين يقع متى جهز. null حيث جهز ولا شيءَ ليُقال. ويفتح التقرير، فلا يُحفظ في مكان. */
    public ?string $address = null;

    /** كذا من صفوفه قيل من قبل. */
    public int $done = 0;

    /** @var array{number: string, since: int, again: bool, done: int} */
    private array $stands;

    public function __construct(private readonly Made $made, private readonly ReadingOfOne $one, private readonly OneSpan $span) {}

    /** خطوةٌ واحدة. ما يعود هو مكانُ الانتظار، وnull حيث جهز. */
    public function waits(): ?OneSpan
    {
        $stands = is_array($this->span->at) ? ($this->span->at[Made::PLACE] ?? null) : null;

        if ($stands === null) {
            return $this->order(again: false);
        }

        $this->stands = $stands;
        $this->done = $stands['done'];
        $told = $this->looked();
        $state = $told === null ? null : Place::read($this->made->state)->in($told)[1];
        $state = is_scalar($state) ? (string) $state : null;

        if ($told === null || in_array($state, $this->made->failed, true)) {
            return $stands['again'] ? throw new Refused(Refused::GONE, 'report_failed_twice') : $this->order(again: true);
        }

        if (in_array($state, $this->made->works, true)) {
            return CarbonImmutable::now()->getTimestamp() - $stands['since'] > 60 * $this->made->mostMinutes
                ? throw new Refused(Refused::GONE, 'report_never_ready') : $this->after($this->done);
        }

        // حالٌ لم يصفها أحدٌ لا تقول إنّه جهز ولا إنّه سيجهز.
        in_array($state, $this->made->ready, true) || throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
        $this->address = $this->addressIn($told);

        return null;
    }

    /** المكانُ بعد كذا من صفوفه. */
    public function after(int $done): OneSpan
    {
        return $this->span->withNext([Made::PLACE => ['done' => $done] + $this->stands], $this->span->pages, 0, null);
    }

    /**
     * من أين تكمل قراءةٌ انقطعت: بالتقرير الذي كان لها، أو بجديدٍ حيث كان ذاك هو الثاني.
     *
     * @param  array<string, mixed>  $place
     * @return array<string, mixed>
     */
    public static function goneOnFrom(array $place): array
    {
        $stands = $place['at'][Made::PLACE] ?? null;

        if ($stands === null) {
            return $place;
        }

        return $stands['again'] ? array_diff_key($place, ['at' => 0, 'pages' => 0, 'rows' => 0, 'before' => 0])
            : ['at' => [Made::PLACE => ['since' => CarbonImmutable::now()->getTimestamp()] + $stands]] + $place;
    }

    private function order(bool $again): OneSpan
    {
        [, $ordered] = $this->one->ask($this->made->asks, $this->span->words);
        $number = is_array($ordered->body) ? Place::read($this->made->number)->in($ordered->body)[1] : null;

        // يوضع في السؤال التالي، فهو رقمٌ أو اسمٌ ولا شيءَ أطول.
        if (! is_scalar($number) || preg_match('/^[A-Za-z0-9_.:+=-]{1,200}$/D', (string) $number) !== 1) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
        }

        $this->stands = ['number' => (string) $number, 'since' => CarbonImmutable::now()->getTimestamp(), 'again' => $again, 'done' => 0];

        return $this->after(0);
    }

    /** @return array<array-key, mixed>|null ما قيل عنه، وnull حيث لم يعد المزوّدُ يعرفه */
    private function looked(): ?array
    {
        try {
            [, $looked] = $this->one->ask($this->made->waits, ['report' => $this->stands['number']] + $this->span->words);
        } catch (Refused $refused) {
            return in_array($refused->why, [Refused::GONE, Refused::BAD_QUESTION], true) ? null : throw $refused;
        }

        return is_array($looked->body) ? $looked->body : throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
    }

    /** @param  array<array-key, mixed>  $told */
    private function addressIn(array $told): ?string
    {
        $all = $this->made->aloneIn === null ? null : Place::read($this->made->aloneIn)->in($told)[1];

        // إن قيل في أجزاءٍ عُدّ أوّلُها كلَّه.
        if (is_array($all) && count($all) > 1) {
            throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape');
        }

        $address = Place::read($this->made->address)->in($told)[1];

        return match (true) {
            is_string($address) && $address !== '' => $address,
            $this->made->mayBeNone && ($address === null || $address === '') => null,
            default => throw new Refused(Refused::NOT_AN_ANSWER, 'other_shape'),
        };
    }
}
