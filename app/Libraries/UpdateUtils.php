<?php

namespace App\Libraries;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class UpdateUtils
{
    private const CHANGELOG_LIMIT = 10;

    public static function getLatestVersion(bool $forceRefresh = false): ?string
    {
        $key = 'update:github:tags';
        $tags = $forceRefresh ? null : Cache::get($key);

        if ($tags === null) {
            $tags = self::github('tags', ['per_page' => 1]);
            $name = $tags[0]['name'] ?? null;
            if (! is_string($name) || $name === '') {
                return null;
            }

            Cache::put($key, $tags, now()->addHour());
        }

        return $tags[0]['name'] ?? null;
    }

    public static function isUpdateAvailable(string $version): bool
    {
        return version_compare(ltrim($version, 'v'), SOLDER_VERSION, '>');
    }

    public static function getLatestChangeLog(string $branch = 'main'): array
    {
        $key = 'update:github:changelog:'.$branch;
        $commits = Cache::get($key);
        if ($commits !== null) {
            return count($commits) > self::CHANGELOG_LIMIT ? array_slice($commits, 0, self::CHANGELOG_LIMIT) : $commits;
        }

        $commits = self::github('commits', ['sha' => $branch, 'per_page' => self::CHANGELOG_LIMIT]);
        foreach ($commits as $commit) {
            if (! isset($commit['sha'], $commit['html_url'], $commit['commit']['message'], $commit['commit']['author']['date'])) {
                return [];
            }
        }

        if ($commits !== []) {
            Cache::put($key, $commits, now()->addHour());
        }

        return $commits;
    }

    private static function github(string $endpoint, array $query): array
    {
        try {
            $response = Http::baseUrl('https://api.github.com/repos/TechnicPack/TechnicSolder')
                ->withUserAgent('TechnicSolder/'.SOLDER_VERSION)
                ->accept('application/vnd.github+json')
                ->connectTimeout(3)
                ->timeout(5)
                ->get($endpoint, $query);
        } catch (ConnectionException) {
            return [];
        }

        $data = $response->successful() ? $response->json() : null;

        return is_array($data) && array_is_list($data) ? $data : [];
    }
}
