<?php

namespace Tests\Feature\Connect;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * عميلٌ واحدٌ للمزوّدين، واثنان يستعملانه، ولا أحدَ خارج المحرّك يحمل سؤالاً إليه أو يسمّي سرّاً.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Architecture/{ConnectReachesOnlyThroughTheGateTest,NothingOfWhatIsConnectedIsChangedTest}.php
 */
class ConnectReachesOnlyThroughTheGateTest extends TestCase
{
    #[Test]
    public function only_one_file_can_reach_out(): void
    {
        $found = [];

        foreach (self::files(['Support/Connect', 'Support/Fabric']) as $path => $code) {
            if (preg_match('/\b(?:Http::|Guzzle|curl_|fsockopen|stream_socket_client|stream_context_create|SoapClient|PublicRequest|ssh2_|ftp_|proc_open|shell_exec|popen|file_get_contents\(\s*[\'"]https?:)/', $code) === 1) {
                $found[] = $path;
            }
        }

        self::assertSame(['Support/Connect/Way/Line.php'], $found);
    }

    #[Test]
    public function the_line_is_held_by_the_gate_and_by_the_exchange_of_rights(): void
    {
        $holds = [];

        foreach (self::files(['']) as $path => $code) {
            if (preg_match('/\bLine \$|Way\\\\Line\b|\bLine::class/', $code) === 1 && str_contains($path, 'Connect')) {
                $holds[] = $path;
            }
        }

        self::assertSame(['Support/Connect/Way/Gate.php', 'Support/Connect/Way/Signing.php'], $holds);
    }

    #[Test]
    public function a_right_is_exchanged_by_the_gate_alone(): void
    {
        $asks = [];

        foreach (self::files(['Support/Connect']) as $path => $code) {
            if (preg_match('/signing->(?:exchange|on)\(/', $code) === 1) {
                $asks[] = $path;
            }
        }

        self::assertSame(['Support/Connect/Way/Gate.php'], $asks);
    }

    /** شاشةٌ أو أداةٌ أو مهمّةٌ تطلب قراءة، ولا تسمّي البوّابةَ ولا القارئَ ولا سرّاً. */
    #[Test]
    public function no_page_no_tool_and_no_command_names_a_secret_or_the_way_out(): void
    {
        $wrong = [];

        foreach (self::files(['']) as $path => $code) {
            if (str_starts_with($path, 'Support/Connect/') || str_starts_with($path, 'Models/Connect/') || $path === 'Providers/ConnectServiceProvider.php') {
                continue;
            }

            if (preg_match('/AsksAProvider|ReadsASource|FetchesWhatWasMade|Connect\\\\(?:Way|Reading)\\\\|\bConnectSecret\b/', $code, $met) === 1) {
                $wrong[] = "{$path}: {$met[0]}";
            }
        }

        self::assertSame([], $wrong);
    }

    #[Test]
    public function what_changes_something_is_nowhere_in_the_words_of_the_connectors(): void
    {
        foreach (self::files(['Support/Connect']) as $path => $code) {
            self::assertDoesNotMatchRegularExpression('/->(?:put|patch|delete)\(\s*[\'"]https?:/i', $code, $path);
        }

        $files = glob(dirname(__DIR__, 3).'/resources/connect/*.php') ?: [];
        self::assertGreaterThan(50, count($files));

        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('/\bmutation\b\s*[({\w]|\'(?:PUT|PATCH|DELETE)\'/i', (string) file_get_contents($file), basename($file));
        }
    }

    /**
     * @param  list<string>  $folders
     * @return array<string, string> بلا تعليقات
     */
    private static function files(array $folders): array
    {
        $app = dirname(__DIR__, 3).'/app';
        $files = [];

        foreach ((new Finder)->files()->name('*.php')->in(array_map(static fn (string $one): string => rtrim("{$app}/{$one}", '/'), $folders)) as $file) {
            $path = substr($file->getPathname(), strlen($app) + 1);
            $files[$path] = (string) preg_replace('~/\*[\s\S]*?\*/|^\s*//[^\n]*$~m', '', $file->getContents());
        }

        ksort($files);

        return $files;
    }
}
