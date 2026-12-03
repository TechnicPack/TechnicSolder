<?php

namespace App\Http\Controllers\Api;

use App\Actions\CatalogMutations;
use App\Http\ApiAuthContext;
use App\Http\Controllers\Controller;
use App\Models\Build;
use App\Models\Mod;
use App\Models\Modversion;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class ModversionController extends Controller
{
    public function __construct(private CatalogMutations $catalog) {}

    public function show(string $slug, string $version): JsonResponse
    {
        $auth = ApiAuthContext::fromRequest();

        $mod = Cache::remember('mod:'.$slug, now()->addMinutes(5), function () use ($slug) {
            return Mod::with('versions')->where('name', $slug)->first();
        });

        if (! $mod) {
            return response()->json(['error' => 'Mod does not exist'], 404);
        }

        $modVersion = $mod->versions()
            ->with('builds.modpack')
            ->where('version', $version)
            ->first();

        if (! $modVersion instanceof Modversion) {
            return response()->json(['error' => 'Mod version does not exist'], 404);
        }

        $response = $modVersion->only([
            'id',
            'md5',
            'filesize',
            'url',
        ]);

        $response['builds'] = $modVersion->builds
            ->filter(fn (Build $build) => $build->isAccessibleBy($auth))
            ->sortBy('id')
            ->values()
            ->map(fn (Build $build) => [
                'id' => $build->id,
                'version' => $build->version,
                'modpack' => [
                    'id' => $build->modpack->id,
                    'name' => $build->modpack->slug,
                    'display_name' => $build->modpack->name,
                ],
            ])
            ->all();

        $perm = $auth->user?->permission;
        if ($perm?->solder_full || $perm?->mods_manage) {
            $response['notes'] = $modVersion->notes;
        }

        return response()->json($response);
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        $this->authorize('create', Modversion::class);

        $mod = Mod::where('name', $slug)->first();

        if (! $mod) {
            return response()->json(['error' => 'Mod not found.'], 404);
        }

        try {
            $modversion = $this->catalog->createVersion($mod, $request->all());
        } catch (ValidationException $exception) {
            return response()->json(['error' => $exception->errors()], 422);
        } catch (DomainException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        }

        return response()->json($modversion, 201);
    }

    public function update(Request $request, string $slug, string $version): JsonResponse
    {
        $this->authorize('update', Modversion::class);

        $mod = Mod::where('name', $slug)->first();

        if (! $mod) {
            return response()->json(['error' => 'Mod not found.'], 404);
        }

        $modversion = $mod->versions()->where('version', $version)->first();

        if (! $modversion) {
            return response()->json(['error' => 'Mod version not found.'], 404);
        }

        try {
            $modversion = $this->catalog->updateVersion($modversion, $request->only(['md5', 'filesize', 'notes']));
        } catch (ValidationException $exception) {
            return response()->json(['error' => $exception->errors()], 422);
        }

        return response()->json($modversion);
    }

    public function destroy(string $slug, string $version): JsonResponse
    {
        $this->authorize('delete', Modversion::class);

        $mod = Mod::where('name', $slug)->first();

        if (! $mod) {
            return response()->json(['error' => 'Mod not found.'], 404);
        }

        /** @var Modversion|null $modversion */
        $modversion = $mod->versions()->where('version', $version)->first();

        if (! $modversion) {
            return response()->json(['error' => 'Mod version not found.'], 404);
        }

        try {
            $this->catalog->deleteVersion($modversion);
        } catch (DomainException $exception) {
            return response()->json(['error' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => 'Mod version deleted.']);
    }
}
