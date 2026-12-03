<?php

namespace App\Http\Controllers;

use App\Actions\CatalogMutations;
use App\Libraries\UrlUtils;
use App\Models\Mod;
use App\Models\Modversion;
use DomainException;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ModController extends Controller
{
    public function __construct(private CatalogMutations $catalog) {}

    public function getIndex(): RedirectResponse
    {
        return redirect('mod/list');
    }

    public function getList(): View
    {
        $this->authorize('viewAny', Mod::class);

        $mods = Mod::with('latestVersion')->get();

        return view('mod.list')->with(['mods' => $mods]);
    }

    public function getView($mod_id = null)
    {
        $mod = Mod::with('versions')
            ->with('versions.builds')
            ->with('versions.builds.modpack')
            ->find($mod_id);

        if (empty($mod)) {
            return redirect('mod/list')->withErrors(['Mod not found']);
        }

        $this->authorize('update', $mod);

        $perm = Auth::user()->permission;
        $accessibleModpackIds = $perm->solder_full
            ? null
            : $perm->modpacks;

        return view('mod.view')->with([
            'mod' => $mod,
            'accessibleModpackIds' => $accessibleModpackIds,
        ]);
    }

    public function getCreate(): View
    {
        $this->authorize('create', Mod::class);

        return view('mod.create');
    }

    public function postCreate(): RedirectResponse
    {
        $this->authorize('create', Mod::class);

        try {
            $mod = $this->catalog->createMod(Request::all());
        } catch (ValidationException $exception) {
            return redirect('mod/create')->withErrors($exception->errors());
        }

        return redirect('mod/view/'.$mod->id);
    }

    public function getDelete($mod_id = null)
    {
        $mod = Mod::find($mod_id);
        if (empty($mod)) {
            return redirect('mod/list')->withErrors(['Mod not found']);
        }

        $this->authorize('delete', $mod);

        return view('mod.delete')->with(['mod' => $mod]);
    }

    public function postModify($mod_id = null): RedirectResponse
    {
        $mod = Mod::find($mod_id);
        if (empty($mod)) {
            return redirect('mod/list')->withErrors(['Error modifying mod - Mod not found']);
        }

        $this->authorize('update', $mod);

        try {
            $mod = $this->catalog->updateMod($mod, Request::all());
        } catch (ValidationException $exception) {
            return redirect('mod/view/'.$mod->id)->withErrors($exception->errors());
        }

        return redirect('mod/view/'.$mod->id)->with('success', 'Mod successfully edited.');
    }

    public function postDelete($mod_id = null): RedirectResponse
    {
        $mod = Mod::find($mod_id);
        if (empty($mod)) {
            return redirect('mod/list')->withErrors(['Error deleting mod - Mod not found']);
        }

        $this->authorize('delete', $mod);

        try {
            $this->catalog->deleteMod($mod);
        } catch (DomainException $exception) {
            return redirect('mod/delete/'.$mod->id)->withErrors([$exception->getMessage()]);
        }

        return redirect('mod/list')->with('success', 'Mod deleted!');
    }

    public function anyRehash(): JsonResponse
    {
        if (! Request::ajax()) {
            abort(404);
        }

        $this->authorize('update', Modversion::class);

        $md5 = Request::input('md5');
        $ver_id = Request::input('version-id');
        if (empty($ver_id)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Missing Post Data',
            ]);
        }

        $ver = Modversion::find($ver_id);
        if (empty($ver)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Could not pull mod version from database',
            ]);
        }

        try {
            if ($md5 !== null && $md5 !== '') {
                $ver = $this->catalog->updateVersion($ver, ['md5' => $md5]);
            } else {
                $md5Request = $this->mod_md5($ver->mod, $ver->version);
                if (! $md5Request['success']) {
                    return response()->json([
                        'status' => 'error',
                        'reason' => 'MD5 hashing failed. '.$md5Request['message'],
                    ]);
                }
                $ver = $this->catalog->updateVersion($ver, [
                    'md5' => $md5Request['md5'],
                    'filesize' => $md5Request['filesize'],
                ]);
            }
        } catch (ValidationException $exception) {
            return response()->json(['status' => 'error', 'reason' => $exception->validator->errors()->first()]);
        }

        return response()->json([
            'status' => 'success',
            'version_id' => $ver->id,
            'md5' => $ver->md5,
            'filesize' => $ver->humanFilesize(),
        ]);
    }

    public function anyAddVersion(): JsonResponse
    {
        if (! Request::ajax()) {
            abort(404);
        }

        $this->authorize('create', Modversion::class);

        $mod_id = Request::input('mod-id');
        $md5 = Request::input('add-md5');
        $version = Request::input('add-version');
        if (empty($mod_id) || empty($version)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Missing Post Data',
            ]);
        }

        $mod = Mod::find($mod_id);
        if (empty($mod)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Could not pull mod from database',
            ]);
        }

        try {
            $data = ['version' => $version];
            if ($md5 !== null && $md5 !== '') {
                $data['md5'] = $md5;
            }
            if (Request::has('filesize')) {
                $data['filesize'] = Request::input('filesize');
            }
            $this->catalog->validateVersion($data, false);
            if ($mod->versions()->where('version', $version)->exists()) {
                return response()->json(['status' => 'error', 'reason' => 'That mod version already exists']);
            }
            if (! isset($data['md5'])) {
                $file_md5 = $this->mod_md5($mod, $version);
                if (! $file_md5['success']) {
                    return response()->json([
                        'status' => 'error',
                        'reason' => 'MD5 hashing failed. '.$file_md5['message'],
                    ]);
                }
                $data['md5'] = $file_md5['md5'];
                $data['filesize'] = $file_md5['filesize'];
            }
            $ver = $this->catalog->createVersion($mod, $data);
        } catch (ValidationException $exception) {
            return response()->json(['status' => 'error', 'reason' => $exception->validator->errors()->first()]);
        } catch (DomainException $exception) {
            return response()->json(['status' => 'error', 'reason' => 'That mod version already exists']);
        }

        return response()->json([
            'status' => 'success',
            'version' => $ver->version,
            'version_id' => $ver->id,
            'md5' => $ver->md5,
            'filesize' => $ver->humanFilesize(),
        ]);
    }

    public function anyUpdateVersion($ver_id = null): JsonResponse
    {
        if (! Request::ajax()) {
            abort(404);
        }

        $this->authorize('update', Modversion::class);

        $ver = Modversion::find($ver_id);
        if (empty($ver)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Could not find mod version',
            ]);
        }

        try {
            $ver = $this->catalog->updateVersion($ver, ['notes' => Request::input('notes')]);
        } catch (ValidationException $exception) {
            return response()->json(['status' => 'error', 'reason' => $exception->validator->errors()->first()]);
        }

        return response()->json([
            'status' => 'success',
            'version_id' => $ver->id,
        ]);
    }

    public function anyDeleteVersion($ver_id = null): JsonResponse
    {
        if (! Request::ajax()) {
            abort(404);
        }

        $this->authorize('delete', Modversion::class);

        if (empty($ver_id)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Missing Post Data',
            ]);
        }

        $ver = Modversion::find($ver_id);
        if (empty($ver)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Could not pull mod version from database',
            ]);
        }

        $old_id = $ver->id;
        $old_version = $ver->version;
        try {
            $this->catalog->deleteVersion($ver);
        } catch (DomainException $exception) {
            return response()->json([
                'status' => 'error',
                'reason' => str_replace('Mod version', 'This version', $exception->getMessage()),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'version' => $old_version,
            'version_id' => $old_id,
        ]);
    }

    public function getModVersions($modSlug)
    {
        if (! Request::ajax()) {
            abort(404);
        }

        if (empty($modSlug)) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Missing data',
            ]);
        }

        $mod = Cache::remember('mod:'.$modSlug, now()->addMinutes(5), function () use ($modSlug) {
            return Mod::with('versions')->where('name', $modSlug)->first();
        });

        if (! $mod) {
            return response()->json([
                'status' => 'error',
                'reason' => 'Unknown mod',
            ]);
        }

        $response = $mod->only([
            'id',
            'name',
            'pretty_name',
            'author',
            'description',
            'link',
        ]);

        $response['versions'] = $mod->versions->sortByDesc('version', SORT_NATURAL | SORT_FLAG_CASE)->pluck('version')->values();

        return response()->json($response);
    }

    private function mod_md5($mod, $version)
    {
        $location = config('solder.repo_location');
        $URI = $location.'mods/'.$mod->name.'/'.$mod->name.'-'.$version.'.zip';

        if (filter_var($URI, FILTER_VALIDATE_URL)) {
            return $this->remote_mod_md5($mod, $version, $location);
        } elseif (file_exists($URI)) {
            Log::info('Found \''.$URI.'\'');
            try {
                $filesize = filesize($URI);
                $md5 = md5_file($URI);

                return ['success' => true, 'md5' => $md5, 'filesize' => $filesize];
            } catch (Exception $e) {
                Log::error('Error attempting to md5 the file: '.$URI);

                return ['success' => false, 'message' => $e->getMessage()];
            }
        } else {
            $error = $URI.' does not exist';
            Log::error($error);

            return ['success' => false, 'message' => $error];
        }
    }

    private function remote_mod_md5($mod, $version, $location)
    {
        $URL = $location.'mods/'.$mod->name.'/'.$mod->name.'-'.$version.'.zip';

        $attempts = 0;

        do {
            $result = UrlUtils::get_remote_md5($URL);

            if (! $result['success']) {
                Log::warning('Error attempting to remote MD5 file '.$mod->name.' version '.$version.' located at '.$URL.'.');
            }

            $attempts++;
        } while ($attempts < 3 && ! $result['success']);

        return $result;
    }
}
