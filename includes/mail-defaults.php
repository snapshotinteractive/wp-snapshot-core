<?php

function snap_mail_transports(): array
{
    return snap_filter('snap/mail/transports', [
        'default' => 'The server (PHP mail), as WordPress does',
        'brevo' => 'Brevo, through its API',
        'simulate' => 'Nowhere: log each email but send none',
    ]);
}

function snap_mail_settings_schema(): array
{
    return snap_filter('snap/mail/settings', [
        'transport' => ['section' => 'delivery', 'type' => 'select', 'default' => 'default', 'choices' => snap_mail_transports(), 'label' => 'Send email through', 'help' => 'Brevo sends from a verified domain, so mail reaches inboxes and not spam. Nowhere suits a staging copy: nothing leaves the site, and every email still shows in the log.'],
        'brevo_key' => ['section' => 'delivery', 'type' => 'secret', 'default' => '', 'label' => 'Brevo API key', 'help' => 'A v3 API key from Brevo, under SMTP and API, API keys. It starts with xkeysib-. Not the SMTP key. It is stored encrypted, and Brevo is asked to confirm it when you save.'],
        'from_email' => ['section' => 'delivery', 'type' => 'text', 'default' => '', 'label' => 'From address', 'help' => 'An address on a domain verified in Brevo, under Senders, domains and dedicated IPs. Leave blank to keep the WordPress default.'],
        'from_name' => ['section' => 'delivery', 'type' => 'text', 'default' => '', 'label' => 'From name', 'help' => 'Leave blank to use the site title.'],
        'force_from' => ['section' => 'delivery', 'type' => 'bool', 'default' => true, 'label' => 'Use this sender for every email', 'help' => 'Replaces the sender that a form or plugin sets, so Brevo never refuses an unverified address. A Reply-To the plugin sets is kept, so replies still reach the person who filled in the form.'],
        'fallback' => ['section' => 'delivery', 'type' => 'bool', 'default' => true, 'label' => 'Fall back to the server if Brevo fails', 'help' => 'If Brevo refuses an email or cannot be reached, the server sends it instead, so sign in codes and password resets still arrive. The log notes the Brevo error.'],

        'log' => ['section' => 'logging', 'type' => 'bool', 'default' => true, 'label' => 'Keep an email log', 'help' => 'Records every email the site sends: who to, the subject, the result and any error.'],
        'log_body' => ['section' => 'logging', 'type' => 'bool', 'default' => true, 'label' => 'Keep the message', 'help' => 'Stores the body and headers so you can read and resend an email. Sign in codes, password resets and other emails with a private link are never stored.'],
        'retention_days' => ['section' => 'logging', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365, 'label' => 'Keep entries for (days)', 'help' => 'Older entries are deleted each night.'],

        'alert_failures' => ['section' => 'alerts', 'type' => 'bool', 'default' => true, 'label' => 'Alert when an email fails', 'help' => 'Sends an alert when an email is not sent. The first failure goes out at once. Later failures within 15 minutes are grouped into one follow up alert, so a broken key cannot flood an inbox.'],
        'alert_fallback' => ['section' => 'alerts', 'type' => 'bool', 'default' => true, 'label' => 'Alert when Brevo fails but the server sends', 'help' => 'The email still arrived, but Brevo refused it or could not be reached. Usually an expired key, a sender that is not verified, or no credits left.'],
        'alert_recipients' => ['section' => 'alerts', 'type' => 'emails', 'default' => '', 'label' => 'Email alerts to', 'help' => 'Addresses separated by commas. Leave blank to use the Security alert recipients, then the site admin email. If email itself is broken, these alerts may not arrive either, so add a webhook below.'],
        'alert_webhook' => ['section' => 'alerts', 'type' => 'secret', 'format' => 'url', 'default' => '', 'label' => 'Chat webhook', 'help' => 'Optional. A Slack, Discord or Google Chat incoming webhook address (https). Alerts posted here arrive even when no email can be sent. Stored encrypted.'],
    ]);
}

function snap_mail_sections(): array
{
    return snap_filter('snap/mail/sections', [
        'delivery' => ['label' => 'Delivery', 'intro' => 'How the site sends email. The default changes nothing: the server sends, as WordPress does on its own.'],
        'alerts' => ['label' => 'Failure alerts', 'intro' => 'Who hears about it when the site cannot send email. Alerts about the alerts are never sent, so a failed alert email cannot loop.'],
        'logging' => ['label' => 'Email log', 'intro' => 'What the log keeps and for how long. It records mail sent by any route, Brevo or the server.'],
    ]);
}

function snap_mail_statuses(): array
{
    return snap_filter('snap/mail/statuses', [
        'sent' => 'Sent',
        'failed' => 'Failed',
        'simulated' => 'Not sent (simulated)',
    ]);
}

function snap_mail_event_types(): array
{
    return snap_filter('snap/mail/event_types', [
        'mail.settings_changed' => ['severity' => 'notice', 'label' => 'Email settings changed'],
        'mail.failed' => ['severity' => 'warning', 'label' => 'Email not sent'],
        'mail.fallback' => ['severity' => 'warning', 'label' => 'Brevo failed, server sent'],
        'mail.test_sent' => ['severity' => 'info', 'label' => 'Test email sent'],
        'mail.resent' => ['severity' => 'info', 'label' => 'Email resent'],
        'mail.alert_sent' => ['severity' => 'info', 'label' => 'Email failure alert sent'],
        'mail.log_exported' => ['severity' => 'notice', 'label' => 'Email log exported'],
        'mail.log_cleared' => ['severity' => 'notice', 'label' => 'Email log cleared'],
    ]);
}
