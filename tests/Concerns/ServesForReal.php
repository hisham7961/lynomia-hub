<?php

namespace Tests\Concerns;

use Illuminate\Filesystem\Filesystem;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PHPUnit\Framework\Attributes\After;

/**
 * خادمٌ حقيقيٌّ على هذا الجهاز لزمن اختبارٍ واحد: `Http::fake` يستبدل النقلَ نفسَه، فلا يُرى به أين يذهب الاتصال
 * ولا أيَّ شهادةٍ يقبل. يكتب كلَّ ما يصله في سجلٍّ يُقرأ بـ`heard()`.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Support/AnswersOverHttp.php و Feature/Odoo/PrivateCertificateTest.php
 */
trait ServesForReal
{
    /** @var array<int, array{0: resource, 1: string}> المنفذ ⇒ العمليّةُ وسجلُّها */
    private array $realServers = [];

    private string $realFolder = '';

    /**
     * يجيب كلَّ طلبٍ بهذا الجسم، بلا تشفيرٍ أو بهذه الشهادة.
     *
     * @param  array{0: OpenSSLCertificate, 1: OpenSSLAsymmetricKey}|null  $tls
     * @param  string  $head  سطرُ الحال وما يليه من ترويسات
     * @return int المنفذ
     */
    private function serving(string $body, ?array $tls = null, string $head = 'HTTP/1.1 200 OK'): int
    {
        $name = $this->realFolder() . '/' . bin2hex(random_bytes(4));
        if ($tls !== null) {
            openssl_pkey_export($tls[1], $private);
            file_put_contents($name . '.pem', $this->pem($tls[0]) . $private);
        }
        touch($name . '.log');
        touch($name . '.log.sent');
        file_put_contents($name . '.answer', $head . "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
        file_put_contents($name . '.php', '<?php
            [$cert, $log, $answer] = [$argv[1], $argv[2], file_get_contents($argv[3])];
            $context = stream_context_create($cert === "-" ? [] : ["ssl" => ["local_cert" => $cert]]);
            $server = stream_socket_server("tcp://127.0.0.1:0", $code, $why, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
            echo substr(strrchr(stream_socket_get_name($server, false), ":"), 1), "\n";
            while (($one = @stream_socket_accept($server, 60)) !== false) {
                if ($cert === "-" || @stream_socket_enable_crypto($one, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
                    stream_set_timeout($one, 5);
                    $all = "";
                    while (($more = fread($one, 8192)) !== false && $more !== "") {
                        $all .= $more;
                        [$h, $b] = explode("\r\n\r\n", $all, 2) + [1 => null];
                        if ($b !== null && strlen($b) >= (preg_match("/content-length: *(\d+)/i", $h, $m) ? (int) $m[1] : 0)) break;
                    }
                    if ($all !== "") {
                        file_put_contents($log, $all . "\n=====\n", FILE_APPEND);
                        for ($sent = 0; $sent < strlen($answer) && ($n = @fwrite($one, substr($answer, $sent, 65536))) > 0; $sent += $n);
                        file_put_contents($log . ".sent", $sent);
                    }
                }
                fclose($one);
            }');
        $process = proc_open([PHP_BINARY, $name . '.php', $tls === null ? '-' : $name . '.pem', $name . '.log', $name . '.answer'],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($process);
        $port = (int) fgets($pipes[1]);
        $this->assertGreaterThan(0, $port, 'لم يبدأ خادمُ هذا الاختبار');
        $this->realServers[$port] = [$process, $name . '.log'];

        return $port;
    }

    /** ما وصل هذا الخادمَ بعد المصافحة */
    private function heard(int $port): string
    {
        return (string) file_get_contents($this->realServers[$port][1]);
    }

    /** كم بايتاً أُرسل من آخر جوابٍ قبل أن يُغلق السائلُ الاتصال */
    private function sent(int $port): int
    {
        for ($i = 0; $i < 100 && ($n = (string) file_get_contents($this->realServers[$port][1] . '.sent')) === ''; $i++) usleep(50_000);

        return (int) $n;
    }

    private function pem(OpenSSLCertificate $certificate): string
    {
        openssl_x509_export($certificate, $pem);

        return (string) $pem;
    }

    /** سلطةُ شهاداتٍ خاصة بشركة @return array{0: OpenSSLCertificate, 1: OpenSSLAsymmetricKey} */
    private function authority(string $name = 'Company authority'): array
    {
        return $this->made($name, "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign");
    }

    /** @return array{0: OpenSSLCertificate, 1: OpenSSLAsymmetricKey} */
    private function certificate(string $host, OpenSSLCertificate $by, OpenSSLAsymmetricKey $with, int $days = 30): array
    {
        return $this->made($host, "basicConstraints=CA:FALSE\nsubjectAltName=DNS:" . $host, $by, $with, $days);
    }

    /** @return array{0: OpenSSLCertificate, 1: OpenSSLAsymmetricKey} */
    private function made(string $name, string $extensions, ?OpenSSLCertificate $by = null, ?OpenSSLAsymmetricKey $with = null, int $days = 30): array
    {
        $settings = $this->realFolder() . '/' . bin2hex(random_bytes(4)) . '.cnf';
        file_put_contents($settings, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\n{$extensions}\n");
        $options = ['config' => $settings, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'x509_extensions' => 'v3'];
        $key = openssl_pkey_new($options);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $request = openssl_csr_new(['commonName' => $name], $key, $options);
        $certificate = openssl_csr_sign($request, $by, $with ?? $key, $days, $options, random_int(1, PHP_INT_MAX));
        $this->assertInstanceOf(OpenSSLCertificate::class, $certificate);

        return [$certificate, $key];
    }

    private function realFolder(): string
    {
        if ($this->realFolder === '') {
            $this->realFolder = sys_get_temp_dir() . '/hub-serves-' . bin2hex(random_bytes(6));
            mkdir($this->realFolder, 0700);
        }

        return $this->realFolder;
    }

    #[After]
    protected function stopRealServers(): void
    {
        foreach ($this->realServers as [$process]) {
            proc_terminate($process, 9);
            proc_close($process);
        }
        $this->realServers = [];
        if ($this->realFolder !== '') (new Filesystem())->deleteDirectory($this->realFolder);
        $this->realFolder = '';
    }
}
