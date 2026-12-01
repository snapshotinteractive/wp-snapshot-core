<?php

namespace Snapshot\Mail;

use Snapshot\Security\TwoFactor\Vault;

class Settings
{
    public const OPTION = 'snapshot_mail_settings';

    private ?array $values = null;

    private ?Vault $vault = null;

    public function schema(): array
    {
        return snap_mail_settings_schema();
    }

    public function get(string $key)
    {
        if ($this->locked($key)) {
            return constant($this->constant($key));
        }

        $values = $this->values ??= (array) get_option(self::OPTION, []);
        $value = array_key_exists($key, $values) ? $values[$key] : ($this->schema()[$key]['default'] ?? null);

        if ($this->secret($key) && is_string($value) && str_starts_with($value, 'v1:')) {
            return $this->vault()->open($value) ?? '';
        }

        return $value;
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key);
    }

    public function string(string $key): string
    {
        return trim((string) $this->get($key));
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    public function constant(string $key): string
    {
        return 'SNAPSHOT_MAIL_'.strtoupper($key);
    }

    public function locked(string $key): bool
    {
        return defined($this->constant($key));
    }

    public function secret(string $key): bool
    {
        return ($this->schema()[$key]['type'] ?? '') === 'secret';
    }

    public function unreadable(string $key): bool
    {
        if ($this->locked($key) || ! $this->secret($key)) {
            return false;
        }

        $stored = ((array) get_option(self::OPTION, []))[$key] ?? '';

        return is_string($stored) && str_starts_with($stored, 'v1:') && $this->vault()->open($stored) === null;
    }

    public function hint(string $key): string
    {
        if ($this->unreadable($key)) {
            return '????';
        }

        $value = $this->string($key);

        return $value === '' ? '' : '…'.substr($value, -4);
    }

    public function save(array $input, string $section): array
    {
        $current = (array) get_option(self::OPTION, []);
        $next = $current;
        $changed = [];

        foreach ($this->schema() as $key => $field) {
            if (($field['section'] ?? '') !== $section || $this->locked($key)) {
                continue;
            }

            $raw = $input[$key] ?? null;

            if ($field['type'] === 'secret') {
                if (! empty($input[$key.'__clear'])) {
                    $plain = '';
                } elseif (trim((string) $raw) === '') {
                    continue;
                } elseif (($field['format'] ?? '') === 'url') {
                    $plain = esc_url_raw(trim((string) $raw), ['https']);

                    if ($plain === '') {
                        continue;
                    }
                } else {
                    $plain = (string) preg_replace('/[^A-Za-z0-9_\-.]/', '', (string) $raw);
                }

                if ($plain !== $this->string($key) || $this->unreadable($key) || ! str_starts_with((string) ($current[$key] ?? ''), 'v1:')) {
                    $changed[] = $key;
                    $next[$key] = $plain === '' ? '' : $this->vault()->seal($plain);
                }

                continue;
            }

            $value = match ($field['type']) {
                'bool' => ! empty($raw),
                'int' => min((int) ($field['max'] ?? PHP_INT_MAX), max((int) ($field['min'] ?? 0), (int) $raw)),
                'emails' => implode(', ', array_filter(array_map(fn ($email) => sanitize_email(trim($email)), explode(',', (string) $raw)), 'is_email')),
                'select' => array_key_exists((string) $raw, $field['choices']) ? (string) $raw : $field['default'],
                default => $key === 'from_email' ? (string) sanitize_email((string) $raw) : sanitize_text_field((string) $raw),
            };

            if (($current[$key] ?? $field['default']) !== $value) {
                $changed[] = $key;
            }

            $next[$key] = $value;
        }

        update_option(self::OPTION, $next, false);
        $this->values = $next;

        return $changed;
    }

    private function vault(): Vault
    {
        return $this->vault ??= new Vault;
    }
}
