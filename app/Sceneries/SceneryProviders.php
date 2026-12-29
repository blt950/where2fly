<?php

namespace App\Sceneries;

class SceneryProviders
{
    /**
     * @return list<SceneryProvider> in order of preference
     */
    public static function all(): array
    {
        return array_map(fn (string $class) => app($class), config('sceneries.providers'));
    }

    /**
     * @return list<SceneryProvider>
     */
    public static function enabled(): array
    {
        return array_values(array_filter(self::all(), fn (SceneryProvider $provider) => $provider->enabled()));
    }

    /**
     * Every provider's source, enabled or not: a row with one of these is not another provider's to take.
     *
     * @return list<string>
     */
    public static function sources(): array
    {
        return array_map(fn (SceneryProvider $provider) => $provider->source(), self::all());
    }

    /**
     * The provider's own id in a link, if it's one of its links.
     */
    public static function referenceIn(SceneryProvider $provider, ?string $link): ?string
    {
        $pattern = $provider->linkPattern();

        return $pattern && $link && preg_match('~' . $pattern . '~i', $link, $match) ? $match[1] : null;
    }

    /**
     * A form in which two links to the same scenery are equal: a provider's own links differ in slug and path.
     */
    public static function comparableLink(?string $link): ?string
    {
        if (! $link) {
            return null;
        }

        foreach (self::all() as $provider) {
            if ($reference = self::referenceIn($provider, $link)) {
                return $provider->source() . '#' . $reference;
            }
        }

        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($link, PHP_URL_HOST)));

        return $host . rtrim((string) parse_url($link, PHP_URL_PATH), '/');
    }
}
