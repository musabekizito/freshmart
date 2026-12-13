<?php
use FreshMart\Database;
use FreshMart\Controllers\ReportController;
use PHPUnit\Framework\TestCase;

final class DailySalesReportTest extends TestCase {
  private PDO $pdo;

  protected function setUp(): void {
    try { $this->pdo = Database::pdo(); } catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
  }

  public function testDailyReportTotalsAndFiltersByBranch(): void {
    $date = '2001-02-03';
    $createdAt = $date . ' 12:00:00';
    $insert = $this->pdo->prepare('INSERT INTO sales (branch_id,total_amount,created_at) VALUES (?,?,CAST(? AS TIMESTAMP)) RETURNING id');
    $saleIds = [];

    try {
      foreach ([[1, 100], [1, 200], [2, 300]] as [$branchId, $amount]) {
        $insert->execute([$branchId, $amount, $createdAt]);
        $saleIds[] = (int)$insert->fetchColumn();
      }

      $reports = (new ReportController())->daily(['date' => $date]);
      $this->assertCount(2, $reports);
      $this->assertSame(1, (int)$reports[0]['branch_id']);
      $this->assertSame(2, (int)$reports[0]['transactions']);
      $this->assertEquals(300, (float)$reports[0]['revenue']);
      $this->assertSame(2, (int)$reports[1]['branch_id']);
      $this->assertSame(1, (int)$reports[1]['transactions']);
      $this->assertEquals(300, (float)$reports[1]['revenue']);

      $branchReport = (new ReportController())->daily(['date' => $date, 'branch_id' => 1]);
      $this->assertCount(1, $branchReport);
      $this->assertSame(1, (int)$branchReport[0]['branch_id']);
    } finally {
      $delete = $this->pdo->prepare('DELETE FROM sales WHERE id=?');
      foreach ($saleIds as $saleId) { $delete->execute([$saleId]); }
    }
  }
}
