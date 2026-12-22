<?php

namespace App\Http\Middleware;

use App\Helpers\AlertHelper;
use App\Helpers\MapHintHelper;
use App\Helpers\NavigationHelper;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'inertia';

    /**
     * The page URL exactly as requested. The default, fullUrl(), sorts the query and re-indexes
     * arrays (destinations[0]=), which would change the shape of every bookmarked search.
     */
    public function urlResolver()
    {
        return fn (Request $request) => $request->getRequestUri();
    }

    /**
     * The navigation, alerts and map hint, each decided once in its helper
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'isProduction' => app()->isProduction(),
            'nav' => fn () => NavigationHelper::build(),
            'alerts' => fn () => AlertHelper::build(),
            'mapHint' => fn () => MapHintHelper::current(),
            'csrfToken' => fn () => csrf_token(),
            'listsRevision' => function () use ($request) {
                $revision = $request->user()?->lists()->toBase()
                    ->selectRaw('COUNT(*) AS lists, MAX(id) AS newest, MAX(updated_at) AS saved')->first();

                return $revision ? "{$revision->lists}:{$revision->newest}@{$revision->saved}" : null;
            },
        ];
    }
}
