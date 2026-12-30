<?php

namespace Tests\Unit\Connect;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectEvidence;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHookRefusal;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStop;
use App\Models\Connect\ConnectStorage;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Registry\Connector;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\Gone;
use App\Support\Connect\Runs\AccountHealth;
use App\Support\Connect\Runs\MayRead;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\RunRefused;
use App\Support\Connect\Said;
use App\Support\Connect\Shown\Connected;
use App\Support\Fabric\Contracts\Covered;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Security\AddressRefused;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * كلُّ رمزٍ يقوله المحرّكُ لشخصٍ له جملةٌ عربيّة، فلا يظهر رمزٌ على شاشة.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Life/WhoeverHelpsTest.php (the_words_of_every_refusal)
 */
class EveryWordIsSaidInArabicTest extends TestCase
{
    #[Test]
    public function whatever_stops_a_step_is_said(): void
    {
        $codes = [];
        foreach (['Life', 'Runs', 'Hooks'] as $folder) {
            foreach (glob(app_path("Support/Connect/{$folder}/*.php")) ?: [] as $file) $codes = [...$codes, ...self::toldBy($file, ['because', 'unless'])];
        }
        $codes = array_values(array_unique($codes));
        self::assertGreaterThan(40, count($codes), 'يُقرأ من الشيفرة لا من قائمة');
        foreach ([...$codes, ...self::constantsOf(Refused::class)] as $code) self::assertSaid('problems', $code);
    }

    #[Test]
    public function whatever_changes_in_an_account_is_said(): void
    {
        $codes = [];
        foreach (glob(app_path('Support/Connect/Life/*.php')) ?: [] as $file) {
            preg_match_all("/(?:written|goesOn)\\(\\\$\\w+, (?:[^';,]*\\? )?'([a-z_]+)'(?: : '([a-z_]+)')?/", (string) file_get_contents($file), $found);
            $codes = [...$codes, ...$found[1], ...array_filter($found[2])];
        }
        self::assertGreaterThan(20, count(array_unique($codes)));
        foreach ([...$codes, 'storage_approved', 'storage_refused', 'storage_taken_back', ConnectAccount::DISCONNECTED, ConnectAccount::RETIRED] as $code) self::assertSaid('changes', $code);
    }

    #[Test]
    public function whatever_something_can_be_is_said(): void
    {
        foreach ([
            'account' => ConnectAccount::STATES, 'source' => [ConnectSource::FOUND, ConnectSource::GIVEN, ConnectSource::ENDED], 'kind' => ConnectSource::KINDS,
            'held_back' => [ConnectSource::NOT_SEEN_AGAIN, ConnectSource::NOT_THERE, ConnectSource::IN_ANOTHER_CURRENCY, ConnectSource::WHOSE_NOT_TOLD],
            'proof' => Connector::STATES, 'evidence' => [ConnectEvidence::SANDBOX, ConnectEvidence::LIVE],
            'host' => [ConnectHost::ASKED, ConnectHost::APPROVED, ConnectHost::REFUSED, ConnectHost::TAKEN_BACK],
            'storage' => [ConnectStorage::ASKED, ConnectStorage::APPROVED, ConnectStorage::REFUSED, ConnectStorage::TAKEN_BACK],
            'stream' => [ConnectStream::NEVER, ConnectStream::WELL, ConnectStream::PARTIAL, ConnectStream::FAILING, ConnectStream::STANDS],
            'run' => [ConnectRun::QUEUED, ConnectRun::RUNNING, ConnectRun::WHOLE, ConnectRun::PARTIAL, ConnectRun::FAILED, ConnectRun::STOPPED],
            'mode' => [Taking::FULL, Taking::INCREMENTAL, Taking::BACKFILL, Taking::RECONCILE, Taking::REPLAY],
            'refused' => [ConnectRefused::OPEN, ConnectRefused::PLAYED, ConnectRefused::GIVEN_UP],
            'scope' => [ConnectStop::COMPANY, ConnectStop::ACCOUNT, ConnectStop::PROVIDER, ConnectStop::AREA, 'everywhere'],
            'door' => [ConnectHook::WAITS, ConnectHook::OPEN, ConnectHook::PAUSED, ConnectHook::CLOSED],
            'message' => [...ConnectDelivery::LIVE, ConnectDelivery::DONE, ConnectDelivery::NOT_FOR_US, ConnectDelivery::SET_ASIDE, ConnectDelivery::DROPPED],
        ] as $group => $codes) {
            foreach ($codes as $code) self::assertSaid($group, $code);
        }
    }

    /** ما يُطلب من القراءة ولا يكون: رمزُه جملةٌ وحدَها، أو جملةٌ فيها يومٌ أو إيقاع */
    #[Test]
    public function whatever_a_person_asks_of_a_reading_and_does_not_get_is_said(): void
    {
        $codes = [];
        foreach (self::files('Runs') as $file) $codes = [...$codes, ...self::toldBy($file, ['RunRefused'])];
        // يقوله السببُ الذي معه، وأسماءُ ما في الجملة ليست رموزاً
        $codes = array_values(array_diff(array_unique($codes), ['not_now', 'why', 'day', 'minutes', 'kind', 'none', 'source_of_no_company']));
        self::assertGreaterThan(8, count($codes));
        foreach ($codes as $code) self::assertTrue(Said::has('problems', $code) || Said::has('asked', $code), "لا جملةَ للرمز {$code}");
        foreach (['before_its_history' => ['day' => '2026-03-21'], 'too_often' => ['minutes' => 10], 'too_seldom' => ['minutes' => 44_640]] as $code => $with) {
            self::assertDoesNotMatchRegularExpression('/:\w|[a-z]/', (new RunRefused($code, $with))->getMessage());
        }
        self::assertSame(Said::why('source_of_no_company'), (new RunRefused('not_now', ['why' => 'source_of_no_company']))->getMessage());
    }

    /** لماذا تقف قراءةٌ أو تنقص: من يحملها، ومن يوقفها، وما يقوله من يسأل المزوّد */
    #[Test]
    public function whatever_halts_a_reading_or_ends_it_is_said(): void
    {
        $codes = [Gone::NOT_BELIEVED, Gone::NOT_KNOWN, RunDesk::BY_A_PERSON, MayRead::OFF, MayRead::STOPPED, 'brought_by_hand', 'source_of_no_company', 'source_held_back', 'its_holder_does_not_read', 'numbers_not_there', 'costs_without_a_price',
            ...array_map(static fn (string $state): string => "state_{$state}", array_values(array_diff(ConnectAccount::STATES, [ConnectAccount::ACTIVE])))];
        foreach (self::files('*') as $file) {
            $codes = [...$codes, ...self::toldBy($file, ['over', 'halt'])];
            // ما لم نسأله نحن يصير وحدَه سببَ وقوف القراءة. وما عداه يُحفظ بجانب سببه الأعمّ
            preg_match_all("/Refused::NOT_ASKED, '([a-z][a-z_]+[a-z])'/", (string) file_get_contents($file), $found);
            $codes = [...$codes, ...$found[1]];
        }
        // أوّلُ كلمةٍ يُكمَل من حال الحساب ليس رمزاً
        $codes = array_values(array_diff(array_unique($codes), ['why', 'state_']));
        self::assertGreaterThan(40, count($codes));
        foreach ([...$codes, ...self::constantsOf(Refused::class), ...array_filter(self::constantsOf(AddressRefused::class), static fn (string $one): bool => $one !== AddressRefused::DOES_NOT_RESOLVE)] as $code) {
            if (Said::why($code) === Said::why('a_code_nobody_wrote')) $without[] = $code;
        }
        self::assertSame([], $without ?? [], 'أسبابٌ بلا جملة');
        // والأدقُّ يتكلّم قبل الأعمّ
        self::assertSame(Said::why('page_repeats'), Said::why(Refused::NOT_AN_ANSWER, 'page_repeats'));
        self::assertSame(Said::why(Refused::NOT_AN_ANSWER), Said::why(Refused::NOT_AN_ANSWER, 'a_code_nobody_wrote'));
    }

    /** ما يصير من رسالة: لماذا رُدّت عند الباب، ولماذا لم يُعمل بها أو تُركت، وما جاءت به */
    #[Test]
    public function whatever_becomes_of_a_message_is_said(): void
    {
        $written = implode('', array_map(static fn (string $file): string => (string) file_get_contents($file), [...self::files('Hooks'), app_path('Support/Connect/Life/HookDesk.php')]));
        preg_match_all("/(?:'why' => |tryAgain\\(\\\$one, |shut\\(\\\$\\w+, |Refused::NOT_\\w+, |=> )'([a-z]+_[a-z_]+)'/", $written, $found);
        $codes = array_values(array_unique($found[1]));
        foreach (['kind_not_read', 'of_another_source', 'key_missing', 'source_taken_away', 'door_is_closed', 'waited_too_long', 'turned_off', 'broke_off_again', 'it_failed', 'another_row', 'message_reads_otherwise', 'not_there'] as $code) self::assertContains($code, $codes, 'يُقرأ من الشيفرة');
        foreach ([...$codes, ...ConnectHookRefusal::WHY] as $code) if (Said::why($code) === Said::why('a_code_nobody_wrote')) $without[] = $code;
        self::assertSame([], $without ?? [], 'أسبابٌ بلا جملة');

        preg_match_all("/'([a-z_]+)' => (?:\\\$taken->|count\\(\\\$aside|\\\$page->rows|1\\])/", $written, $came);
        self::assertEqualsCanonicalizing(array_keys(Said::all()['came']), array_unique($came[1]), 'ولا كلمةَ بلا من يقولها');
    }

    /** كيف حالُ حساب، ولماذا، والخطوةُ التالية: تُقرأ من حيث تُستنتج */
    #[Test]
    public function how_an_account_is_and_what_comes_next_is_said(): void
    {
        foreach (AccountState::STATES as $code) self::assertSaid('health', $code);
        foreach (Covered::STATES as $code) self::assertSaid('covered', $code);
        foreach (AccountState::OF_THE_ACCOUNT as $code) self::assertSaid('next', $code);

        $concluded = new ReflectionMethod(AccountHealth::class, 'concluded');
        $its = implode('', array_slice(file((string) $concluded->getFileName()) ?: [], $concluded->getStartLine() - 1, $concluded->getEndLine() - $concluded->getStartLine() + 1));
        preg_match_all("/'([a-z][a-z_]+[a-z])'(?!\])/", $its, $found);
        $codes = array_values(array_unique($found[1]));
        self::assertGreaterThan(15, count($codes));
        foreach ($codes as $code) self::assertTrue(Said::has('why', $code) || Said::has('next', $code), "لا جملةَ للرمز {$code}");
    }

    /** ما تقوله الشاشاتُ فوق ذلك: المجالات، والخطوات، وما ينقص، وزرُّ كلِّ خطوةٍ تالية */
    #[Test]
    public function whatever_the_screens_name_is_said(): void
    {
        $keysIn = static function (string $file): array {
            preg_match_all("/^\\s+'([a-z_]+)' => (?:\\\$server === null \\? null : )?\\[/m", (string) file_get_contents(app_path("Support/Connect/Shown/{$file}.php")), $found);

            return $found[1];
        };
        self::assertCount(8, $keysIn('Steps'));
        self::assertCount(5, $keysIn('BeforeItGoesOn'));

        foreach ([
            'area' => [...ManifestCheck::AREAS, 'file', 'other'], 'new_by' => ManifestCheck::BY, 'budget' => [ConnectBudget::PROPOSED, ConnectBudget::APPROVED, ConnectBudget::REFUSED, ConnectBudget::ENDED],
            'connected' => [Connected::NOT_HERE, Connected::BY_FILE, Connected::ENDED], 'missing' => [Covered::NEVER, Covered::HOLES, Covered::LATE, Covered::HALTED, 'kept_aside'], 'before' => $keysIn('BeforeItGoesOn'),
            'steps' => [...$keysIn('Steps'), ...array_map(static fn (string $one): string => "{$one}_open", $keysIn('Steps')), ...array_map(static fn (string $one): string => "{$one}_done", $keysIn('Steps')), 'whose_done_in_part', 'chosen_done_in_part', 'chosen_done_elsewhere'],
            'go' => array_values(array_diff(array_keys(Said::all()['next']), ['wait'])),
        ] as $group => $codes) {
            self::assertNotEmpty($codes, $group);
            foreach ($codes as $code) self::assertSaid($group, $code);
        }
        // وما كُتب ولا يقوله أحدٌ يُحذف
        self::assertSame([], array_diff(array_keys(Said::all()['go']), array_keys(Said::all()['next'])));
        self::assertSame([], array_diff(array_keys(Said::all()['before']), $keysIn('BeforeItGoesOn')));
    }

    #[Test]
    public function every_sentence_is_arabic_and_stands_in_one_place(): void
    {
        foreach (Said::all() as $group => $words) {
            foreach ($words as $code => $said) {
                self::assertMatchesRegularExpression('/\p{Arabic}/u', $said, "{$group}.{$code}");
                self::assertDoesNotMatchRegularExpression('/[a-z]{3,}_[a-z]+/', $said, "{$group}.{$code}");
            }
        }
        // ما في الاثنين معاً يقول الشيءَ نفسَه أو يُقال بحسب مكانه؛ وما ليس فيهما يُقال إنّ لا جملةَ له، لا رمزُه
        self::assertSame(Said::all()['why']['other'], Said::why('a_code_nobody_wrote'));
        self::assertSame(['', 'shop'], [Said::why(null), Said::field('setting_unfit:shop')]);
        self::assertSame(Said::all()['problems']['setting_unfit'], Said::problem('setting_unfit:shop'));
    }

    /** @return list<string> */
    private static function files(string $folder): array
    {
        return [...glob(app_path("Support/Connect/{$folder}/*.php")) ?: [], ...($folder === '*' ? glob(app_path('Support/Connect/*/*/*.php')) ?: [] : [])];
    }

    private static function assertSaid(string $group, string $code): void
    {
        self::assertTrue(Said::has($group, $code), "لا جملةَ للرمز {$group}.{$code} في resources/data/connect_words.php");
    }

    /** @return list<string> */
    private static function constantsOf(string $class): array
    {
        return array_values(array_filter((new ReflectionClass($class))->getConstants(), static fn (mixed $one): bool => is_string($one) && preg_match('/^[a-z_]+$/', $one) === 1));
    }

    /**
     * الكلماتُ المكتوبةُ بين قوسي نداء، أيّاً كان ما يُختار به بينها.
     *
     * @param  list<string>  $calls
     * @return list<string>
     */
    private static function toldBy(string $file, array $calls): array
    {
        $tokens = array_values(array_filter(token_get_all((string) file_get_contents($file)), static fn (mixed $one): bool => ! is_array($one) || ! in_array($one[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $codes = [];
        foreach ($tokens as $at => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || ! in_array($token[1], $calls, true) || ($tokens[$at + 1] ?? null) !== '(') continue;
            for ($depth = 0, $i = $at + 1; isset($tokens[$i]); $i++) {
                $depth += match ($tokens[$i]) {
                    '(' => 1, ')' => -1, default => 0,
                };
                if ($depth === 0) break;
                $code = is_array($tokens[$i]) && in_array($tokens[$i][0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) ? explode(':', trim($tokens[$i][1], '\'"'))[0] : '';
                if (preg_match('/^[a-z][a-z_]+$/D', $code) === 1) $codes[] = $code;
            }
        }

        return $codes;
    }
}
