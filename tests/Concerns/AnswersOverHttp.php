<?php

namespace Tests\Concerns;

use PHPUnit\Framework\Attributes\After;

/**
 * خادمٌ حقيقيٌّ على هذا الجهاز لمدّة اختبارٍ واحد: بدائلُ العميل تحلّ محلَّ النقل، فلا يُرى بها أين يذهب الاتصالُ ولا متى
 * يُغلق.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/AnswersOverHttp.php
 */
trait AnswersOverHttp
{
    private array $servers = [];

    private function serverSaying(string $php): int
    {
        return $this->program($php, isServer: true);
    }

    private function program(string $php, bool $isServer = false): int
    {
        $folder = sys_get_temp_dir().'/answers-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($free);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        file_put_contents($folder.'/router.php', '<?php '.str_replace('%PORT%', (string) $port, $php));

        $process = proc_open(
            $isServer ? [PHP_BINARY, '-S', "127.0.0.1:{$port}", $folder.'/router.php'] : [PHP_BINARY, $folder.'/router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->servers[] = ['process' => $process, 'folder' => $folder];

        for ($try = 0; $try < 100; $try++) {
            if (($socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.1)) !== false) {
                fclose($socket);

                return $port;
            }

            usleep(20_000);
        }

        self::fail('the server of this test did not start');
    }

    #[After]
    protected function stopTheServers(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server['process'], 9);
            proc_close($server['process']);
            array_map(unlink(...), glob($server['folder'].'/*') ?: []);
            rmdir($server['folder']);
        }

        $this->servers = [];
    }
}
