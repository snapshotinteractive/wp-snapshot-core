<?php

namespace Snapshot\Mail;

class Log
{
    public const VERSION = '2026.11.1';

    public const OPTION = 'snapshot_mail_schema';

    public const FAILED = 'snapshot_mail_schema_failed';

    private const RETRY_AFTER = 600;

    private const BODY_LIMIT = 512000;

    private bool $ready = false;

    public function table(): string
    {
        global $wpdb;

        return $wpdb->prefix.'snapshot_mail_log';
    }

    public function ready(): bool
    {
        return $this->ready;
    }

    public function ensure(): bool
    {
        if (get_option(self::OPTION) === self::VERSION) {
            return $this->ready = true;
        }

        if ((int) get_transient(self::FAILED) > time() - self::RETRY_AFTER) {
            return false;
        }

        return $this->install();
    }

    public function install(): bool
    {
        global $wpdb;

        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        $table = $this->table();

        dbDelta("CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  status varchar(16) NOT NULL,
  transport varchar(16) NOT NULL DEFAULT '',
  recipients text NOT NULL,
  subject varchar(255) NOT NULL DEFAULT '',
  sender varchar(255) NOT NULL DEFAULT '',
  headers longtext NULL,
  body longtext NULL,
  attachments text NULL,
  message_id varchar(191) NOT NULL DEFAULT '',
  error text NULL,
  private tinyint(1) NOT NULL DEFAULT 0,
  resent_of bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY status_created (status,created_at)
) {$wpdb->get_charset_collate()};");

        $ready = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;

        if ($ready) {
            update_option(self::OPTION, self::VERSION, true);
            delete_transient(self::FAILED);
        } else {
            set_transient(self::FAILED, time(), self::RETRY_AFTER);
        }

        return $this->ready = $ready;
    }

    public function drop(): void
    {
        global $wpdb;

        $wpdb->query('DROP TABLE IF EXISTS '.$this->table());
        delete_option(self::OPTION);
        $this->ready = false;
    }

    public function record(Message $message, array $result, bool $keepBody, bool $private, int $resentOf = 0): int
    {
        global $wpdb;

        if (! $this->ready) {
            return 0;
        }

        $keep = $keepBody && ! $private;
        $wpdb->insert($this->table(), [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'status' => $result['status'],
            'transport' => $result['transport'],
            'recipients' => $message->recipients(),
            'subject' => mb_substr($message->subject, 0, 255),
            'sender' => mb_substr(Message::format([array_filter(['email' => $message->fromEmail, 'name' => $message->fromName])]), 0, 255),
            'headers' => $keep ? $message->headerText() : null,
            'body' => $keep ? substr($message->body, 0, self::BODY_LIMIT) : null,
            'attachments' => $message->attachments === [] ? null : wp_json_encode(array_column($message->attachments, 'name')),
            'message_id' => mb_substr((string) ($result['id'] ?? ''), 0, 191),
            'error' => ($result['error'] ?? '') !== '' ? mb_substr((string) $result['error'], 0, 2000) : null,
            'private' => $private ? 1 : 0,
            'resent_of' => $resentOf,
        ]);

        return (int) $wpdb->insert_id;
    }

    public function find(int $id): ?object
    {
        global $wpdb;

        if (! $this->ready) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table()} WHERE id = %d", $id)) ?: null;
    }

    public function query(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        global $wpdb;

        if (! $this->ready) {
            return ['rows' => [], 'total' => 0, 'pages' => 0];
        }

        [$where, $params] = $this->where($filters);
        $offset = max(0, ($page - 1) * $perPage);
        $columns = 'id, created_at, status, transport, recipients, subject, sender, message_id, error, private, resent_of, attachments, body IS NOT NULL AS has_body';
        $total = (int) $wpdb->get_var($params ? $wpdb->prepare("SELECT COUNT(*) FROM {$this->table()} {$where}", $params) : "SELECT COUNT(*) FROM {$this->table()}");
        $sql = "SELECT {$columns} FROM {$this->table()} {$where} ORDER BY id DESC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($params, [$perPage, $offset])));

        return ['rows' => $rows ?: [], 'total' => $total, 'pages' => (int) ceil($total / max(1, $perPage))];
    }

    public function stats(int $days): array
    {
        global $wpdb;

        $stats = array_fill_keys(array_keys(snap_mail_statuses()), 0);

        if (! $this->ready) {
            return $stats;
        }

        $rows = $wpdb->get_results($wpdb->prepare("SELECT status, COUNT(*) AS total FROM {$this->table()} WHERE created_at >= %s GROUP BY status", gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)));

        foreach ($rows ?: [] as $row) {
            $stats[$row->status] = (int) $row->total;
        }

        return $stats;
    }

    public function last(string $status): ?object
    {
        global $wpdb;

        if (! $this->ready) {
            return null;
        }

        return $wpdb->get_row($wpdb->prepare("SELECT id, created_at, recipients, subject, error FROM {$this->table()} WHERE status = %s ORDER BY id DESC LIMIT 1", $status)) ?: null;
    }

    public function delete(int $id): bool
    {
        global $wpdb;

        return $this->ready && (bool) $wpdb->delete($this->table(), ['id' => $id], ['%d']);
    }

    public function clear(): int
    {
        global $wpdb;

        if (! $this->ready) {
            return 0;
        }

        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->table()}");
        $wpdb->query("TRUNCATE TABLE {$this->table()}");

        return $total;
    }

    public function prune(int $days): int
    {
        global $wpdb;

        if (! $this->ready) {
            return 0;
        }

        return (int) $wpdb->query($wpdb->prepare("DELETE FROM {$this->table()} WHERE created_at < %s", gmdate('Y-m-d H:i:s', time() - max(1, $days) * DAY_IN_SECONDS)));
    }

    private function where(array $filters): array
    {
        global $wpdb;

        $clauses = [];
        $params = [];

        if (! empty($filters['status'])) {
            $clauses[] = 'status = %s';
            $params[] = (string) $filters['status'];
        }

        if (! empty($filters['search'])) {
            $like = '%'.$wpdb->esc_like((string) $filters['search']).'%';
            $clauses[] = '(recipients LIKE %s OR subject LIKE %s OR error LIKE %s)';
            array_push($params, $like, $like, $like);
        }

        return [$clauses === [] ? '' : 'WHERE '.implode(' AND ', $clauses), $params];
    }
}
