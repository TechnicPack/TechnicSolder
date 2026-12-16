<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

final class TrustedProxiesTest extends TestCase
{
    private const TEST_PATH = '/_test/trusted-proxies';
    private const TEST_URL = 'http://solder.local' . self::TEST_PATH;
    private const TEST_HTTPS_URL = 'https://solder.local' . self::TEST_PATH;

    protected function setUp(): void
    {
        parent::setUp();

        SymfonyRequest::setTrustedProxies([], 0);

        Route::get(self::TEST_PATH, static fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
            'port' => $request->getPort(),
            'url' => url('/check'),
        ]));
    }

    protected function tearDown(): void
    {
        SymfonyRequest::setTrustedProxies([], 0);

        parent::tearDown();
    }

    #[DataProvider('ipAndHttpsProvider')]
    public function test_forwarded_ip_and_https_handling(
        ?string $proxiesConfig,
        string $remoteAddr,
        ?string $forwardedFor,
        string $expectedIp,
        bool $expectedSecure,
    ): void {
        config(['trustedproxy.proxies' => $proxiesConfig]);

        $headers = [
            'X-Forwarded-Proto' => 'https',
        ];

        if ($forwardedFor !== null) {
            $headers['X-Forwarded-For'] = $forwardedFor;
        }

        $this->withServerVariables([
            'REMOTE_ADDR' => $remoteAddr,
        ])->get(self::TEST_URL, $headers)->assertOk()->assertJson([
            'ip' => $expectedIp,
            'secure' => $expectedSecure,
        ], strict: true);
    }

    /**
     * @return array<string, array{
     *     proxiesConfig: ?string,
     *     remoteAddr: string,
     *     forwardedFor: ?string,
     *     expectedIp: string,
     *     expectedSecure: bool
     * }>
     */
    public static function ipAndHttpsProvider(): array
    {
        return [
            'null config ignores forwarded headers' => [
                'proxiesConfig' => null,
                'remoteAddr' => '10.89.0.1',
                'forwardedFor' => '203.0.113.10',
                'expectedIp' => '10.89.0.1',
                'expectedSecure' => false,
            ],
            'empty string config ignores forwarded headers' => [
                'proxiesConfig' => '',
                'remoteAddr' => '10.89.0.1',
                'forwardedFor' => '203.0.113.10',
                'expectedIp' => '10.89.0.1',
                'expectedSecure' => false,
            ],
            'whitespace-only config ignores forwarded headers' => [
                'proxiesConfig' => '   ',
                'remoteAddr' => '10.89.0.1',
                'forwardedFor' => '203.0.113.10',
                'expectedIp' => '10.89.0.1',
                'expectedSecure' => false,
            ],
            'comma-separated list with CIDR honors forwarded headers' => [
                'proxiesConfig' => '192.0.2.1, 10.89.0.0/16',
                'remoteAddr' => '10.89.0.42',
                'forwardedFor' => '203.0.113.10',
                'expectedIp' => '203.0.113.10',
                'expectedSecure' => true,
            ],
            'comma-separated list ignores empty entries and trailing commas' => [
                'proxiesConfig' => '192.0.2.1, , 10.89.0.0/16,',
                'remoteAddr' => '10.89.0.42',
                'forwardedFor' => '203.0.113.10',
                'expectedIp' => '203.0.113.10',
                'expectedSecure' => true,
            ],
            'untrusted source is ignored when proxies are configured' => [
                'proxiesConfig' => '192.0.2.1, 10.89.0.0/16',
                'remoteAddr' => '198.51.100.5',
                'forwardedFor' => '203.0.113.10',
                'expectedIp' => '198.51.100.5',
                'expectedSecure' => false,
            ],
            'wildcard proxy honors forwarded headers' => [
                'proxiesConfig' => '*',
                'remoteAddr' => '198.51.100.5',
                'forwardedFor' => '203.0.113.10',
                'expectedIp' => '203.0.113.10',
                'expectedSecure' => true,
            ],
            'wildcard proxy picks rightmost untrusted IP on spoofed X-Forwarded-For' => [
                'proxiesConfig' => '*',
                'remoteAddr' => '198.51.100.5',
                'forwardedFor' => '1.2.3.4, 203.0.113.10',
                'expectedIp' => '203.0.113.10',
                'expectedSecure' => true,
            ],
            'spoofed X-Forwarded-For picks rightmost untrusted IP' => [
                'proxiesConfig' => '192.0.2.1, 10.89.0.0/16',
                'remoteAddr' => '10.89.0.42',
                'forwardedFor' => '1.2.3.4, 203.0.113.10',
                'expectedIp' => '203.0.113.10',
                'expectedSecure' => true,
            ],
            'spoofed X-Forwarded-For skips multiple trusted proxies in chain' => [
                'proxiesConfig' => '192.0.2.1, 10.89.0.0/16',
                'remoteAddr' => '10.89.0.42',
                'forwardedFor' => '1.2.3.4, 203.0.113.10, 192.0.2.1',
                'expectedIp' => '203.0.113.10',
                'expectedSecure' => true,
            ],
            'IPv6 CIDR proxy honors IPv6 forwarded client IP' => [
                'proxiesConfig' => 'fd00::/8',
                'remoteAddr' => 'fd00::1',
                'forwardedFor' => '2001:db8::1',
                'expectedIp' => '2001:db8::1',
                'expectedSecure' => true,
            ],
            'empty X-Forwarded-For falls back to remote address' => [
                'proxiesConfig' => '10.89.0.0/16',
                'remoteAddr' => '10.89.0.42',
                'forwardedFor' => '',
                'expectedIp' => '10.89.0.42',
                'expectedSecure' => true,
            ],
            'missing X-Forwarded-For falls back to remote address' => [
                'proxiesConfig' => '10.89.0.0/16',
                'remoteAddr' => '10.89.0.42',
                'forwardedFor' => null,
                'expectedIp' => '10.89.0.42',
                'expectedSecure' => true,
            ],
        ];
    }

    public function test_forwarded_host_and_port_are_honored_for_trusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '10.89.0.0/16']);

        $this->withServerVariables([
            'REMOTE_ADDR' => '10.89.0.42',
        ])->get(self::TEST_URL, [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'app.example.com',
            'X-Forwarded-Port' => '8443',
        ])->assertOk()->assertJson([
            'secure' => true,
            'host' => 'app.example.com',
            'port' => 8443,
            'url' => 'https://app.example.com:8443/check',
        ], strict: true);
    }

    public function test_forwarded_host_with_embedded_port_is_honored_for_trusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '10.89.0.0/16']);

        $this->withServerVariables([
            'REMOTE_ADDR' => '10.89.0.42',
        ])->get(self::TEST_URL, [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'app.example.com:8443',
        ])->assertOk()->assertJson([
            'secure' => true,
            'host' => 'app.example.com',
            'port' => 8443,
            'url' => 'https://app.example.com:8443/check',
        ], strict: true);
    }

    public function test_forwarded_https_without_port_uses_standard_port(): void
    {
        config(['trustedproxy.proxies' => '10.89.0.0/16']);

        $this->withServerVariables([
            'REMOTE_ADDR' => '10.89.0.42',
        ])->get(self::TEST_URL, [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'app.example.com',
        ])->assertOk()->assertJson([
            'secure' => true,
            'host' => 'app.example.com',
            'port' => 443,
            'url' => 'https://app.example.com/check',
        ], strict: true);
    }

    public function test_forwarded_http_proto_overrides_https_request_for_trusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '10.89.0.0/16']);

        $this->withServerVariables([
            'REMOTE_ADDR' => '10.89.0.42',
        ])->get(self::TEST_HTTPS_URL, [
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Host' => 'app.example.com',
        ])->assertOk()->assertJson([
            'secure' => false,
            'host' => 'app.example.com',
            'port' => 80,
            'url' => 'http://app.example.com/check',
        ], strict: true);
    }

    public function test_forwarded_host_and_port_are_ignored_for_untrusted_proxy(): void
    {
        config(['trustedproxy.proxies' => '10.89.0.0/16']);

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.5',
        ])->get(self::TEST_URL, [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'evil.example.com',
            'X-Forwarded-Port' => '8443',
        ])->assertOk()->assertJson([
            'secure' => false,
            'host' => 'solder.local',
            'port' => 80,
            'url' => 'http://solder.local/check',
        ], strict: true);
    }
}
