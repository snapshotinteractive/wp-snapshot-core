<?php

use Snapshot\Mail\Mailer;

function snap_mail(): Mailer
{
    return Mailer::instance();
}

add_filter('snap/security/event_types', fn (array $types) => $types + snap_mail_event_types());
add_filter('snap/activity/categories', fn (array $categories) => $categories + ['mail' => 'Email']);
add_filter('snap/system/tabs', fn (array $tabs) => array_slice($tabs, 0, 3, true) + ['mail' => 'Email'] + $tabs);

Mailer::instance()->boot();
