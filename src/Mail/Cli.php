<?php

namespace Snapshot\Mail;

use WP_CLI;

class Cli
{
    public static function register(Mailer $mailer): void
    {
        WP_CLI::add_command('snap mail status', function () use ($mailer) {
            $settings = $mailer->settings();
            $week = $mailer->log()->stats(7);

            WP_CLI::log(sprintf('  %-16s %s', 'Transport', $mailer->transport()));
            WP_CLI::log(sprintf('  %-16s %s', 'Brevo API key', $settings->string('brevo_key') !== '' ? 'set '.$settings->hint('brevo_key').($settings->locked('brevo_key') ? ' (wp-config.php)' : '') : 'not set'));
            WP_CLI::log(sprintf('  %-16s %s', 'From', Message::format([array_filter(['email' => $mailer->filterFrom(Message::defaultFrom()), 'name' => $mailer->filterFromName('WordPress')])])));
            WP_CLI::log(sprintf('  %-16s %s', 'Fallback', $settings->bool('fallback') ? 'on' : 'off'));
            WP_CLI::log(sprintf('  %-16s %s', 'Log', $settings->bool('log') ? sprintf('on, %d days%s', $settings->int('retention_days'), $mailer->log()->ready() ? '' : ', table missing') : 'off'));
            WP_CLI::log(sprintf('  %-16s %d sent, %d failed, %d simulated', 'Last 7 days', $week['sent'] ?? 0, $week['failed'] ?? 0, $week['simulated'] ?? 0));
        }, ['shortdesc' => 'Show how the site sends email and the last week of results.']);

        WP_CLI::add_command('snap mail test', function ($args, $assoc) use ($mailer) {
            $to = (string) ($args[0] ?? '');

            if (! is_email($to)) {
                WP_CLI::error('Give an email address to send the test to.');
            }

            $sent = $mailer->test($to, ! empty($assoc['html']));
            $error = $mailer->lastError();

            if (! $sent) {
                WP_CLI::error('Not sent: '.($error ?: 'unknown error'));
            }

            $error !== '' ? WP_CLI::warning('Sent by the server after Brevo failed: '.$error) : WP_CLI::success("Sent to {$to} through {$mailer->transport()}.");
        }, [
            'shortdesc' => 'Send a test email.',
            'synopsis' => [
                ['type' => 'positional', 'name' => 'to', 'description' => 'The address to send to.'],
                ['type' => 'flag', 'name' => 'html', 'optional' => true, 'description' => 'Send an HTML message.'],
            ],
        ]);

        WP_CLI::add_command('snap mail check', function () use ($mailer) {
            $account = $mailer->verify();

            if (! $account['ok']) {
                WP_CLI::error($account['error']);
            }

            WP_CLI::success(sprintf('Brevo accepted the key. Account %s%s.%s', $account['email'], $account['company'] !== '' ? ' ('.$account['company'].')' : '', $account['credits'] !== '' ? ' Credits: '.$account['credits'].'.' : ''));

            if ($mailer->senderVerified() === false) {
                WP_CLI::warning('The From address is not in the Brevo senders: '.implode(', ', array_column($account['senders'], 'email')));
            }
        }, ['shortdesc' => 'Check the Brevo API key against the Brevo account.']);

        WP_CLI::add_command('snap mail log', function ($args, $assoc) use ($mailer) {
            $status = (string) ($assoc['status'] ?? '');
            $result = $mailer->log()->query(array_filter(['status' => $status, 'search' => (string) ($assoc['search'] ?? '')]), 1, max(1, min(500, (int) ($assoc['limit'] ?? 20))));
            $rows = array_map(fn ($row) => [
                'id' => $row->id,
                'time_utc' => $row->created_at,
                'status' => $row->status,
                'via' => $row->transport,
                'to' => $row->recipients,
                'subject' => $row->subject,
                'error' => (string) $row->error,
            ], $result['rows']);

            WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['id', 'time_utc', 'status', 'via', 'to', 'subject', 'error']);
        }, [
            'shortdesc' => 'List recent emails from the log.',
            'synopsis' => [
                ['type' => 'assoc', 'name' => 'status', 'optional' => true, 'options' => array_keys(snap_mail_statuses()), 'description' => 'Only this result.'],
                ['type' => 'assoc', 'name' => 'search', 'optional' => true, 'description' => 'Match the recipient, subject or error.'],
                ['type' => 'assoc', 'name' => 'limit', 'optional' => true, 'default' => 20, 'description' => 'How many to show.'],
                ['type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'table', 'options' => ['table', 'csv', 'json'], 'description' => 'Output format.'],
            ],
        ]);

        WP_CLI::add_command('snap mail resend', function ($args) use ($mailer) {
            $result = $mailer->resend((int) ($args[0] ?? 0));
            $result['ok'] ? WP_CLI::success($result['message']) : WP_CLI::error($result['message']);
        }, [
            'shortdesc' => 'Resend an email from the log.',
            'synopsis' => [['type' => 'positional', 'name' => 'id', 'description' => 'The log entry id.']],
        ]);

        WP_CLI::add_command('snap mail alert-test', function () use ($mailer) {
            $result = $mailer->alerts()->test();

            if ($result['channels'] === []) {
                WP_CLI::error('No alert recipient and no webhook.');
            }

            $result['ok'] ? WP_CLI::success('Test alert sent by '.implode(' and ', $result['channels']).'.') : WP_CLI::error('The test alert did not go out.');
        }, ['shortdesc' => 'Send a test failure alert to the alert recipients and the webhook.']);

        WP_CLI::add_command('snap mail install', function () use ($mailer) {
            $mailer->log()->install() ? WP_CLI::success('The email log table is ready.') : WP_CLI::error('The email log table could not be created. Check the database user can CREATE TABLE.');
        }, ['shortdesc' => 'Create or repair the email log table.']);
    }
}
