<?php

namespace Snapshot\Mail;

class Message
{
    public array $to = [];

    public array $cc = [];

    public array $bcc = [];

    public array $replyTo = [];

    public string $fromEmail = '';

    public string $fromName = '';

    public string $contentType = 'text/plain';

    public string $charset = '';

    public array $headers = [];

    public array $attachments = [];

    public function __construct(public string $subject = '', public string $body = '') {}

    public static function fromWpMail(array $atts): self
    {
        $message = new self((string) ($atts['subject'] ?? ''), (string) ($atts['message'] ?? ''));
        $message->to = self::addresses($atts['to'] ?? []);

        foreach (self::headerLines($atts['headers'] ?? []) as [$name, $value]) {
            match (strtolower($name)) {
                'from' => $message->from($value),
                'content-type' => $message->type($value),
                'cc' => $message->cc = array_merge($message->cc, self::addresses($value)),
                'bcc' => $message->bcc = array_merge($message->bcc, self::addresses($value)),
                'reply-to' => $message->replyTo = array_merge($message->replyTo, self::addresses($value)),
                'mime-version', 'x-mailer', 'to', 'subject' => null,
                default => $message->headers[$name] = $value,
            };
        }

        foreach ((array) ($atts['attachments'] ?? []) as $name => $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            $message->attachments[] = ['path' => $path, 'name' => is_string($name) && $name !== '' ? $name : wp_basename($path)];
        }

        $message->fromEmail = (string) apply_filters('wp_mail_from', $message->fromEmail !== '' ? $message->fromEmail : self::defaultFrom());
        $message->fromName = (string) apply_filters('wp_mail_from_name', $message->fromName !== '' ? $message->fromName : 'WordPress');
        $message->contentType = (string) apply_filters('wp_mail_content_type', $message->contentType);
        $message->charset = (string) apply_filters('wp_mail_charset', $message->charset !== '' ? $message->charset : get_bloginfo('charset'));

        return $message;
    }

    public static function defaultFrom(): string
    {
        $host = strtolower((string) wp_parse_url(network_home_url(), PHP_URL_HOST));

        return 'wordpress@'.(str_starts_with($host, 'www.') ? substr($host, 4) : $host);
    }

    public static function addresses($value): array
    {
        $list = is_array($value) ? $value : explode(',', (string) $value);
        $out = [];

        foreach ($list as $item) {
            $item = trim((string) $item);

            if ($item === '') {
                continue;
            }

            $name = '';

            if (preg_match('/(.*)<(.+)>/', $item, $match)) {
                $name = trim(str_replace('"', '', $match[1]));
                $item = trim($match[2]);
            }

            if (is_email($item)) {
                $out[] = array_filter(['email' => $item, 'name' => $name]);
            }
        }

        return $out;
    }

    public static function format(array $addresses): string
    {
        return implode(', ', array_map(fn ($address) => isset($address['name']) ? "{$address['name']} <{$address['email']}>" : $address['email'], $addresses));
    }

    public function isHtml(): bool
    {
        return stripos($this->contentType, 'html') !== false;
    }

    public function recipients(): string
    {
        return self::format($this->to);
    }

    public function headerText(): string
    {
        $lines = ['From: '.self::format([array_filter(['email' => $this->fromEmail, 'name' => $this->fromName])])];

        foreach (['Cc' => $this->cc, 'Bcc' => $this->bcc, 'Reply-To' => $this->replyTo] as $name => $list) {
            if ($list !== []) {
                $lines[] = $name.': '.self::format($list);
            }
        }

        $lines[] = 'Content-Type: '.$this->contentType.($this->charset !== '' ? '; charset='.$this->charset : '');

        foreach ($this->headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        return implode("\n", $lines);
    }

    private function from(string $value): void
    {
        $address = self::addresses($value)[0] ?? null;

        if ($address) {
            $this->fromEmail = $address['email'];
            $this->fromName = $address['name'] ?? '';
        }
    }

    private function type(string $value): void
    {
        $parts = array_map('trim', explode(';', $value));
        $this->contentType = strtolower($parts[0]);

        foreach (array_slice($parts, 1) as $part) {
            if (stripos($part, 'charset=') === 0) {
                $this->charset = trim(substr($part, 8), '"\' ');
            }
        }
    }

    private static function headerLines($headers): array
    {
        $raw = is_array($headers) ? $headers : explode("\n", str_replace("\r\n", "\n", (string) $headers));
        $lines = [];

        foreach ($raw as $key => $line) {
            if (is_string($key) && ! is_numeric($key)) {
                $line = $key.': '.$line;
            }

            $line = (string) $line;

            if (! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $name = trim($name);
            $value = trim($value);

            if ($name !== '' && preg_match('/^[A-Za-z0-9-]+$/', $name)) {
                $lines[] = [$name, $value];
            }
        }

        return $lines;
    }
}
