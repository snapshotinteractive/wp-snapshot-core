<?php

namespace Snapshot\Mail;

class Brevo
{
    public const ENDPOINT = 'https://api.brevo.com/v3/';

    public function __construct(private string $key) {}

    public function ready(): bool
    {
        return $this->key !== '';
    }

    public function send(Message $message): array
    {
        if (! $this->ready()) {
            return ['ok' => false, 'error' => __('No Brevo API key is set.', 'snapshot-core')];
        }

        $payload = [
            'sender' => array_filter(['email' => $message->fromEmail, 'name' => $message->fromName]),
            'to' => $message->to,
            'subject' => $message->subject !== '' ? $message->subject : __('(no subject)', 'snapshot-core'),
        ];

        $payload[$message->isHtml() ? 'htmlContent' : 'textContent'] = $message->body !== '' ? $message->body : ' ';

        foreach (['cc' => $message->cc, 'bcc' => $message->bcc] as $key => $list) {
            if ($list !== []) {
                $payload[$key] = $list;
            }
        }

        if ($message->replyTo !== []) {
            $payload['replyTo'] = $message->replyTo[0];
        }

        if ($message->headers !== []) {
            $payload['headers'] = $message->headers;
        }

        $files = [];

        foreach ($message->attachments as $attachment) {
            if (! is_readable($attachment['path'])) {
                return ['ok' => false, 'error' => sprintf(__('Attachment %s could not be read.', 'snapshot-core'), $attachment['name'])];
            }

            $files[] = ['name' => $attachment['name'], 'content' => base64_encode((string) file_get_contents($attachment['path']))];
        }

        if ($files !== []) {
            $payload['attachment'] = $files;
        }

        $response = $this->request('POST', 'smtp/email', $payload);

        if ($response['code'] === 201) {
            return ['ok' => true, 'id' => (string) ($response['body']['messageId'] ?? '')];
        }

        return ['ok' => false, 'error' => $response['error']];
    }

    public function account(): array
    {
        if (! $this->ready()) {
            return ['ok' => false, 'error' => __('No Brevo API key is set.', 'snapshot-core')];
        }

        $response = $this->request('GET', 'account');

        if ($response['code'] !== 200) {
            return ['ok' => false, 'error' => $response['error']];
        }

        $body = $response['body'];
        $credits = [];

        foreach ((array) ($body['plan'] ?? []) as $plan) {
            if (isset($plan['credits'])) {
                $credits[] = sprintf('%s: %s %s', $plan['type'] ?? 'plan', number_format_i18n((float) $plan['credits']), $plan['creditsType'] ?? 'credits');
            }
        }

        return [
            'ok' => true,
            'email' => (string) ($body['email'] ?? ''),
            'company' => (string) ($body['companyName'] ?? ''),
            'credits' => implode(', ', $credits),
        ];
    }

    public function senders(): array
    {
        if (! $this->ready()) {
            return [];
        }

        $response = $this->request('GET', 'senders');

        if ($response['code'] !== 200) {
            return [];
        }

        $senders = [];

        foreach ((array) ($response['body']['senders'] ?? []) as $sender) {
            if (! empty($sender['email']) && ($sender['active'] ?? true)) {
                $senders[] = array_filter(['email' => strtolower((string) $sender['email']), 'name' => (string) ($sender['name'] ?? '')]);
            }
        }

        return $senders;
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        $args = [
            'method' => $method,
            'timeout' => 15,
            'headers' => ['api-key' => $this->key, 'accept' => 'application/json', 'content-type' => 'application/json'],
        ];

        if ($payload !== null) {
            $args['body'] = wp_json_encode($payload);
        }

        $response = wp_remote_request(self::ENDPOINT.$path, $args);

        if (is_wp_error($response)) {
            return ['code' => 0, 'body' => [], 'error' => sprintf(__('Brevo could not be reached: %s', 'snapshot-core'), $response->get_error_message())];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        $body = is_array($body) ? $body : [];
        $error = '';

        if ($code < 200 || $code >= 300) {
            $error = sprintf('Brevo %d: %s', $code, (string) ($body['message'] ?? $body['code'] ?? wp_remote_retrieve_response_message($response)));
        }

        return compact('code', 'body', 'error');
    }
}
