<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

/**
 * Every navigation link, defined once. The shell's header, bottom nav and footer (shell/Menu,
 * BottomNav, Footer) only lay this out.
 */
class NavigationHelper
{
    public static function build(): array
    {
        $user = Auth::user();

        $main = [
            self::link('search', 'Search', self::path('front'), 'fa-search', ['front*', 'search*'], shell: true),
            self::link('top', 'Top List', self::path('top'), 'fa-star', ['top*'], shell: true),
            self::link('scenery', 'Scenery', self::path('scenery'), 'fa-map', ['scenery', 'scenery.filtered'], shell: true),
        ];

        // Shared by AdminVariables / FeedbackVariables, which run before any view or Inertia response renders
        $feedback = [
            ...self::link('feedback', 'Feedback', self::path('feedback'), 'fa-message', ['feedback*'], shell: true),
            'unread' => (bool) View::shared('unreadFeedback'),
        ];

        $account = $user ? [
            'label' => $user->username,
            'notifications' => (int) View::shared('hasNotifications', 0),
            'items' => array_values(array_filter([
                self::link('settings', 'Settings', self::path('user.account'), 'fa-gear', ['user.account'], shell: true),
                self::link('lists', 'My Lists', self::path('list.index'), 'fa-clipboard-list', ['list.*'], shell: true),
                $user->can('showAdmin', $user::class) ? self::link('admin', 'Admin', self::path('admin'), 'fa-shield-halved', ['admin'], shell: true) : null,
                self::link('logout', 'Logout', self::path('user.logout'), 'fa-right-from-bracket', []),
            ])),
        ] : null;

        if ($account) {
            $account['active'] = collect($account['items'])->contains('active', true);
        }

        $login = $user ? null : self::link('login', 'Login', self::path('login'), 'fa-lock', ['login', 'register', 'account.recovery', 'password.reset'], shell: true);

        $community = [
            self::external('discord', 'Discord', 'https://discord.gg/UkFg9Yy4gP', 'fab fa-discord'),
            self::external('github', 'GitHub', 'https://github.com/blt950/where2fly', 'fab fa-github'),
            self::external('donate', 'Buy me a coffee', 'https://ko-fi.com/X7X21V3MEX', null),
        ];

        $info = [
            self::link('about', 'About', self::path('about'), null, ['about'], shell: true),
            self::link('changelog', 'Changelog', self::path('changelog'), null, ['changelog'], shell: true),
            self::link('privacy', 'Privacy Policy', self::path('privacy'), null, ['privacy'], shell: true),
            self::link('api', 'API', self::path('api'), null, ['api'], shell: true),
        ];

        return [
            'main' => $main,
            'feedback' => $feedback,
            'account' => $account,
            'login' => $login,
            'community' => $community,
            'info' => $info,
            // Everything behind the bottom nav's "More": it lights up when one of these is the page
            'moreActive' => $feedback['active'] || ($account['active'] ?? false) || ($login['active'] ?? false)
                || collect($info)->contains('active', true),
            'version' => config('app.version'),
        ];
    }

    /**
     * Relative, so the links also work in the efbX app, which runs on another origin
     */
    private static function path(string $name): string
    {
        return route($name, absolute: false);
    }

    /**
     * `shell`: the target is an Inertia page, so the shell links to it client-side and keeps the map
     */
    private static function link(string $key, string $label, string $href, ?string $icon, array $active, bool $shell = false): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'href' => $href,
            'icon' => $icon,
            'active' => $active !== [] && Route::is(...$active),
            'shell' => $shell,
            'external' => false,
        ];
    }

    private static function external(string $key, string $label, string $href, ?string $icon): array
    {
        return ['key' => $key, 'label' => $label, 'href' => $href, 'icon' => $icon, 'active' => false, 'shell' => false, 'external' => true];
    }
}
