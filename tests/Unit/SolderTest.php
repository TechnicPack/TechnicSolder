<?php

namespace Tests\Unit;

use App\Libraries\UpdateUtils;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SolderTest extends TestCase
{
    use RefreshDatabase;

    private const TAGS = 'api.github.com/repos/TechnicPack/TechnicSolder/tags?per_page=1';

    private const COMMITS = 'api.github.com/repos/TechnicPack/TechnicSolder/commits?sha=main&per_page=10';

    private const COMMIT = [
        'sha' => 'abc123',
        'html_url' => 'https://example.com/commit/abc123',
        'commit' => [
            'message' => 'Test commit',
            'author' => ['date' => '2025-01-01T00:00:00Z', 'name' => 'Test'],
        ],
        'author' => null,
        'committer' => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Http::preventStrayRequests();

        $user = User::find(1);
        $this->be($user);
    }

    public function test_configure_page(): void
    {
        $response = $this->get('/solder/configure');

        $response->assertOk();
        $response->assertSee('Configure Solder');
    }

    public function test_update_page(): void
    {
        Http::fake([
            self::TAGS => Http::response([['name' => 'v99.0.0']]),
            self::COMMITS => Http::response([self::COMMIT]),
        ]);

        $this->get('/solder/update')->assertOk()
            ->assertSee('Update Manager')
            ->assertSee('v99.0.0')
            ->assertSee('abc123')
            ->assertSee('Test commit')
            ->assertViewHas('updateAvailable', true);

        $this->travel(59)->minutes();
        $this->get('/dashboard')->assertOk()->assertSee('Test commit');
        $this->get('/solder/update')->assertOk()->assertSee('v99.0.0');
        Http::assertSentCount(2);

        $this->travel(2)->minutes();
        $this->get('/solder/update')->assertOk()->assertSee('Test commit');
        Http::assertSentCount(4);
    }

    public function test_manual_check_refreshes_the_cached_version_and_banner(): void
    {
        Http::fakeSequence(self::TAGS)
            ->push([['name' => '0.0.1']])
            ->push([['name' => '99.0.0']])
            ->push([['name' => 'v'.SOLDER_VERSION]]);

        $this->assertSame('0.0.1', UpdateUtils::getLatestVersion());

        $this->withHeader('X-Requested-With', 'XMLHttpRequest');
        $this->getJson('/solder/update-check')->assertOk()
            ->assertJson(['success' => true, 'update' => true, 'version' => '99.0.0']);
        $this->assertTrue(Cache::get('update'));
        $this->assertSame('99.0.0', UpdateUtils::getLatestVersion());

        $this->getJson('/solder/update-check')->assertOk()
            ->assertJson(['success' => true, 'update' => false, 'version' => 'v'.SOLDER_VERSION]);
        $this->assertFalse(Cache::has('update'));
    }

    public function test_failed_refresh_does_not_clear_a_known_update(): void
    {
        Http::fakeSequence(self::TAGS)
            ->push([['name' => 'v99.0.0']])
            ->pushStatus(403)
            ->pushStatus(429)
            ->pushFailedConnection();

        $this->withHeader('X-Requested-With', 'XMLHttpRequest');
        $this->getJson('/solder/update-check')->assertJson(['update' => true]);

        foreach (['forbidden', 'rate limited', 'offline'] as $failure) {
            $this->getJson('/solder/update-check')->assertOk()
                ->assertJson(['success' => false])
                ->assertJsonStructure(['reason'])
                ->assertJsonMissingPath('update');
            $this->assertTrue(Cache::get('update'), $failure);
            $this->assertSame('v99.0.0', UpdateUtils::getLatestVersion(), $failure);
        }
    }

    public function test_unavailable_versions_and_changelogs_are_not_cached_as_successes(): void
    {
        Http::fake([
            self::TAGS => Http::sequence()->push([])->push('not json')->push([['name' => SOLDER_VERSION]]),
            self::COMMITS => Http::sequence()->push([])->pushStatus(503)->push([self::COMMIT]),
        ]);

        $this->get('/solder/update')->assertOk()->assertViewHas('latestVersion', null)
            ->assertSee('Unavailable')->assertSee('Unable to fetch the changelog');
        $this->get('/solder/update')->assertOk()->assertViewHas('updateAvailable', fn ($update) => $update === null)
            ->assertSee('Unable to fetch the changelog');
        $this->get('/solder/update')->assertOk()->assertViewHas('updateAvailable', false)
            ->assertSee('Test commit');
    }

    public function test_existing_cached_github_responses_are_limited_to_the_first_tag_and_ten_commits(): void
    {
        Cache::put('update:github:tags', [['name' => '0.0.1'], ['name' => '99.0.0']]);
        Cache::put('update:github:changelog:main', array_fill(0, 11, self::COMMIT));

        $this->get('/solder/update')->assertOk()->assertViewHas('latestVersion', '0.0.1')
            ->assertViewHas('updateAvailable', false)
            ->assertViewHas('changelog', fn ($changes) => count($changes) === 10);
    }
}
