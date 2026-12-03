<?php

namespace Tests\Unit;

use App\Models\Build;
use App\Models\Mod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ModversionOrderingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->be(User::find(1));

        $mod = Mod::find(1);
        $version = $mod->versions()->first();
        $version->forceFill([
            'version' => '4.2.2',
            'created_at' => '2020-01-01 00:00:00',
            'updated_at' => '2020-01-04 00:00:00',
        ])->save();

        foreach ([
            ['4.2.19', '2020-01-02', '2020-01-05'],
            ['1.2.12', '2020-01-03', '2020-01-06'],
            ['1.2.2', '2020-01-04', '2020-01-05'],
        ] as [$label, $createdAt, $updatedAt]) {
            $version = $mod->versions()->make([
                'version' => $label,
                'md5' => str_repeat('a', 32),
            ]);
            $version->created_at = $createdAt;
            $version->updated_at = $updatedAt;
            $version->save();
        }
    }

    public function test_version_picker_uses_natural_order_without_changing_public_api_order(): void
    {
        $this->getJson('/api/mod/testmod')
            ->assertOk()
            ->assertJsonPath('versions', ['4.2.2', '4.2.19', '1.2.12', '1.2.2']);

        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get('/mod/versions/testmod')
            ->assertOk()
            ->assertJsonPath('versions', ['4.2.19', '4.2.2', '1.2.12', '1.2.2']);
    }

    public function test_build_version_picker_keeps_the_selected_version(): void
    {
        $this->get('/modpack/build/1')
            ->assertOk()
            ->assertSeeInOrder(['4.2.19', '4.2.2', '1.2.12', '1.2.2'])
            ->assertViewHas('build', function (Build $build): bool {
                $selected = $build->modversions->first();

                return $selected->version === '4.2.2'
                    && $selected->pivot->modversion_id === $selected->id;
            });
    }

    public function test_newly_added_mod_returns_the_same_version_order(): void
    {
        $build = Build::find(1);
        $build->modversions()->detach();

        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post('/modpack/modify/add', [
                'build' => $build->id,
                'mod-name' => 'testmod',
                'mod-version' => '4.2.2',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('version', '4.2.2')
            ->assertJsonPath('versions.*.version', ['4.2.19', '4.2.2', '1.2.12', '1.2.2']);
    }

    public function test_updating_an_older_version_does_not_change_version_order(): void
    {
        Mod::find(1)->versions()->where('version', '4.2.2')->first()
            ->update(['notes' => 'Updated archive']);

        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get('/mod/versions/testmod')
            ->assertOk()
            ->assertJsonPath('versions', ['4.2.19', '4.2.2', '1.2.12', '1.2.2']);
    }
}
