<?php

namespace Snapshot\Mail;

use WP_Error;

class Mailer
{
    public const DAILY = 'snapshot_mail_daily';

    public const CONNECTION = 'snapshot_mail_brevo';

    private const PRIVATE_FILTERS = [
        'retrieve_password_notification_email',
        'wp_new_user_notification_email',
        'new_user_email_content',
        'user_request_action_email_content',
        'recovery_mode_email',
        'new_admin_email_content',
    ];

    private static ?self $instance = null;

    private ?Settings $settings = null;

    private ?Log $log = null;

    private ?Admin $admin = null;

    private ?Alerts $alerts = null;

    private bool $booted = false;

    private bool $private = false;

    private bool $handling = false;

    private ?string $fallbackError = null;

    private int $resentOf = 0;

    private string $lastError = '';

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        add_filter('wp_mail_from', [$this, 'filterFrom'], 99);
        add_filter('wp_mail_from_name', [$this, 'filterFromName'], 99);
        add_filter('pre_wp_mail', [$this, 'intercept'], 99, 2);
        add_action('wp_mail_succeeded', [$this, 'succeeded']);
        add_action('wp_mail_failed', [$this, 'failed']);
        add_action('snap/mail/private', [$this, 'markPrivate']);

        foreach (self::PRIVATE_FILTERS as $filter) {
            add_filter($filter, function ($value) {
                $this->markPrivate();

                return $value;
            }, 99);
        }

        add_action('init', [$this, 'schedule']);
        add_action(self::DAILY, [$this, 'daily']);
        $this->alerts()->boot();
        add_action('switch_theme', fn () => wp_clear_scheduled_hook(self::DAILY));

        if (defined('WP_CLI') && WP_CLI) {
            Cli::register($this);
        }

        if (is_admin()) {
            $this->admin()->boot();
        }
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings;
    }

    public function log(): Log
    {
        if ($this->log === null) {
            $this->log = new Log;
            $this->log->ensure();
        }

        return $this->log;
    }

    public function admin(): Admin
    {
        return $this->admin ??= new Admin($this);
    }

    public function alerts(): Alerts
    {
        return $this->alerts ??= new Alerts($this);
    }

    public function verify(): array
    {
        $brevo = $this->brevo();
        $account = $brevo->account();
        $connection = $account + [
            'senders' => $account['ok'] ? $brevo->senders() : [],
            'checked' => time(),
            'fingerprint' => $this->fingerprint(),
        ];

        update_option(self::CONNECTION, $connection, false);

        return $connection;
    }

    public function connection(): ?array
    {
        $connection = get_option(self::CONNECTION);

        return is_array($connection) && ($connection['fingerprint'] ?? '') === $this->fingerprint() ? $connection : null;
    }

    public function senderVerified(): ?bool
    {
        $connection = $this->connection();
        $from = strtolower($this->settings()->string('from_email'));

        if (! $connection || ! $connection['ok'] || $from === '' || ($connection['senders'] ?? []) === []) {
            return null;
        }

        return in_array($from, array_column($connection['senders'], 'email'), true);
    }

    public function brevo(): Brevo
    {
        return new Brevo($this->settings()->string('brevo_key'));
    }

    public function fingerprint(): string
    {
        $key = $this->settings()->string('brevo_key');

        return $key === '' ? '' : substr(hash('sha256', $key), 0, 16);
    }

    public function transport(): string
    {
        $transport = $this->settings()->string('transport');

        return array_key_exists($transport, snap_mail_transports()) ? $transport : 'default';
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    public function markPrivate(): void
    {
        $this->private = true;
    }

    public function filterFrom($email): string
    {
        $configured = $this->settings()->string('from_email');

        if ($configured === '' || ! is_email($configured)) {
            return (string) $email;
        }

        return $this->settings()->bool('force_from') || $email === '' || $email === Message::defaultFrom() ? $configured : (string) $email;
    }

    public function filterFromName($name): string
    {
        $configured = $this->settings()->string('from_name');

        if ($configured === '' && $this->settings()->string('from_email') === '') {
            return (string) $name;
        }

        $configured = $configured !== '' ? $configured : wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);

        return $this->settings()->bool('force_from') || $name === '' || $name === 'WordPress' ? $configured : (string) $name;
    }

    public function intercept($return, $atts)
    {
        if ($return !== null || ! is_array($atts)) {
            return $return;
        }

        $transport = $this->transport();

        if ($transport === 'default') {
            return null;
        }

        $message = Message::fromWpMail($atts);
        $private = $this->consumePrivate($atts);

        if ($transport === 'simulate') {
            $this->record($message, ['status' => 'simulated', 'transport' => 'simulate'], $private);
            $this->announce('wp_mail_succeeded', $atts);

            return true;
        }

        $result = $this->brevo()->send($message);

        if ($result['ok']) {
            $this->record($message, ['status' => 'sent', 'transport' => 'brevo', 'id' => $result['id']], $private);
            $this->announce('wp_mail_succeeded', $atts);

            return true;
        }

        if ($this->settings()->bool('fallback')) {
            $this->fallbackError = $result['error'];
            $this->private = $private;
            $this->activity('mail.fallback', sprintf('Brevo did not send "%s" to %s, so the server sent it: %s', $message->subject, $message->recipients(), $result['error']));

            return null;
        }

        $this->record($message, ['status' => 'failed', 'transport' => 'brevo', 'error' => $result['error']], $private);
        $this->activity('mail.failed', sprintf('"%s" to %s: %s', $message->subject, $message->recipients(), $result['error']));
        $this->announce('wp_mail_failed', new WP_Error('wp_mail_failed', $result['error'], $atts));

        return false;
    }

    public function succeeded($data): void
    {
        if ($this->handling || ! is_array($data)) {
            return;
        }

        $error = $this->fallbackError !== null ? 'Brevo: '.$this->fallbackError : '';
        $this->record(Message::fromWpMail($data), ['status' => 'sent', 'transport' => $this->fallbackError !== null ? 'fallback' : 'server', 'error' => $error], $this->consumePrivate($data));
    }

    public function failed($error): void
    {
        if ($this->handling || ! $error instanceof WP_Error) {
            return;
        }

        $data = (array) $error->get_error_data();
        $message = Message::fromWpMail($data);
        $reason = trim(($this->fallbackError !== null ? 'Brevo: '.$this->fallbackError.' Server: ' : '').$error->get_error_message());
        $transport = $this->fallbackError !== null ? 'fallback' : 'server';

        $this->record($message, ['status' => 'failed', 'transport' => $transport, 'error' => $reason], $this->consumePrivate($data));
        $this->activity('mail.failed', sprintf('"%s" to %s: %s', $message->subject, $message->recipients(), $reason));
    }

    public function test(string $to, bool $html): bool
    {
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $route = snap_mail_transports()[$this->transport()] ?? $this->transport();
        $lines = [
            sprintf(__('This is a test email from %s.', 'snapshot-core'), home_url('/')),
            sprintf(__('It was sent through: %s.', 'snapshot-core'), $route),
            sprintf(__('Sent at %s.', 'snapshot-core'), wp_date('Y-m-d H:i:s T')),
        ];

        $body = $html
            ? '<!doctype html><html><body style="font-family:sans-serif;line-height:1.5"><h1 style="font-size:20px">'.esc_html(__('Email works', 'snapshot-core')).'</h1><p>'.implode('</p><p>', array_map('esc_html', $lines)).'</p></body></html>'
            : implode("\n\n", $lines);

        $sent = (bool) wp_mail($to, sprintf(__('[%s] Test email', 'snapshot-core'), $site), $body, $html ? ['Content-Type: text/html; charset=UTF-8'] : []);
        $this->activity('mail.test_sent', sprintf('Test email to %s: %s', $to, $sent ? 'sent' : 'not sent'), ['ok' => $sent]);

        return $sent;
    }

    public function resend(int $id): array
    {
        $row = $this->log()->find($id);

        if (! $row) {
            return ['ok' => false, 'message' => __('That email is no longer in the log.', 'snapshot-core')];
        }

        if ((int) $row->private || $row->body === null) {
            return ['ok' => false, 'message' => __('That email cannot be resent: its message was not stored.', 'snapshot-core')];
        }

        $headers = array_values(array_filter(explode("\n", (string) $row->headers), fn ($line) => stripos($line, 'Bcc:') !== 0));
        $this->resentOf = $id;
        $sent = (bool) wp_mail(array_map('trim', explode(',', (string) $row->recipients)), (string) $row->subject, (string) $row->body, $headers);
        $this->resentOf = 0;

        $this->activity('mail.resent', sprintf('"%s" to %s: %s', $row->subject, $row->recipients, $sent ? 'sent' : 'not sent'), ['id' => $id, 'ok' => $sent]);

        return $sent
            ? ['ok' => true, 'message' => $row->attachments ? __('Resent, without its attachments: the log keeps only their names.', 'snapshot-core') : __('Resent.', 'snapshot-core')]
            : ['ok' => false, 'message' => sprintf(__('Not resent: %s', 'snapshot-core'), $this->lastError ?: __('unknown error', 'snapshot-core'))];
    }

    public function schedule(): void
    {
        if (! wp_next_scheduled(self::DAILY)) {
            wp_schedule_event(time() + 3 * MINUTE_IN_SECONDS, 'daily', self::DAILY);
        }
    }

    public function daily(): void
    {
        $this->log()->prune($this->settings()->int('retention_days'));
    }

    public function activity(string $event, string $message, array $context = []): void
    {
        if (function_exists('snap_security_log')) {
            snap_security_log($event, mb_substr($message, 0, 250), $context);
        }
    }

    private function record(Message $message, array $result, bool $private): void
    {
        $this->lastError = (string) ($result['error'] ?? '');
        $this->fallbackError = null;
        $resentOf = $this->resentOf;

        $id = $this->settings()->bool('log') ? $this->log()->record($message, $result, $this->settings()->bool('log_body'), $private, $resentOf) : 0;

        if ($result['status'] === 'failed' || $result['transport'] === 'fallback') {
            $this->alerts()->failure($message, $result, $id);
        }
    }

    private function consumePrivate(array $atts): bool
    {
        $private = $this->private;
        $this->private = false;

        return (bool) apply_filters('snap/mail/private_message', $private, $atts);
    }

    private function announce(string $hook, $payload): void
    {
        $this->handling = true;
        do_action($hook, $payload);
        $this->handling = false;
    }
}
