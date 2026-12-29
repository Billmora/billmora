<?php

namespace App\Http\Middleware;

use App\Services\UpdateService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RedirectDuringUpdate
{
    /**
     * Route names that remain accessible while a system update is running.
     *
     * @var array<int, string>
     */
    protected array $except = [
        'admin.update',
        'admin.update.progress',
        'admin.update.status',
        'admin.update.dismiss',
    ];

    /**
     * Restrict admin panel navigation while a system update is actively running.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $status = UpdateService::readStatus();

        if (($status['state'] ?? 'idle') !== 'running') {
            return $next($request);
        }

        if ($request->routeIs($this->except)) {
            return $next($request);
        }

        $user = Auth::user();
        if (!$user || !$user->can('update.execute')) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => __('admin/update.maintenance_message'),
                ], 503);
            }

            return response(__('admin/update.maintenance_message'), 503);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('admin/update.update_already_running'),
                'redirect' => route('admin.update'),
            ], 409);
        }

        return redirect()->route('admin.update');
    }
}
