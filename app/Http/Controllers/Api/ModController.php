<?php

namespace App\Http\Controllers\Api;

use App\Actions\CatalogMutations;
use App\Http\Controllers\Controller;
use App\Models\Mod;
use App\Models\User;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class ModController extends Controller
{
    public function __construct(private CatalogMutations $catalog) {}

    public function index(): JsonResponse
    {
        $mods = Cache::remember('mods', now()->addMinutes(5), function () {
            return Mod::orderBy('id')->pluck('pretty_name', 'name');
        });

        return response()->json([
            'mods' => $mods,
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $mod = Cache::remember('mod:'.$slug, now()->addMinutes(5), function () use ($slug) {
            return Mod::with('versions')->where('name', $slug)->first();
        });

        if (! $mod) {
            return response()->json(['error' => 'Mod does not exist'], 404);
        }

        $response = $mod->only([
            'id',
            'name',
            'pretty_name',
            'author',
            'description',
            'link',
        ]);

        /** @var User|null $user */
        $user = auth('sanctum')->user();
        $perm = $user?->permission;
        if ($perm?->solder_full || $perm?->mods_manage) {
            $response['notes'] = $mod->notes;
        }

        $response['versions'] = $mod->versions->sortBy('id')->pluck('version')->values();

        return response()->json($response);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Mod::class);

        try {
            $mod = $this->catalog->createMod($request->all());
        } catch (ValidationException $exception) {
            return response()->json(['error' => $exception->errors()], 422);
        }

        return response()->json($mod, 201);
    }

    public function update(Request $request, string $slug): JsonResponse
    {
        $mod = Mod::where('name', $slug)->first();

        if (! $mod) {
            return response()->json(['error' => 'Mod not found.'], 404);
        }

        $this->authorize('update', $mod);

        try {
            $mod = $this->catalog->updateMod($mod, $request->all());
        } catch (ValidationException $exception) {
            return response()->json(['error' => $exception->errors()], 422);
        }

        return response()->json($mod);
    }

    public function destroy(string $slug): JsonResponse
    {
        $mod = Mod::where('name', $slug)->first();

        if (! $mod) {
            return response()->json(['error' => 'Mod not found.'], 404);
        }

        $this->authorize('delete', $mod);

        try {
            $this->catalog->deleteMod($mod);
        } catch (DomainException $exception) {
            return response()->json(['error' => $exception->getMessage()], 409);
        }

        return response()->json(['success' => 'Mod deleted.']);
    }
}
