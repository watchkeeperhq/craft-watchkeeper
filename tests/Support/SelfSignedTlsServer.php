<?php

declare(strict_types=1);

namespace watchkeeperhq\watchkeeper\tests\Support;

use RuntimeException;

class SelfSignedTlsServer
{
    /**
     * @param resource $process
     */
    private function __construct(
        public readonly int $port,
        private readonly string $directory,
        private $process,
    ) {
    }

    public static function start(): self
    {
        $port = DashboardStub::freePort();
        $directory = sys_get_temp_dir() . '/watchkeeper-tls-' . bin2hex(random_bytes(8));

        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot create the TLS server directory.');
        }

        file_put_contents("{$directory}/server.pem", self::selfSignedPem());

        $process = proc_open(
            [PHP_BINARY, '-d', 'pcov.enabled=0', __DIR__ . '/tls-stub-server.php', (string) $port, "{$directory}/server.pem", "{$directory}/requests.log"],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start the TLS server.');
        }

        $server = new self($port, $directory, $process);

        if (! DashboardStub::waitForPort($port)) {
            $server->stop();

            throw new RuntimeException('The TLS server did not start.');
        }

        return $server;
    }

    /**
     * @return list<string>
     */
    public function requestLines(): array
    {
        $log = "{$this->directory}/requests.log";

        return is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);

        foreach (glob("{$this->directory}/*") ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private static function selfSignedPem(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        if ($key === false) {
            throw new RuntimeException('Cannot create a key.');
        }

        $requestKey = $key;
        $request = openssl_csr_new(['commonName' => '127.0.0.1'], $requestKey, ['digest_alg' => 'sha256']);
        $certificate = $request instanceof \OpenSSLCertificateSigningRequest ? openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']) : false;
        $certificatePem = '';
        $keyPem = '';

        if ($certificate === false || ! openssl_x509_export($certificate, $certificatePem) || ! openssl_pkey_export($key, $keyPem) || ! is_string($certificatePem) || ! is_string($keyPem)) {
            throw new RuntimeException('Cannot create a self-signed certificate.');
        }

        return $certificatePem . $keyPem;
    }
}
