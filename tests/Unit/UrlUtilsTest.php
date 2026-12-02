<?php

namespace Tests\Unit;

use App\Libraries\UrlUtils;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class UrlUtilsTest extends TestCase
{
    public function test_get_remote_md5(): void
    {
        $mockHandler = HandlerStack::create(
            new MockHandler([
                new Response(200, [], 'test'),
            ])
        );

        $json = UrlUtils::get_remote_md5('https://test.invalid/test', $mockHandler);
        $this->assertTrue(is_array($json));

        $this->assertArrayHasKey('success', $json);
        $this->assertTrue($json['success']);
        $this->assertArrayHasKey('md5', $json);
        $this->assertEquals('098f6bcd4621d373cade4e832627b4f6', $json['md5']);
        $this->assertArrayHasKey('filesize', $json);
        $this->assertEquals('4', $json['filesize']);
    }

    public function test_get_remote_md5_non_200(): void
    {
        $mockHandler = HandlerStack::create(
            new MockHandler([
                new Response(404),
            ])
        );

        $json = UrlUtils::get_remote_md5('https://test.invalid/404', $mockHandler);
        $this->assertTrue(is_array($json));

        $this->assertArrayHasKey('success', $json);
        $this->assertFalse($json['success']);
        $this->assertArrayHasKey('message', $json);
        $this->assertEquals('Expected status code 200, got 404', $json['message']);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function connectExceptionProvider(): array
    {
        return [
            'dns resolution failure' => [
                6,
                'Could not resolve hostname. Verify that SOLDER_REPO_LOCATION points to a valid domain.',
            ],
            'connection refused' => [
                7,
                'Connection refused by the remote server. Ensure it is running and accessible from the Solder host.',
            ],
            'connection timeout' => [
                28,
                'Connection timed out. Consider increasing SOLDER_MD5_CONNECT_TIMEOUT or SOLDER_MD5_FILE_TIMEOUT.',
            ],
            'unknown curl error' => [
                99,
                'Network error (cURL error 99). Check connectivity to the remote server.',
            ],
        ];
    }

    #[DataProvider('connectExceptionProvider')]
    public function test_get_remote_md5_connect_exception(int $errno, string $expectedMessage): void
    {
        $request = new Request('GET', 'https://test.invalid/test');
        $exception = new ConnectException("cURL error {$errno}", $request);

        $mockHandler = HandlerStack::create(function ($request, $options) use ($exception, $errno) {
            $options['on_stats'](new TransferStats($request, null, 0, $errno));

            return Create::rejectionFor($exception);
        });

        $json = UrlUtils::get_remote_md5('https://test.invalid/test', $mockHandler);

        $this->assertIsArray($json);
        $this->assertArrayHasKey('success', $json);
        $this->assertFalse($json['success']);
        $this->assertArrayHasKey('message', $json);
        $this->assertEquals($expectedMessage, $json['message']);
    }

    /**
     * @return array<string, array{GuzzleException}>
     */
    public static function timeoutExceptionProvider(): array
    {
        $request = new Request('GET', 'https://test.invalid/test');

        return [
            'connection establishment' => [new ConnectTimeoutException('Timed out', $request)],
            'waiting for headers' => [new NetworkTimeoutException('Timed out', $request)],
            'response transfer' => [new ResponseTimeoutException('Timed out', $request, new Response(200))],
        ];
    }

    #[DataProvider('timeoutExceptionProvider')]
    public function test_get_remote_md5_timeout(GuzzleException $exception): void
    {
        $handler = HandlerStack::create(new MockHandler([$exception]));

        $result = UrlUtils::get_remote_md5('https://test.invalid/test', $handler);

        $this->assertSame([
            'success' => false,
            'message' => 'Connection timed out. Consider increasing SOLDER_MD5_CONNECT_TIMEOUT or SOLDER_MD5_FILE_TIMEOUT.',
        ], $result);
    }

    public function test_get_remote_md5_rejects_failed_body_reads(): void
    {
        $body = FnStream::decorate(Utils::streamFor('partial'), [
            'read' => static function (int $length): string {
                throw new RuntimeException('Response body ended before Content-Length');
            },
        ]);
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));

        $result = UrlUtils::get_remote_md5('https://test.invalid/test', $handler);

        $this->assertSame([
            'success' => false,
            'message' => 'Response body ended before Content-Length',
        ], $result);
    }
}
