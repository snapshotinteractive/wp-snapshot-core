<?php

namespace Snapshot\Mail;

use Snapshot\System\Panel;

class Admin
{
    private const PER_PAGE = 50;

    public function __construct(private Mailer $mailer) {}

    public function boot(): void
    {
        foreach (['save', 'test', 'check', 'resend', 'delete', 'clear', 'export', 'alert_test'] as $action) {
            add_action("admin_post_snapshot_mail_{$action}", [$this, lcfirst(str_replace('_', '', ucwords($action, '_')))]);
        }

        add_action('wp_dashboard_setup', [$this, 'widget']);
    }

    public function data(): array
    {
        $settings = $this->mailer->settings();
        $log = $this->mailer->log();
        $sections = snap_mail_sections();
        $section = sanitize_key((string) ($_GET['section'] ?? 'delivery'));
        $section = array_key_exists($section, $sections) ? $section : 'delivery';
        $fields = [];

        foreach ($settings->schema() as $key => $field) {
            if (($field['section'] ?? '') !== $section) {
                continue;
            }

            $fields[$key] = $field + [
                'key' => $key,
                'value' => $field['type'] === 'secret' ? '' : $settings->get($key),
                'hint' => $field['type'] === 'secret' ? $settings->hint($key) : '',
                'locked' => $settings->locked($key),
                'constant' => $settings->constant($key),
                'inherited' => match ($key) {
                    'from_email' => Message::defaultFrom(),
                    'from_name' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                    default => '',
                },
                'topic' => '',
            ];
        }

        $status = sanitize_key((string) ($_GET['status'] ?? ''));
        $filters = array_filter([
            'status' => array_key_exists($status, snap_mail_statuses()) ? $status : '',
            'search' => sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? ''))),
        ]);
        $page = max(1, (int) ($_GET['paged'] ?? 1));
        $entry = (int) ($_GET['entry'] ?? 0);

        return $log->query($filters, $page, self::PER_PAGE) + [
            'ready' => $log->ready(),
            'transport' => $this->mailer->transport(),
            'transports' => snap_mail_transports(),
            'keySet' => $settings->string('brevo_key') !== '',
            'keyLocked' => $settings->locked('brevo_key'),
            'from' => Message::format([array_filter(['email' => $this->mailer->filterFrom(Message::defaultFrom()), 'name' => $this->mailer->filterFromName('WordPress')])]),
            'logging' => $settings->bool('log'),
            'retention' => $settings->int('retention_days'),
            'week' => $log->stats(7),
            'lastFailed' => $log->last('failed'),
            'connection' => $this->mailer->connection(),
            'keyUnreadable' => $settings->unreadable('brevo_key'),
            'senderVerified' => $this->mailer->senderVerified(),
            'alertsOn' => $settings->bool('alert_failures') || $settings->bool('alert_fallback'),
            'alertRecipients' => $this->mailer->alerts()->recipients(),
            'alertChannels' => $this->mailer->alerts()->channels(),
            'sections' => $sections,
            'section' => $section,
            'fields' => $fields,
            'filters' => $filters + ['status' => '', 'search' => ''],
            'statuses' => snap_mail_statuses(),
            'page' => $page,
            'entry' => $entry ? $log->find($entry) : null,
            'me' => (string) wp_get_current_user()->user_email,
            'saveNonce' => wp_nonce_field('snapshot_mail_save', '_wpnonce', true, false),
            'testNonce' => wp_nonce_field('snapshot_mail_test', '_wpnonce', true, false),
            'checkNonce' => wp_nonce_field('snapshot_mail_check', '_wpnonce', true, false),
            'resendNonce' => wp_nonce_field('snapshot_mail_resend', '_wpnonce', true, false),
            'deleteNonce' => wp_nonce_field('snapshot_mail_delete', '_wpnonce', true, false),
            'clearNonce' => wp_nonce_field('snapshot_mail_clear', '_wpnonce', true, false),
            'exportNonce' => wp_nonce_field('snapshot_mail_export', '_wpnonce', true, false),
            'alertNonce' => wp_nonce_field('snapshot_mail_alert_test', '_wpnonce', true, false),
        ];
    }

    public function save(): void
    {
        $this->guard('snapshot_mail_save');

        $section = sanitize_key((string) ($_POST['section'] ?? ''));

        if (! array_key_exists($section, snap_mail_sections())) {
            $this->back(__('Settings not saved: the section was missing from the request.', 'snapshot-core'), ['section' => 'delivery'], 'error');
        }

        $changed = $this->mailer->settings()->save(wp_unslash((array) ($_POST['snapshot_mail'] ?? [])), $section);

        if ($changed) {
            $this->mailer->activity('mail.settings_changed', 'Changed: '.implode(', ', $changed), ['section' => $section, 'changed' => $changed, 'source' => 'wp-admin']);
        }

        $message = $changed ? __('Settings saved.', 'snapshot-core') : __('No changes.', 'snapshot-core');
        $type = 'success';
        $hasKey = $this->mailer->settings()->string('brevo_key') !== '';

        if ($section === 'delivery' && $hasKey && (array_intersect($changed, ['brevo_key', 'transport']) !== [] || ! $this->mailer->connection())) {
            $connection = $this->mailer->verify();
            $message .= ' '.($connection['ok']
                ? sprintf(__('Brevo accepted the key for %s.', 'snapshot-core'), $connection['email'])
                : sprintf(__('Brevo refused the key: %s', 'snapshot-core'), $connection['error']));
            $type = $connection['ok'] ? $type : 'error';
        }

        if ($this->mailer->transport() === 'brevo' && ! $hasKey) {
            $message .= ' '.__('Brevo is chosen but no API key is set, so every email will fall back to the server or fail.', 'snapshot-core');
            $type = 'error';
        } elseif ($this->mailer->senderVerified() === false) {
            $message .= ' '.__('The From address is not one of the senders in Brevo. Brevo refuses it unless its whole domain is authenticated there.', 'snapshot-core');
            $type = 'error';
        }

        $this->back($message, ['section' => $section], $type);
    }

    public function test(): void
    {
        $this->guard('snapshot_mail_test');

        $to = sanitize_email(wp_unslash((string) ($_POST['to'] ?? '')));

        if (! is_email($to)) {
            $this->back(__('Enter a valid address to send the test to.', 'snapshot-core'), [], 'error');
        }

        $sent = $this->mailer->test($to, ! empty($_POST['html']));
        $error = $this->mailer->lastError();

        if (! $sent) {
            $this->back(sprintf(__('The test email was not sent: %s', 'snapshot-core'), $error ?: __('unknown error', 'snapshot-core')), [], 'error');
        }

        $this->back($error !== ''
            ? sprintf(__('Sent to %1$s by the server, after Brevo failed: %2$s', 'snapshot-core'), $to, $error)
            : sprintf(__('Test email sent to %s. Check the inbox and the spam folder.', 'snapshot-core'), $to), [], $error !== '' ? 'error' : 'success');
    }

    public function check(): void
    {
        $this->guard('snapshot_mail_check');

        $connection = $this->mailer->verify();

        $this->back($connection['ok'] ? sprintf(__('Brevo accepted the key for %s.', 'snapshot-core'), $connection['email']) : sprintf(__('Brevo refused: %s', 'snapshot-core'), $connection['error']), [], $connection['ok'] ? 'success' : 'error');
    }

    public function resend(): void
    {
        $this->guard('snapshot_mail_resend');

        $result = $this->mailer->resend((int) ($_POST['entry'] ?? 0));
        $this->back($result['message'], [], $result['ok'] ? 'success' : 'error');
    }

    public function delete(): void
    {
        $this->guard('snapshot_mail_delete');

        $deleted = $this->mailer->log()->delete((int) ($_POST['entry'] ?? 0));
        $this->back($deleted ? __('Entry deleted.', 'snapshot-core') : __('That entry was already gone.', 'snapshot-core'), [], $deleted ? 'success' : 'error');
    }

    public function clear(): void
    {
        $this->guard('snapshot_mail_clear');

        $total = $this->mailer->log()->clear();
        $this->mailer->activity('mail.log_cleared', sprintf('%d entries deleted', $total), ['total' => $total]);
        $this->back(sprintf(_n('%s entry deleted.', '%s entries deleted.', $total, 'snapshot-core'), number_format_i18n($total)));
    }

    public function alertTest(): void
    {
        $this->guard('snapshot_mail_alert_test');

        $result = $this->mailer->alerts()->test();

        if ($result['channels'] === []) {
            $this->back(__('No test alert sent: there is no recipient and no webhook.', 'snapshot-core'), ['section' => 'alerts'], 'error');
        }

        $this->back($result['ok']
            ? sprintf(__('Test alert sent by %s.', 'snapshot-core'), implode(__(' and ', 'snapshot-core'), array_map(fn ($channel) => $channel === 'email' ? __('email', 'snapshot-core') : __('webhook', 'snapshot-core'), $result['channels'])))
            : __('The test alert did not go out. Check the email log and the webhook address.', 'snapshot-core'), ['section' => 'alerts'], $result['ok'] ? 'success' : 'error');
    }

    public function export(): void
    {
        $this->guard('snapshot_mail_export');

        $log = $this->mailer->log();

        if (! $log->ready()) {
            wp_die(esc_html__('The email log is not available.', 'snapshot-core'));
        }

        $status = sanitize_key((string) ($_POST['status'] ?? ''));
        $filters = array_filter([
            'status' => array_key_exists($status, snap_mail_statuses()) ? $status : '',
            'search' => sanitize_text_field(wp_unslash((string) ($_POST['s'] ?? ''))),
        ]);

        $this->mailer->activity('mail.log_exported', 'Email log downloaded as CSV', ['filters' => $filters]);

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="email-log-'.gmdate('Ymd-His').'.csv"');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['id', 'time_utc', 'status', 'through', 'to', 'from', 'subject', 'brevo_message_id', 'error', 'attachments', 'resend_of']);

        for ($page = 1; $page <= 200; $page++) {
            $result = $log->query($filters, $page, 500);

            foreach ($result['rows'] as $row) {
                fputcsv($out, array_map(fn ($value) => preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'".$value : $value, [
                    $row->id,
                    $row->created_at,
                    $row->status,
                    $row->transport,
                    $row->recipients,
                    $row->sender,
                    $row->subject,
                    $row->message_id,
                    (string) $row->error,
                    $row->attachments ? implode(', ', (array) json_decode($row->attachments, true)) : '',
                    (int) $row->resent_of ?: '',
                ]));
            }

            if ($page >= $result['pages']) {
                break;
            }
        }

        fclose($out);
        exit;
    }

    public function widget(): void
    {
        if (! current_user_can(Panel::CAPABILITY)) {
            return;
        }

        wp_add_dashboard_widget('snapshot_mail', __('Email delivery', 'snapshot-core'), function () {
            $log = $this->mailer->log();
            $transport = $this->mailer->transport();
            $hasKey = $this->mailer->settings()->string('brevo_key') !== '';
            $day = $log->stats(1);
            $connection = $this->mailer->connection();
            $level = match (true) {
                $transport === 'brevo' && (! $hasKey || ($connection && ! $connection['ok'])) => 'critical',
                ($day['failed'] ?? 0) > 0 => 'critical',
                $transport === 'simulate' || ($transport === 'default' && wp_get_environment_type() === 'production') => 'warning',
                default => 'ok',
            };

            try {
                echo \Roots\view('snapshot::system.mail-widget', [
                    'level' => $level,
                    'transport' => $transport,
                    'transports' => snap_mail_transports(),
                    'hasKey' => $hasKey,
                    'connection' => $connection,
                    'day' => $day,
                    'week' => $log->stats(7),
                    'recent' => $log->ready() ? $log->query(['status' => 'failed'], 1, 3)['rows'] : [],
                    'ready' => $log->ready(),
                    'base' => Panel::url('mail'),
                ])->render();
            } catch (\Throwable $e) {
                printf('<p>%s</p>', esc_html__('The email widget could not load. Open Snapshot, Email.', 'snapshot-core'));
            }
        });
    }

    private function guard(string $action): void
    {
        if (! current_user_can(Panel::CAPABILITY)) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'snapshot-core'), 403);
        }

        check_admin_referer($action);
    }

    private function back(string $message, array $args = [], string $type = 'success'): never
    {
        set_transient('snapshot_system_flash_'.get_current_user_id(), ['message' => $message, 'type' => $type], MINUTE_IN_SECONDS);
        wp_safe_redirect(Panel::url('mail', $args));
        exit;
    }
}
