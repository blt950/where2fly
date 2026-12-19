<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\TestWith;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\Tracing\Span;
use Tests\TestCase;

class SentryTest extends TestCase
{
    #[TestWith(['before_send'])]
    #[TestWith(['before_send_transaction'])]
    public function test_the_query_of_an_outgoing_request_is_never_sent(string $hook): void
    {
        $data = ['url' => 'https://airlabs.co/api/v9/flights', 'http.query' => 'api_key=secret'];
        $event = Event::createEvent()
            ->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', null, $data)])
            ->setSpans([(new Span)->setData($data)]);

        $sent = call_user_func(config("sentry.{$hook}"), $event);

        $this->assertSame(['url' => $data['url']], $sent->getBreadcrumbs()[0]->getMetadata());
        $this->assertSame(['url' => $data['url'], 'http.query' => '[Filtered]'], $sent->getSpans()[0]->getData());
    }
}
