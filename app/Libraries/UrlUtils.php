<?php

namespace App\Libraries;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class UrlUtils
{
    private const USER_AGENT = 'Mozilla/5.0 TechnicSolder/0.7 (+https://github.com/TechnicPack/TechnicSolder)';

    private const MAX_REDIRECTS = 5;

    private const DEFAULT_CONNECT_TIMEOUT = 5;

    private const DEFAULT_TOTAL_TIMEOUT = 15;

    public static function getGuzzleClient(?HandlerStack $handler = null): Client
    {
        $configConnectTimeout = config('solder.md5_connect_timeout');
        $configTotalTimeout = config('solder.md5_file_timeout');

        $options = [
            // Disable HTTP errors (4xx, 5xx) raising exceptions
            'http_errors' => false,
            // Set maximum redirects
            'allow_redirects' => [
                'max' => self::MAX_REDIRECTS,
            ],
            // Set connection timeout
            'connect_timeout' => is_int($configConnectTimeout) ? $configConnectTimeout : self::DEFAULT_CONNECT_TIMEOUT,
            // Set total timeout
            'timeout' => is_int($configTotalTimeout) ? $configTotalTimeout : self::DEFAULT_TOTAL_TIMEOUT,
        ];

        if (! is_null($handler)) {
            $options['handler'] = $handler;
        }

        return new Client($options);
    }

    /**
     * Uses Guzzle to get URL contents and returns hash
     *
     * @param  string  $url  Url Location
     */
    public static function get_remote_md5(string $url, ?HandlerStack $handler = null): array
    {
        // We need to return:
        // - success => true
        // - md5 => md5 hash string
        // - filesize => filesize (in bytes)
        // If it fails, we return
        // - success => false
        // - message => exception message (string) $e->getMessage()
        // And we log the error to the laravel error log

        $client = self::getGuzzleClient($handler);
        $handlerError = 0;

        try {
            $response = $client->get($url, [
                'headers' => [
                    'User-Agent' => self::USER_AGENT,
                ],
                'stream' => true,
                'on_stats' => function (TransferStats $stats) use (&$handlerError): void {
                    $error = $stats->getHandlerErrorData();
                    $handlerError = is_int($error) ? $error : 0;
                },
            ]);

            if ($response->getStatusCode() !== 200) {
                return [
                    'success' => false,
                    'message' => 'Expected status code 200, got '.$response->getStatusCode(),
                ];
            }

            $body = $response->getBody();

            $ctx = hash_init('md5');
            $filesize = 0;

            while (! $body->eof()) {
                // Read in 64 KB chunks
                $buffer = $body->read(64 * 1024);
                $filesize += strlen($buffer);
                hash_update($ctx, $buffer);
            }

            $hash = hash_final($ctx);

            return [
                'success' => true,
                'md5' => $hash,
                'filesize' => $filesize,
            ];
        } catch (NetworkException|ResponseTimeoutException $e) {
            $errno = $e instanceof ConnectTimeoutException
                || $e instanceof NetworkTimeoutException
                || $e instanceof ResponseTimeoutException ? 28 : $handlerError;

            $hint = match ($errno) {
                6 => 'Could not resolve hostname. Verify that SOLDER_REPO_LOCATION points to a valid domain.',
                7 => 'Connection refused by the remote server. Ensure it is running and accessible from the Solder host.',
                28 => 'Connection timed out. Consider increasing SOLDER_MD5_CONNECT_TIMEOUT or SOLDER_MD5_FILE_TIMEOUT.',
                default => "Network error (cURL error {$errno}). Check connectivity to the remote server.",
            };

            Log::warning("Remote MD5 failed for {$url}: {$e->getMessage()}");

            return [
                'success' => false,
                'message' => $hint,
            ];
        } catch (GuzzleException|RuntimeException $e) {
            // Streamed body reads can fail after the request has returned.
            Log::error('Error hashing remote md5: '.$e->getMessage());

            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
}
