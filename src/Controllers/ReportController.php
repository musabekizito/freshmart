<?php
namespace FreshMart\Controllers;
use FreshMart\Database;
final class ReportController {
  public function daily(array $q): array {
    $st = Database::pdo()->prepare('SELECT * FROM daily_sales_report WHERE sale_date=:d AND (:b=0 OR branch_id=:b) ORDER BY branch_id');
    $st->execute(['d' => $q['date'] ?? date('Y-m-d'), 'b' => (int)($q['branch_id'] ?? 0)]);
    return $st->fetchAll();
  }
}
