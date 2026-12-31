<?php

namespace App\Support\Insights\Strategy\Market;

use App\Support\Ai\Sources\RobotsRules;
use App\Support\Ai\Sources\SiteReader;
use App\Support\Platform\WebHost;
use Illuminate\Support\Facades\Cache;

/**
 * نظرةٌ واحدة إلى صفحة: ما كان جوابُها وما سطورُها. لا تكتب شيئاً. وما لم يُقرأ يقول لماذا، ولا يُسمّى تغيُّراً ولا ثباتاً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Watching/WatchVisits.php
 */
final readonly class PageLook
{
    /** الحالُ ⇒ ما يُقال. `read` وحدَها قراءة */
    public const STATES = [
        'read' => 'قُرئت',
        'refused' => 'ملفُّ robots.txt في الموقع لا يسمح بقراءتها',
        'unsure' => 'تعذّرت قراءةُ ملفِّ robots.txt في الموقع، فلم نقرأها',
        'closed' => 'الموقعُ لا يفتحها لغير المتصفحات',
        'gone' => 'الموقعُ يقول إنها غيرُ موجودة',
        'elsewhere' => 'تُحوِّل إلى موقعٍ آخر',
        'private' => 'لا يصل إليها قارئُنا: يقرأ الصفحاتِ العامةَ وحدَها',
        'empty' => 'لا نصَّ فيها يُقرأ بلا متصفح',
        'not_page' => 'ليست صفحةَ نصّ',
        'too_big' => 'أكبرُ من الحدّ الذي نقرؤه',
        'failed' => 'لم يُجب الموقعُ كما يجب',
    ];

    /** ما لا يتغيّر من يومٍ إلى غده: يُسأل عنه أقلّ */
    public const SETTLED = ['refused', 'closed', 'elsewhere', 'empty', 'not_page', 'too_big'];

    private const MOST_LINES = 4000;

    /** صفحةُ حارسٍ تطلب إثباتَ أنك إنسان، وقد تأتي بجوابٍ سليم */
    private const GUARDED = '~just a moment|attention required|verify (?:that )?you are|are you (?:a )?(?:human|robot)|captcha|access denied~i';

    /** @param array<string, string> $lines @param ?string $text النصُّ كاملاً، لمن يقارن السطورَ بتمامها */
    private function __construct(public string $state, public array $lines = [], public ?string $title = null, public ?string $landed = null, public ?string $text = null)
    {
    }

    public static function at(string $url, ?string $words): self
    {
        $rules = self::rules($url);
        if ($rules->unread !== null) return new self($rules->unread === 'OUTBOUND_BLOCKED' ? 'private' : 'unsure');
        $got = SiteReader::fetch($url, (string) parse_url($url, PHP_URL_HOST), true, $rules);
        if ($got['html'] === null) return self::miss((string) $got['error'], $got['status'], $got['url']);

        $title = SiteReader::parse($got['html'], $got['url'])['title'];
        // كلُّه بلا قصّ: ما بعد القصّ يتغيّر ولا يُرى. والحدُّ حجمُ الصفحة وعددُ سطورها، وما جاوزهما يُقال
        $text = SiteReader::text($got['html'], SiteReader::MAX_BYTES);
        $all = PageLines::of($text);
        if (preg_match(self::GUARDED, $title) === 1 && count($all) < 40) return new self('closed');
        // صفحةٌ لا تُكتب إلا في متصفح الزائر تصل فارغةً أو بسطرٍ يطلب تفعيلَه
        if (mb_strlen(implode('', $all)) < 40) return new self('empty');
        if (count($all) > self::MOST_LINES) return new self('too_big');
        $landed = PageAddress::of($got['url']);
        $asked = PageAddress::of($url);

        return new self('read', $words === null ? $all : PageLines::of($text, $words), $title === '' ? null : $title, $landed instanceof PageAddress && $asked instanceof PageAddress && $landed->key !== $asked->key ? $landed->url : null, $text);
    }

    private static function miss(string $error, ?int $status, string $url): self
    {
        return match (true) {
            $error === 'ROBOTS' => new self('refused'),
            $error === 'OUTBOUND_BLOCKED' => new self('private'),
            $error === 'OFFSITE_REDIRECT' => new self('elsewhere', landed: mb_substr($url, 0, 700)),
            $error === 'NOT_HTML' => new self('not_page'),
            $error === 'TOO_BIG' => new self('too_big'),
            in_array($status, [404, 410], true) => new self('gone'),
            in_array($status, [401, 402, 403, 429, 451], true) => new self('closed'),
            default => new self('failed'),
        };
    }

    /** قواعدُ الموقع تُسأل مرةً لكلِّ صفحاته في ستِّ ساعات، وما تعذّر منها يُسأل بعد عشر دقائق */
    private static function rules(string $url): RobotsRules
    {
        $key = 'robots:' . sha1(parse_url($url, PHP_URL_SCHEME) . '://' . WebHost::ascii((string) parse_url($url, PHP_URL_HOST)));
        $kept = Cache::get($key);
        if (is_array($kept)) return RobotsRules::from($kept);
        $rules = SiteReader::robots($url, true);
        Cache::put($key, $rules->kept(), $rules->unread === null ? now()->addHours(6) : now()->addMinutes(10));

        return $rules;
    }
}
