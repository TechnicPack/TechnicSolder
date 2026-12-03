<?php

namespace Tests\Unit;

use App\Models\Build;
use App\Models\Client;
use App\Models\Mod;
use App\Models\Modpack;
use App\Models\Modversion;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ModpackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $user = User::find(1);
        $this->be($user);
    }

    public function test_modpack_index(): void
    {
        $response = $this->get('/modpack');

        $response->assertRedirect('/modpack/list');
    }

    public function test_modpack_list(): void
    {
        $response = $this->get('/modpack/list');

        $response->assertOk();
    }

    public function test_modpack_create_get(): void
    {
        $response = $this->get('/modpack/create');

        $response->assertOk();
    }

    public function test_modpack_create_post_duplicate_slug(): void
    {
        $data = [
            'name' => 'TestModpack2',
            'slug' => 'testmodpack',
        ];

        $response = $this->post('/modpack/create', $data);
        $response->assertRedirect('/modpack/create');
        $response->assertSessionHasErrors('slug');
    }

    public function test_modpack_create_post_duplicate_name(): void
    {
        $data = [
            'name' => 'TestModpack',
            'slug' => 'testmodpack2',
        ];

        $response = $this->post('/modpack/create', $data);
        $response->assertRedirect('/modpack/create');
        $response->assertSessionHasErrors('name');
    }

    public function test_modpack_create_post(): void
    {
        $data = [
            'name' => 'TestModpack2',
            'slug' => 'testmodpack2',
        ];

        $response = $this->post('/modpack/create', $data);
        $response->assertRedirect('/modpack/view/2');
    }

    public function test_modpack_delete_get(): void
    {
        $modpack = Modpack::find(1);

        $response = $this->get('/modpack/delete/'.$modpack->id);

        $response->assertOk();
    }

    public function test_modpack_delete_get_invalid_id(): void
    {
        $response = $this->get('/modpack/delete/100000');
        $response->assertRedirect('/modpack/list');
    }

    public function test_modpack_delete_post_invalid_id(): void
    {
        $response = $this->post('/modpack/delete/100000');
        $response->assertRedirect('/modpack/list');
    }

    public function test_modpack_delete_post(): void
    {
        $modpack = Modpack::firstOrFail();

        $response = $this->post('/modpack/delete/'.$modpack->id);
        $response->assertRedirect('/modpack/list');
        $response->assertSessionHas('success');
    }

    public function test_modpack_build(): void
    {
        $modpack = Modpack::find(1);
        $build = $modpack->builds()->first();

        $response = $this->get('/modpack/build/'.$build->id);

        $response->assertOk();
    }

    public function test_delete_last_build(): void
    {
        $modpack = Modpack::find(1);
        $build = $modpack->builds()->first();

        $modpack->recommended = $build->version;
        $modpack->latest = $build->version;
        $modpack->save();

        $response = $this->post('/modpack/build/'.$build->id.'/delete');

        $response->assertRedirect('/modpack/view/'.$modpack->id);

        $modpack->refresh();
        $this->assertNull($modpack->recommended);
        $this->assertNull($modpack->latest);
        $this->assertEquals(0, Build::where('modpack_id', $modpack->id)->count());
    }

    public function test_modpack_edit_get(): void
    {
        $modpack = Modpack::find(1);

        $response = $this->get('/modpack/edit/'.$modpack->id);

        $response->assertOk();
    }

    public function test_modpack_edit_post_blank(): void
    {
        $modpack = Modpack::find(1);

        $data = [
            'name' => $modpack->name,
            'slug' => $modpack->slug,
            'hidden' => $modpack->hidden,
            'private' => $modpack->private,
        ];

        $response = $this->post('/modpack/edit/'.$modpack->id, $data);
        $response->assertRedirect('/modpack/edit/'.$modpack->id);
    }

    public function test_modpack_edit_post(): void
    {
        $modpack = Modpack::find(1);

        $data = [
            'name' => 'TestTest',
            'slug' => 'test-test',
            'hidden' => true,
            'private' => true,
        ];

        $response = $this->post('/modpack/edit/'.$modpack->id, $data);
        $response->assertRedirect('/modpack/edit/'.$modpack->id);
        $modpack = Modpack::find(1);
        $this->assertEquals('TestTest', $modpack->name);
        $this->assertEquals('test-test', $modpack->slug);
        $this->assertTrue((bool) ($modpack->hidden));
        $this->assertTrue((bool) ($modpack->private));
    }

    public function test_modpack_edit_post_with_clients(): void
    {
        $modpack = Modpack::find(1);
        $client = Client::first();

        $data = [
            'name' => $modpack->name,
            'slug' => $modpack->slug,
            'clients' => [$client->id],
        ];

        $response = $this->post('/modpack/edit/'.$modpack->id, $data);
        $response->assertRedirect('/modpack/edit/'.$modpack->id);

        $modpack->refresh();
        $this->assertCount(1, $modpack->clients);
        $this->assertEquals($client->id, $modpack->clients->first()->id);
    }

    public function test_modpack_edit_post_removes_clients(): void
    {
        $modpack = Modpack::find(1);
        $client = Client::first();

        // First attach a client
        $modpack->clients()->sync([$client->id]);
        $this->assertCount(1, $modpack->fresh()->clients);

        // Post without clients to remove them
        $data = [
            'name' => $modpack->name,
            'slug' => $modpack->slug,
        ];

        $response = $this->post('/modpack/edit/'.$modpack->id, $data);
        $response->assertRedirect('/modpack/edit/'.$modpack->id);

        $this->assertCount(0, $modpack->fresh()->clients);
    }

    public function test_modify_version_returns_404_for_nonexistent_build(): void
    {
        $response = $this->post('/modpack/modify/version', [
            'build_id' => 9999,
            'version' => 1,
            'modversion_id' => 1,
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_delete_returns_404_for_nonexistent_build(): void
    {
        $response = $this->post('/modpack/modify/delete', [
            'build_id' => 9999,
            'modversion_id' => 1,
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_add_returns_404_for_nonexistent_build(): void
    {
        $response = $this->post('/modpack/modify/add', [
            'build' => 9999,
            'mod-name' => 'testmod',
            'mod-version' => '1.0',
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_add_returns_404_for_nonexistent_mod(): void
    {
        $response = $this->post('/modpack/modify/add', [
            'build' => 1,
            'mod-name' => 'nonexistent',
            'mod-version' => '1.0',
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_recommended_returns_404_for_nonexistent_modpack(): void
    {
        $response = $this->post('/modpack/modify/recommended', [
            'modpack' => 9999,
            'recommended' => '1.0.0',
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_latest_returns_404_for_nonexistent_modpack(): void
    {
        $response = $this->post('/modpack/modify/latest', [
            'modpack' => 9999,
            'latest' => '1.0.0',
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_published_returns_404_for_nonexistent_build(): void
    {
        $response = $this->post('/modpack/modify/published', [
            'build' => 9999,
            'published' => true,
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_private_returns_404_for_nonexistent_build(): void
    {
        $response = $this->post('/modpack/modify/private', [
            'build' => 9999,
            'private' => true,
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertNotFound();
    }

    public function test_modify_batch_version_updates_multiple_mods(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        $modpack = Modpack::firstOrFail();
        $build = $modpack->builds()->firstOrFail();

        $mod = Mod::where('name', 'testmod')->firstOrFail();
        $oldVersion = $mod->versions()->where('version', '1.0')->firstOrFail();
        $newVersion = Modversion::create([
            'mod_id' => $mod->id,
            'version' => '2.0',
            'md5' => 'bdbc6c6cc48c7b037e4aef64b58258a3',
        ]);

        $response = $this->post('/modpack/modify/batch-version', [
            'build_id' => $build->id,
            'changes' => [
                [
                    'old_modversion_id' => $oldVersion->id,
                    'new_modversion_id' => $newVersion->id,
                ],
            ],
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
            'updated' => 1,
        ]);

        $this->assertDatabaseHas('build_modversion', [
            'build_id' => $build->id,
            'modversion_id' => $newVersion->id,
        ]);
        $this->assertDatabaseMissing('build_modversion', [
            'build_id' => $build->id,
            'modversion_id' => $oldVersion->id,
        ]);
    }

    public function test_modify_batch_version_with_empty_changes(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        $modpack = Modpack::firstOrFail();
        $build = $modpack->builds()->firstOrFail();

        $response = $this->post('/modpack/modify/batch-version', [
            'build_id' => $build->id,
            'changes' => [],
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk();
        $response->assertJson([
            'status' => 'success',
            'updated' => 0,
        ]);
    }

    public function test_modify_add_rejects_duplicate_mod(): void
    {
        $build = Build::find(1);
        $mod = Mod::where('name', 'testmod')->first();

        // Build already has testmod version 1.0 via seeder.
        // Create a second version and try to add it.
        $ver2 = Modversion::create([
            'mod_id' => $mod->id,
            'version' => '2.0',
            'md5' => 'abc123',
        ]);

        $response = $this->post('/modpack/modify/add', [
            'build' => $build->id,
            'mod-name' => 'testmod',
            'mod-version' => '2.0',
        ], ['X-Requested-With' => 'XMLHttpRequest']);

        $response->assertStatus(422);
        $response->assertJson([
            'status' => 'failed',
            'reason' => 'This mod already exists in the build',
        ]);
    }
}
