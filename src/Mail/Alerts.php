<?php

namespace Snapshot\Mail;

class Alerts
{
    public const QUEUE = 'snapshot_mail_alert_queue';

    public const LOCK = 'snapshot_mail_alert_lock';

    public const FLUSH = 'snapshot_mail_alert_flush';

    private const WINDOW = 15 * MINUTE_IN_SECONDS;

    private const QUEUE_LIMIT = 50;

    private bool $sending = false;

    public function __construct(private Mailer $mailer) {}

    public function boot(): void
    {
        add_action(self::FLUSH, [$this, 'flush']);
    }

    public function sending(): bool
    {
        return $this->sending;
    }

    public function recipients(): array
    {
        $own = array_filter(array_map('trim', explode(',', $this->mailer->settings()->string('alert_recipients'))), 'is_email');

        if ($own !== []) {
            return array_values($own);
        }

        if (function_exists('snap_security')) {
            return snap_security()->alerts()->recipients();
        }

        return array_values(array_filter([get_option('admin_email')], 'is_email'));
    }

    public function failure(Message $message, array $result, int $id): void
    {
        if ($this->sending) {
            return;
        }

        $settings = $this->mailer->settings();
        $fallback = ($result['transport'] ?? '') === 'fallback' && ($result['status'] ?? '') === 'sent';

        if ($fallback ? ! $settings->bool('alert_fallback') : ! $settings->bool('alert_failures')) {
            return;
        }

        $queue = (array) get_option(self::QUEUE, []);
        $queue[] = [
            'at' => time(),
            'kind' => $fallback ? 'fallback' : 'failed',
            'to' => mb_substr($message->recipients(), 0, 200),
            'subject' => mb_substr($message->subject, 0, 200),
            'error' => mb_substr((string) ($result['error'] ?? ''), 0, 500),
            'id' => $id,
        ];
        update_option(self::QUEUE, array_slice($queue, -self::QUEUE_LIMIT), false);

        $until = (int) get_transient(self::LOCK);

        if ($until > time()) {
            if (! wp_next_scheduled(self::FLUSH)) {
                wp_schedule_single_event($until + 5, self::FLUSH);
            }

            return;
        }

        $this->flush();
    }

    public function flush(): bool
    {
        $queue = (array) get_option(self::QUEUE, []);

        if ($queue === []) {
            return false;
        }

        delete_option(self::QUEUE);
        set_transient(self::LOCK, time() + self::WINDOW, self::WINDOW);

        return $this->send($queue, false);
    }

    public function test(): array
    {
        return ['ok' => $this->send([[
            'at' => time(),
            'kind' => 'test',
            'to' => (string) wp_get_current_user()->user_email,
            'subject' => __('Test alert', 'snapshot-core'),
            'error' => __('This is a test. Nothing failed.', 'snapshot-core'),
            'id' => 0,
        ]], true), 'channels' => $this->channels()];
    }

    public function channels(): array
    {
        return array_keys(array_filter([
            'email' => $this->recipients() !== [],
            'webhook' => $this->mailer->settings()->string('alert_webhook') !== '',
        ]));
    }

    private function send(array $items, bool $test): bool
    {
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $failed = count(array_filter($items, fn ($item) => $item['kind'] === 'failed'));
        $fallback = count(array_filter($items, fn ($item) => $item['kind'] === 'fallback'));
        $title = match (true) {
            $test => sprintf(__('Test email alert from %s', 'snapshot-core'), $site),
            $failed > 0 => sprintf(_n('%1$d email was not sent on %2$s', '%1$d emails were not sent on %2$s', $failed, 'snapshot-core'), $failed, $site),
            default => sprintf(_n('Brevo failed for %1$d email on %2$s; the server sent it', 'Brevo failed for %1$d emails on %2$s; the server sent them', $fallback, 'snapshot-core'), $fallback, $site),
        };

        $lines = [$title, ''];

        foreach (array_slice($items, 0, 10) as $item) {
            $lines[] = sprintf('%s  %s  "%s" to %s', wp_date('j M H:i', (int) $item['at']), $item['kind'] === 'fallback' ? __('fallback', 'snapshot-core') : ($item['kind'] === 'test' ? __('test', 'snapshot-core') : __('failed', 'snapshot-core')), $item['subject'], $item['to']);

            if ($item['error'] !== '') {
                $lines[] = '    '.$item['error'];
            }
        }

        if (count($items) > 10) {
            $lines[] = sprintf(__('and %d more', 'snapshot-core'), count($items) - 10);
        }

        $lines[] = '';
        $lines[] = __('Review:', 'snapshot-core').' '.admin_url('admin.php?page=snapshot-system&tab=mail'.($test ? '' : '&status=failed'));
        $text = implode("\n", $lines);

        $this->sending = true;
        $sent = false;
        $recipients = $this->recipients();

        if ($recipients !== []) {
            $sent = (bool) wp_mail($recipients, "[{$site}] {$title}", $text."\n\n".home_url('/')."\n");
        }

        $webhook = $this->mailer->settings()->string('alert_webhook');

        if ($webhook !== '') {
            $response = wp_safe_remote_post($webhook, [
                'timeout' => 8,
                'headers' => ['content-type' => 'application/json'],
                'body' => wp_json_encode(['text' => $text, 'content' => mb_substr($text, 0, 1900)]),
            ]);
            $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            $sent = ($code >= 200 && $code < 300) || $sent;
        }

        $this->sending = false;
        $this->mailer->activity('mail.alert_sent', sprintf('%s (%s)', $title, $sent ? 'delivered' : 'not delivered'), ['items' => count($items), 'ok' => $sent, 'test' => $test]);

        return $sent;
    }
}
