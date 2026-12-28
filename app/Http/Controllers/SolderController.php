<?php

namespace App\Http\Controllers;

use App\Libraries\MinecraftUtils;
use App\Libraries\UpdateUtils;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Request;
use Illuminate\View\View;

class SolderController extends Controller
{
    public function getConfigure()
    {
        return view('solder.configure');
    }

    public function getUpdate(): View
    {
        $version = UpdateUtils::getLatestVersion();

        return view('solder.update', [
            'currentVersion' => SOLDER_VERSION,
            'latestVersion' => $version,
            'updateAvailable' => $version === null ? null : UpdateUtils::isUpdateAvailable($version),
            'changelog' => UpdateUtils::getLatestChangeLog(),
        ]);
    }

    public function getUpdateCheck(): JsonResponse
    {
        if (! Request::ajax()) {
            abort(404);
        }

        $version = UpdateUtils::getLatestVersion(forceRefresh: true);
        if ($version === null) {
            return response()->json([
                'success' => false,
                'reason' => 'Unable to fetch the latest version from GitHub.',
            ]);
        }

        $update = UpdateUtils::isUpdateAvailable($version);
        if ($update) {
            Cache::put('update', true, now()->addHour());
        } else {
            Cache::forget('update');
        }

        return response()->json([
            'success' => true,
            'update' => $update,
            'version' => $version,
        ]);
    }

    public function getCacheMinecraft(): JsonResponse
    {
        if (! Request::ajax()) {
            abort(404);
        }

        try {
            $versions = MinecraftUtils::getMinecraftVersions(true);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }

        // Sanity check in case the refetch fails
        if (empty($versions)) {
            return response()->json([
                'success' => false,
                'message' => 'Fetch failed, check the Solder logs',
            ]);
        }

        return response()->json([
            'success' => true,
        ]);
    }
}
