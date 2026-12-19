<?php

namespace App\Helpers;

use Sentry\Breadcrumb;
use Sentry\Event;

class SentryHelper
{
    /**
     * Sentry records the query string of every request we make, and AirLabs takes its API key there
     */
    public static function withoutOutgoingQueries(Event $event): Event
    {
        $event->setBreadcrumb(array_map(fn (Breadcrumb $breadcrumb) => $breadcrumb->withoutMetadata('http.query'), $event->getBreadcrumbs()));

        // A span's data can be overwritten, but not removed
        foreach ($event->getSpans() as $span) {
            if ($span->getData('http.query')) {
                $span->setData(['http.query' => '[Filtered]']);
            }
        }

        return $event;
    }
}
