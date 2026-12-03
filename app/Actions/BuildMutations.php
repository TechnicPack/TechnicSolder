<?php

namespace App\Actions;

use App\JavaRuntimesEnum;
use App\Models\Build;
use App\Models\Mod;
use App\Models\Modpack;
use App\Models\Modversion;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BuildMutations
{
    public function __construct(private CatalogMutations $catalog) {}

    public function create(Modpack $modpack, array $attributes, ?Build $source = null): Build
    {
        return DB::transaction(function () use ($modpack, $attributes, $source) {
            Modpack::whereKey($modpack->id)->lockForUpdate()->firstOrFail();
            $this->validateAttributes($modpack->id, $attributes);
            $versions = null;
            if ($source) {
                $source = Build::whereKey($source->id)->lockForUpdate()->firstOrFail();
                $this->lockMods($source->modversions()->pluck('mod_id')->all());
                $versions = $source->modversions()->get();
                if ($versions->pluck('mod_id')->duplicates()->isNotEmpty()) {
                    throw ValidationException::withMessages(['mods' => 'The source build contains multiple versions of the same mod.']);
                }
            }
            $build = $modpack->builds()->create($attributes);
            if ($versions) {
                $build->modversions()->attach($versions->modelKeys());
            }
            $this->validatePublication($build);
            $this->invalidate($build);

            return $build;
        });
    }

    public function update(Build $build, array $attributes): Build
    {
        return DB::transaction(function () use ($build, $attributes) {
            Modpack::whereKey($build->modpack_id)->lockForUpdate()->firstOrFail();

            return $this->mutate($build, function (Build $locked) use ($attributes) {
                $this->validateAttributes($locked->modpack_id, $attributes, $locked);
                $oldVersion = $locked->version;
                $locked->fill($attributes);
                $locked->save();
                if ($oldVersion !== $locked->version) {
                    $modpack = $locked->modpack;
                    if ($modpack->latest === $oldVersion) {
                        $modpack->latest = $locked->version;
                    }
                    if ($modpack->recommended === $oldVersion) {
                        $modpack->recommended = $locked->version;
                    }
                    $modpack->save();
                    $this->invalidate($locked, $oldVersion);
                }

                return $locked;
            });
        });
    }

    public function add(Build $build, Modversion $version): void
    {
        $this->mutate($build, function (Build $locked) use ($version) {
            $version = Modversion::findOrFail($version->id);
            if ($locked->modversions()->where('mod_id', $version->mod_id)->exists()) {
                throw ValidationException::withMessages(['mods' => 'This mod already exists in the build']);
            }
            $locked->modversions()->attach($version->id);
        }, [$version->id]);
    }

    public function remove(Build $build, int $versionId): void
    {
        $this->mutate($build, function (Build $locked) use ($versionId) {
            if (! $locked->modversions()->detach($versionId)) {
                throw ValidationException::withMessages(['mods' => 'Mod version is no longer in this build.']);
            }
        });
    }

    public function replace(Build $build, array $changes): int
    {
        Validator::make(['changes' => $changes], [
            'changes' => ['present', 'array'],
            'changes.*.old_modversion_id' => ['required', 'integer', 'min:1', 'distinct'],
            'changes.*.new_modversion_id' => ['required', 'integer', 'min:1'],
        ])->validate();

        return $this->mutate($build, function (Build $locked) use ($changes) {
            $current = $locked->modversions()->get()->keyBy('id');
            $targets = Modversion::whereIn('id', array_column($changes, 'new_modversion_id'))->get()->keyBy('id');
            foreach ($changes as $change) {
                $old = $current->get($change['old_modversion_id']);
                $new = $targets->get($change['new_modversion_id']);
                if (! $old || ! $new || $old->mod_id !== $new->mod_id) {
                    throw ValidationException::withMessages(['mods' => 'Each replacement must select an existing version of the same mod already in this build.']);
                }
            }
            $updated = 0;
            foreach ($changes as $change) {
                if ((int) $change['old_modversion_id'] === (int) $change['new_modversion_id']) {
                    continue;
                }
                $updated += DB::table('build_modversion')
                    ->where('build_id', $locked->id)
                    ->where('modversion_id', $change['old_modversion_id'])
                    ->update(['modversion_id' => $change['new_modversion_id'], 'updated_at' => now()]);
            }

            return $updated;
        }, array_column($changes, 'new_modversion_id'));
    }

    private function mutate(Build $build, Closure $mutation, array $versionIds = []): mixed
    {
        return DB::transaction(function () use ($build, $mutation, $versionIds) {
            $locked = Build::whereKey($build->id)->lockForUpdate()->firstOrFail();
            $modIds = $locked->modversions()->pluck('mod_id')
                ->merge(Modversion::whereIn('id', $versionIds)->pluck('mod_id'))->all();
            $this->lockMods($modIds);
            $result = $mutation($locked);
            $this->validatePublication($locked);
            $this->invalidate($locked);

            return $result;
        });
    }

    private function validateAttributes(int $modpackId, array $attributes, ?Build $build = null): void
    {
        Validator::make($attributes, [
            'version' => [$build ? 'sometimes' : 'required', 'required', 'string', 'max:255', Rule::unique('builds')->where('modpack_id', $modpackId)->ignore($build?->id)],
            'minecraft' => [$build ? 'sometimes' : 'required', 'required', 'string', 'max:255'],
            'is_published' => ['sometimes', 'boolean'],
            'private' => ['sometimes', 'boolean'],
            'java_runtime' => ['nullable', 'string', Rule::enum(JavaRuntimesEnum::class)],
            'min_java' => ['nullable', 'string', 'max:255'],
            'min_memory' => ['nullable', 'integer', 'min:0'],
            'forge' => ['nullable', 'string', 'max:255'],
        ])->validate();
    }

    private function validatePublication(Build $build): void
    {
        if (! $build->is_published) {
            return;
        }
        $versions = $build->modversions()->with('mod')->get();
        Validator::make([
            'version' => $build->version,
            'minecraft' => $build->minecraft,
            'mods' => $versions->map(fn (Modversion $version) => [
                'mod_id' => $version->mod_id,
                'name' => $version->mod?->name,
            ])->all(),
        ], [
            'version' => ['required', 'string'],
            'minecraft' => ['required', 'string'],
            'mods.*.mod_id' => ['required', 'distinct'],
            'mods.*.name' => ['required', 'string', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
        ])->validate();
        foreach ($versions as $version) {
            $this->catalog->validateVersion($version->only(['version', 'md5', 'filesize']));
        }
    }

    private function lockMods(array $ids): void
    {
        Mod::whereIn('id', array_unique($ids))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function invalidate(Build $build, ?string $oldVersion = null): void
    {
        $slug = $build->modpack->slug;
        $version = $build->version;
        DB::afterCommit(function () use ($slug, $version, $oldVersion) {
            Cache::forget('modpack:'.$slug);
            Cache::forget('modpack:'.$slug.':build:'.$version);
            if ($oldVersion !== null) {
                Cache::forget('modpack:'.$slug.':build:'.$oldVersion);
            }
        });
    }
}
