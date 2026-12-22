<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Auth;

/**
 * The hint over the map, if any, decided once; shell/MapHint.jsx only lays it out, and a page
 * can still opt out of showing it (search results, Top List). `key` is what dismissing remembers.
 */
class MapHintHelper
{
    public static function current(): ?array
    {
        $user = Auth::user();

        if (! $user) {
            return [
                'key' => 'register',
                'icon' => 'fa-lightbulb-on',
                'text' => 'Create an account to fill the map with your own scenery list.',
                'link' => ['label' => 'Login or register', 'href' => route('login', absolute: false)],
            ];
        }

        if ($user->lists()->doesntExist()) {
            return [
                'key' => 'first-list',
                'icon' => 'fa-lightbulb-on',
                'text' => 'Create a scenery list to fill the map with your own data.',
                'link' => ['label' => 'Create list', 'href' => route('list.create', absolute: false)],
            ];
        }

        return null;
    }
}
