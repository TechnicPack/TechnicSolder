<?php

namespace Tests\Unit;

use App\Models\Build;
use App\Models\Mod;
use App\Models\Modversion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CatalogSafetyTest extends TestCase
{
    use RefreshDatabase;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $user = User::findOrFail(1);
        $this->be($user);
        $this->headers = ['Authorization' => 'Bearer '.$user->createToken('catalog')->plainTextToken];
    }

    public function test_parent_deletion_preserves_all_versions_and_associations_in_both_interfaces(): void
    {
        $mod = Mod::create(['name' => 'protected', 'pretty_name' => 'Protected']);
        $unused = $mod->versions()->create(['version' => '1.0', 'md5' => str_repeat('a', 32)]);
        $used = $mod->versions()->create(['version' => '2.0', 'md5' => str_repeat('b', 32)]);
        $build = Build::firstOrFail();
        $build->modversions()->attach($used);
        $before = $build->modversions()->pluck('modversions.id')->all();

        $this->deleteJson('/api/mod/protected', [], $this->headers)->assertStatus(409);
        $this->post('/mod/delete/'.$mod->id)->assertSessionHasErrors();
        $this->get('/mod/delete/'.$mod->id)->assertSee('Mod is in use by builds and cannot be deleted.');

        $this->assertModelExists($mod);
        $this->assertModelExists($unused);
        $this->assertModelExists($used);
        $this->assertSame($before, $build->modversions()->pluck('modversions.id')->all());
    }

    public function test_unused_parent_deletion_removes_every_version_in_both_interfaces(): void
    {
        foreach (['api', 'web'] as $interface) {
            $mod = Mod::create(['name' => 'unused-'.$interface, 'pretty_name' => 'Unused']);
            $first = $mod->versions()->create(['version' => '1', 'md5' => str_repeat('a', 32)]);
            $second = $mod->versions()->create(['version' => '2', 'md5' => str_repeat('b', 32)]);

            if ($interface === 'api') {
                $this->deleteJson('/api/mod/'.$mod->name, [], $this->headers)->assertOk();
            } else {
                $this->post('/mod/delete/'.$mod->id)->assertSessionHas('success');
            }
            $this->assertModelMissing($mod);
            $this->assertModelMissing($first);
            $this->assertModelMissing($second);
        }
    }

    public function test_direct_version_deletion_preserves_build_membership(): void
    {
        $version = Modversion::findOrFail(1);
        $before = $version->builds()->pluck('builds.id')->all();
        $this->deleteJson('/api/mod/'.$version->mod->name.'/'.$version->version, [], $this->headers)->assertStatus(409);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post('/mod/delete-version/'.$version->id)->assertJson(['status' => 'error']);
        $this->assertModelExists($version);
        $this->assertSame($before, $version->builds()->pluck('builds.id')->all());
    }

    public function test_slug_uniqueness_uses_normalized_value_in_both_interfaces(): void
    {
        Mod::create(['name' => 'normalized-name', 'pretty_name' => 'Existing']);
        $data = ['name' => 'Normalized Name', 'pretty_name' => 'Duplicate'];
        $this->postJson('/api/mod', $data, $this->headers)->assertStatus(422)->assertJsonStructure(['error' => ['name']]);
        $this->post('/mod/create', $data)->assertSessionHasErrors('name');
        $this->assertDatabaseMissing('mods', ['pretty_name' => 'Duplicate']);
    }

    public function test_invalid_version_metadata_is_rejected_by_both_interfaces(): void
    {
        foreach ([['version' => '../outside'], ['version' => 'a/b'], ['version' => 'a%2fb'], ['md5' => 'bad'], ['filesize' => -1], ['filesize' => 'large']] as $invalid) {
            $data = array_replace(['version' => 'new-version', 'md5' => str_repeat('a', 32)], $invalid);
            $this->postJson('/api/mod/testmod/version', $data, $this->headers)->assertStatus(422);
            $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->post('/mod/add-version', [
                'mod-id' => 1,
                'add-version' => $data['version'],
                'add-md5' => $data['md5'],
                'filesize' => $data['filesize'] ?? null,
            ])->assertJson(['status' => 'error']);
        }
        $this->assertSame(['1.0'], Mod::findOrFail(1)->versions()->pluck('version')->all());
    }

    public function test_failed_metadata_update_leaves_checksum_and_associations_unchanged(): void
    {
        $version = Modversion::findOrFail(1);
        $before = $version->builds()->pluck('builds.id')->all();
        $this->putJson('/api/mod/testmod/1.0', ['md5' => 'bad', 'filesize' => -1], $this->headers)->assertStatus(422);
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post('/mod/rehash', ['version-id' => $version->id, 'md5' => 'bad'])->assertJson(['status' => 'error']);
        $this->assertSame($version->md5, $version->fresh()->md5);
        $this->assertSame($before, $version->builds()->pluck('builds.id')->all());
    }

    public function test_version_identifiers_keep_case_and_punctuation_and_allow_unknown_size(): void
    {
        $version = 'v1.7.10_Forge-4.0+build.2';
        $this->postJson('/api/mod/testmod/version', [
            'version' => $version,
            'md5' => str_repeat('A', 32),
            'filesize' => null,
        ], $this->headers)->assertCreated()->assertJson(['version' => $version, 'filesize' => null]);
        $this->assertDatabaseHas('modversions', ['mod_id' => 1, 'version' => $version]);
    }
}
