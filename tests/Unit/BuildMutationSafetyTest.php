<?php

namespace Tests\Unit;

use App\Models\Build;
use App\Models\Mod;
use App\Models\Modversion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BuildMutationSafetyTest extends TestCase
{
    use RefreshDatabase;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $user = User::findOrFail(1);
        $this->actingAs($user);
        $this->headers = ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function version(Mod $mod, string $label = '2.0'): Modversion
    {
        return $mod->versions()->create(['version' => $label, 'md5' => str_repeat('a', 32)]);
    }

    private function modify(string $action, array $data)
    {
        return $this->postJson('/modpack/modify/'.$action, $data, ['X-Requested-With' => 'XMLHttpRequest']);
    }

    public static function invalidReplacements(): array
    {
        return [
            'different mod' => ['different'],
            'missing target' => ['missing'],
            'stale source' => ['stale'],
            'duplicate source' => ['duplicate'],
            'noninteger target' => ['fraction'],
        ];
    }

    #[DataProvider('invalidReplacements')]
    public function test_invalid_batch_keeps_every_assignment_and_cached_manifest(string $case): void
    {
        $build = Build::findOrFail(1);
        $old = $build->modversions()->firstOrFail();
        $next = $this->version($old->mod);
        $other = Mod::create(['name' => 'other', 'pretty_name' => 'Other']);
        $otherOld = $this->version($other, '1.0');
        $otherNext = $this->version($other);
        $build->modversions()->attach($otherOld);
        $url = '/api/modpack/'.$build->modpack->slug.'/'.$build->version;
        $before = $this->getJson($url)->assertOk()->json('mods');
        $changes = [
            ['old_modversion_id' => $old->id, 'new_modversion_id' => $next->id],
            ['old_modversion_id' => $otherOld->id, 'new_modversion_id' => $otherNext->id],
        ];
        match ($case) {
            'different' => $changes[1]['new_modversion_id'] = $next->id,
            'missing' => $changes[1]['new_modversion_id'] = 99999,
            'stale' => $changes[1]['old_modversion_id'] = $otherNext->id,
            'duplicate' => $changes[1] = $changes[0],
            'fraction' => $changes[1]['new_modversion_id'] = 1.5,
        };
        $this->modify('batch-version', ['build_id' => $build->id, 'changes' => $changes])->assertStatus(422);
        $this->assertEqualsCanonicalizing([$old->id, $otherOld->id], $build->modversions()->pluck('modversions.id')->all());
        $this->assertSame($before, $this->getJson($url)->assertOk()->json('mods'));
    }

    public function test_single_web_replacement_rejects_another_mod(): void
    {
        $build = Build::findOrFail(1);
        $old = $build->modversions()->firstOrFail();
        $other = $this->version(Mod::create(['name' => 'other', 'pretty_name' => 'Other']));
        $this->modify('version', ['build_id' => $build->id, 'modversion_id' => $old->id, 'version' => $other->id])->assertStatus(422);
        $this->assertSame([$old->id], $build->modversions()->pluck('modversions.id')->all());
    }

    public function test_api_replacement_updates_cached_manifest_and_repeated_selection_is_safe(): void
    {
        $build = Build::findOrFail(1);
        $old = $build->modversions()->firstOrFail();
        $next = $this->version($old->mod);
        $url = '/api/modpack/'.$build->modpack->slug.'/'.$build->version;
        $this->getJson($url)->assertOk()->assertJsonPath('mods.0.version', $old->version);
        for ($i = 0; $i < 2; $i++) {
            $this->putJson($url.'/mod/'.$old->mod->name, ['mod_version' => $next->version], $this->headers)->assertOk();
            $this->getJson($url)->assertOk()->assertJsonPath('mods.0.version', $next->version);
            $this->assertSame([$next->id], $build->modversions()->pluck('modversions.id')->all());
        }
    }

    public static function invalidPublication(): array
    {
        return [
            'web malformed checksum' => ['web', 'md5', 'bad'],
            'api malformed checksum' => ['api', 'md5', 'bad'],
            'web unsafe version' => ['web', 'version', '../bad'],
            'api negative size' => ['api', 'filesize', -1],
            'web missing minecraft' => ['web', 'minecraft', ''],
            'api duplicate mod' => ['api', 'duplicate', null],
        ];
    }

    #[DataProvider('invalidPublication')]
    public function test_publication_rejects_invalid_recorded_metadata_without_changes(string $surface, string $field, mixed $value): void
    {
        $build = Build::findOrFail(1);
        $build->update(['is_published' => false]);
        $version = $build->modversions()->firstOrFail();
        if ($field === 'minecraft') {
            $build->update([$field => $value]);
        } elseif ($field === 'duplicate') {
            $build->modversions()->attach($this->version($version->mod));
        } else {
            $version->update([$field => $value]);
        }
        $url = '/api/modpack/'.$build->modpack->slug.'/'.$build->version;
        $this->getJson($url)->assertNotFound();
        $response = $surface === 'web'
            ? $this->modify('published', ['build' => $build->id, 'published' => true])
            : $this->putJson($url, ['is_published' => true, 'version' => 'renamed'], $this->headers);
        $response->assertStatus(422);
        $this->assertFalse((bool) $build->fresh()->is_published);
        $this->assertSame($build->version, $build->fresh()->version);
        $this->getJson($url)->assertNotFound();
    }

    public function test_valid_publication_with_unknown_filesize_and_vanilla_builds(): void
    {
        $build = Build::findOrFail(1);
        $build->update(['is_published' => false]);
        $build->modversions()->firstOrFail()->update(['filesize' => null]);
        $url = '/api/modpack/'.$build->modpack->slug.'/'.$build->version;
        $this->getJson($url)->assertNotFound();
        $this->modify('published', ['build' => $build->id, 'published' => true])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('mods.0.filesize', null);
        $this->postJson('/api/modpack/'.$build->modpack->slug.'/build', [
            'version' => 'vanilla', 'minecraft' => '1.21', 'is_published' => true,
        ], $this->headers)->assertCreated();
        $this->getJson('/api/modpack/'.$build->modpack->slug.'/vanilla')->assertOk()->assertJsonPath('mods', []);
    }

    public function test_invalid_clone_cannot_create_a_published_build_or_modpack(): void
    {
        $build = Build::findOrFail(1);
        $build->modversions()->firstOrFail()->update(['md5' => 'bad']);
        $url = '/api/modpack/'.$build->modpack->slug;
        $this->postJson($url.'/build', [
            'version' => 'invalid-clone', 'minecraft' => '1.21', 'is_published' => true, 'clone_from' => $build->version,
        ], $this->headers)->assertStatus(422);
        $this->assertDatabaseMissing('builds', ['version' => 'invalid-clone']);
        $this->postJson($url.'/clone', ['name' => 'Invalid clone', 'slug' => 'invalid-clone'], $this->headers)->assertStatus(422);
        $this->assertDatabaseMissing('modpacks', ['slug' => 'invalid-clone']);
        $this->post('/modpack/clone/'.$build->modpack_id, ['name' => 'Invalid web clone', 'slug' => 'invalid-web-clone'])
            ->assertSessionHasErrors();
        $this->assertDatabaseMissing('modpacks', ['slug' => 'invalid-web-clone']);
    }

    public function test_published_membership_replacement_rolls_back_invalid_metadata(): void
    {
        $build = Build::findOrFail(1);
        $old = $build->modversions()->firstOrFail();
        $next = $this->version($old->mod);
        $next->update(['md5' => 'bad']);
        $this->modify('version', ['build_id' => $build->id, 'modversion_id' => $old->id, 'version' => $next->id])->assertStatus(422);
        $this->assertSame([$old->id], $build->modversions()->pluck('modversions.id')->all());
        $this->modify('published', ['build' => $build->id, 'published' => false])->assertOk();
        $this->modify('version', ['build_id' => $build->id, 'modversion_id' => $old->id, 'version' => $next->id])->assertOk();
        $this->assertSame([$next->id], $build->modversions()->pluck('modversions.id')->all());
    }

    public function test_duplicate_build_rename_preserves_build_and_recommendation(): void
    {
        $build = Build::findOrFail(1);
        $build->modpack->update(['recommended' => $build->version]);
        $build->modpack->builds()->create(['version' => 'taken', 'minecraft' => '1.21']);
        $url = '/api/modpack/'.$build->modpack->slug.'/'.$build->version;
        $this->putJson($url, ['version' => 'taken'], $this->headers)->assertStatus(422);
        $this->assertSame($build->version, $build->fresh()->version);
        $this->assertSame($build->version, $build->modpack->fresh()->recommended);
    }
}
