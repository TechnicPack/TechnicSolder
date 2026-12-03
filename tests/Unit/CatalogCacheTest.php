<?php

namespace Tests\Unit;

use App\Actions\CatalogMutations;
use App\Models\Modversion;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CatalogCacheTest extends TestCase
{
    use DatabaseMigrations;

    public function test_metadata_edits_invalidate_catalog_and_build_manifests_only_after_commit(): void
    {
        $this->seed();
        $version = Modversion::findOrFail(1);
        $mod = $version->mod;
        $build = $version->builds()->with('modpack')->firstOrFail();
        $manifestKey = 'modpack:'.$build->modpack->slug.':build:'.$build->version;
        $keys = ['mods', 'mod:'.$mod->name, 'mod:renamed-mod', $manifestKey, 'modpack:'.$build->modpack->slug];
        foreach ($keys as $key) {
            Cache::put($key, 'cached');
        }
        $catalog = app(CatalogMutations::class);

        DB::transaction(function () use ($catalog, $mod, $keys) {
            $catalog->updateMod($mod, ['name' => 'Renamed Mod']);
            foreach ($keys as $key) {
                $this->assertSame('cached', Cache::get($key));
            }
        });
        foreach ($keys as $key) {
            $this->assertFalse(Cache::has($key));
        }

        Cache::put($manifestKey, 'cached');
        DB::transaction(function () use ($catalog, $version, $manifestKey) {
            $catalog->updateVersion($version, ['md5' => str_repeat('c', 32), 'filesize' => 0]);
            $this->assertSame('cached', Cache::get($manifestKey));
        });
        $this->assertFalse(Cache::has($manifestKey));
        $this->assertSame(str_repeat('c', 32), $version->fresh()->md5);
    }

    public function test_rolled_back_metadata_edit_preserves_cached_manifest(): void
    {
        $this->seed();
        $version = Modversion::findOrFail(1);
        $build = $version->builds()->with('modpack')->firstOrFail();
        $key = 'modpack:'.$build->modpack->slug.':build:'.$build->version;
        Cache::put($key, 'cached');
        DB::beginTransaction();
        try {
            app(CatalogMutations::class)->updateVersion($version, ['md5' => str_repeat('d', 32)]);
        } finally {
            DB::rollBack();
        }
        $this->assertSame('cached', Cache::get($key));
        $this->assertSame($version->md5, $version->fresh()->md5);
    }
}
