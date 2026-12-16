<?php
namespace FreshMart;

final class SystemLog {
  public static function record(string $level, string $event, string $message, ?int $userId = null): void {
    if (!in_array($level, ['info', 'warning', 'error'], true)) {
      throw new \InvalidArgumentException('Select a valid log level');
    }
    $statement = Database::pdo()->prepare(
      'INSERT INTO system_logs (level, event, message, user_id) VALUES (?, ?, ?, ?)'
    );
    $statement->execute([$level, substr($event, 0, 100), substr($message, 0, 2000), $userId]);
  }

  public static function recent(): array {
    return Database::pdo()->query(
      'SELECT l.id, l.level, l.event, l.message, l.created_at, u.full_name AS actor
       FROM system_logs l LEFT JOIN users u ON u.id = l.user_id
       ORDER BY l.id DESC LIMIT 200'
    )->fetchAll();
  }
}
