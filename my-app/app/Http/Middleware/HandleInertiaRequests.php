<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            // Read once, here, so every controller's redirect needs
            // nothing but ->with('success', '…') / ->with('error', '…')
            // to surface a toast — see resources/js/Components/Toast.vue,
            // mounted once in AdminLayout for every authenticated page.
            // Bell in AdminLayout. Lazy closures: only evaluated for real
            // Inertia page loads by a logged-in user.
            'notifications' => fn () => $request->user() ? [
                'unread_count' => $request->user()->unreadNotifications()->count(),
                'recent' => $request->user()->notifications()->latest()->limit(8)->get()
                    ->map(fn ($n) => [
                        'id' => $n->id,
                        'read' => $n->read_at !== null,
                        'data' => $n->data,
                        'created_at' => $n->created_at->toIso8601String(),
                    ])->all(),
            ] : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
