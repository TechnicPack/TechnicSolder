<?php

namespace App\Actions;

use App\Models\Build;
use App\Models\Mod;
use App\Models\Modversion;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CatalogMutations
{
    public function createMod(array $data): Mod
    {
        try {
            return DB::transaction(function () use ($data) {
                $mod = Mod::create($this->validateMod($data));
                $this->invalidate($mod);

                return $mod;
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['name' => 'The name has already been taken.']);
        }
    }

    public function updateMod(Mod $mod, array $data): Mod
    {
        return DB::transaction(function () use ($mod, $data) {
            $mod = Mod::whereKey($mod->id)->lockForUpdate()->firstOrFail();
            $oldName = $mod->name;
            $mod->update($this->validateMod($data, $mod));
            $this->invalidate($mod, $oldName, true);

            return $mod;
        });
    }

    public function deleteMod(Mod $mod): void
    {
        DB::transaction(function () use ($mod) {
            $mod = Mod::whereKey($mod->id)->lockForUpdate()->firstOrFail();
            if ($mod->versions()->whereHas('builds')->exists()) {
                throw new DomainException('Mod is in use by builds and cannot be deleted.');
            }
            $mod->versions()->delete();
            $mod->delete();
            $this->invalidate($mod);
        });
    }

    public function validateVersion(array $data, bool $creating = true): array
    {
        return Validator::make($data, [
            'version' => [$creating ? 'required' : 'sometimes', 'string', 'max:255', 'regex:/\A[A-Za-z0-9_+\-][A-Za-z0-9._+\-]*\z/'],
            'md5' => [$creating ? 'required' : 'sometimes', 'string', 'regex:/\A[a-f0-9]{32}\z/i'],
            'filesize' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string'],
        ], ['md5.regex' => 'Invalid MD5 hash format'])->validate();
    }

    public function createVersion(Mod $mod, array $data): Modversion
    {
        return DB::transaction(function () use ($mod, $data) {
            $mod = Mod::whereKey($mod->id)->lockForUpdate()->firstOrFail();
            $data = $this->validateVersion($data);
            if ($mod->versions()->where('version', $data['version'])->exists()) {
                throw new DomainException('Version already exists for this mod.');
            }
            $version = $mod->versions()->create($data);
            $this->invalidate($mod);

            return $version;
        });
    }

    public function updateVersion(Modversion $version, array $data): Modversion
    {
        return DB::transaction(function () use ($version, $data) {
            $mod = Mod::whereKey($version->mod_id)->lockForUpdate()->firstOrFail();
            $version = $mod->versions()->findOrFail($version->id);
            $version->update($this->validateVersion($data, false));
            $this->invalidate($mod, null, true);

            return $version;
        });
    }

    public function deleteVersion(Modversion $version): void
    {
        DB::transaction(function () use ($version) {
            $mod = Mod::whereKey($version->mod_id)->lockForUpdate()->firstOrFail();
            $version = $mod->versions()->findOrFail($version->id);
            $count = $version->builds()->count();
            if ($count > 0) {
                throw new DomainException('Mod version is in use by '.$count.' build(s) and cannot be deleted.');
            }
            $version->delete();
            $this->invalidate($mod);
        });
    }

    private function validateMod(array $data, ?Mod $mod = null): array
    {
        if (isset($data['name']) && is_string($data['name'])) {
            $data['name'] = Str::slug($data['name']);
        }

        return Validator::make($data, [
            'name' => [$mod ? 'sometimes' : 'required', 'required', 'string', 'max:255', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('mods', 'name')->ignore($mod?->id)],
            'pretty_name' => [$mod ? 'sometimes' : 'required', 'required', 'string', 'max:255'],
            'author' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'link' => ['nullable', 'url', 'max:255'],
            'notes' => ['nullable', 'string'],
        ])->validate();
    }

    private function invalidate(Mod $mod, ?string $oldName = null, bool $builds = false): void
    {
        DB::afterCommit(function () use ($mod, $oldName, $builds) {
            Cache::forget('mods');
            Cache::forget('mod:'.$mod->name);
            if ($oldName !== null) {
                Cache::forget('mod:'.$oldName);
            }
            if ($builds) {
                Build::with('modpack')->whereHas('modversions', fn ($query) => $query->where('mod_id', $mod->id))
                    ->each(function (Build $build) {
                        Cache::forget('modpack:'.$build->modpack->slug.':build:'.$build->version);
                        Cache::forget('modpack:'.$build->modpack->slug);
                    });
            }
        });
    }
}
