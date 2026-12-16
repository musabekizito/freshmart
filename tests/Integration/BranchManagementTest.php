<?php
use FreshMart\Database;
use FreshMart\SystemLog;
use FreshMart\Controllers\ManagementController;
use PHPUnit\Framework\TestCase;

final class BranchManagementTest extends TestCase {
  private PDO $pdo;
  private ManagementController $management;

  protected function setUp(): void {
    try { $this->pdo = Database::pdo(); }
    catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
    $this->management = new ManagementController();
  }

  public function testBranchCanBeCreatedUpdatedAndDeletedAndChangesAreLogged(): void {
    $suffix = bin2hex(random_bytes(6));
    $branchId = null;

    try {
      $created = $this->management->createBranch(
        ['name' => "Test branch {$suffix}", 'location' => 'Test location', 'phone' => '0780000000'],
        null
      );
      $branchId = $created['id'];
      $this->assertSame('Test location', $created['location']);

      $updated = $this->management->updateBranch(
        $branchId,
        ['name' => "Updated branch {$suffix}", 'location' => 'Updated location', 'phone' => ''],
        null
      );
      $this->assertSame('Updated location', $updated['location']);
      $this->assertNull($updated['phone']);

      $logs = SystemLog::recent();
      $branchLogs = array_values(array_filter($logs, static fn(array $log): bool => str_contains($log['message'], "(ID {$branchId})")));
      $this->assertSame(['branch.updated', 'branch.created'], array_column($branchLogs, 'event'));

      $deleted = $this->management->deleteBranch($branchId, null);
      $branchId = null;
      $this->assertTrue($deleted['deleted']);
    } finally {
      if ($branchId !== null) {
        $this->management->deleteBranch($branchId, null);
      }
    }
  }

  public function testBranchWithSalesCannotBeDeleted(): void {
    $branch = $this->management->createBranch(
      ['name' => 'Referenced branch ' . bin2hex(random_bytes(6)), 'location' => 'Test location'],
      null
    );
    $branchId = $branch['id'];
    $saleId = null;

    try {
      $sale = $this->pdo->prepare('INSERT INTO sales (branch_id) VALUES (?) RETURNING id');
      $sale->execute([$branchId]);
      $saleId = (int)$sale->fetchColumn();

      $this->expectException(\DomainException::class);
      $this->management->deleteBranch($branchId, null);
    } finally {
      if ($saleId !== null) {
        $this->pdo->prepare('DELETE FROM sales WHERE id = ?')->execute([$saleId]);
      }
      $this->management->deleteBranch($branchId, null);
    }
  }
}
