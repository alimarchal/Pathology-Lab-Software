<?php

namespace Tests\Feature\Lab;

use App\Services\Lab\NotificationInbox;
use Tests\TestCase;

/** Every stored event name is the name preferences and permissions use; a different spelling makes "switch off" silently do nothing. */
class NotificationNamesTest extends TestCase
{
    public function test_stored_event_names_match_the_catalogue(): void
    {
        foreach (NotificationInbox::EVENTS as $event => $class) {
            $this->assertSame($event, $class::event(), $class);
        }
    }
}
