<?php

use FreshMart\Auth;
use FreshMart\Database;
use PHPUnit\Framework\TestCase;

final class AdminAuthenticationTest extends TestCase {
  private PDO $pdo;

  protected function setUp(): void {
    try {
      $this->pdo = Database::pdo();
    } catch (\Throwable) {
      $this->markTestSkipped('Database unavailable');
    }
  }

  public function testActiveAdminsAndBranchAssignedStaffCanAuthenticate(): void {
    Auth::startSession();
    unset($_SESSION['user_id'], $_SESSION['admin_user_id']);

    $suffix = bin2hex(random_bytes(6));
    $adminEmail = "admin-{$suffix}@example.test";
    $inactiveEmail = "inactive-{$suffix}@example.test";
    $cashierEmail = "cashier-{$suffix}@example.test";
    $hash = password_hash('correct horse battery staple', PASSWORD_DEFAULT);
    $branchId = (int) $this->pdo->query('SELECT id FROM branches ORDER BY id LIMIT 1')->fetchColumn();
    if ($branchId < 1) {
      $this->markTestSkipped('No branch is available for staff accounts');
    }

    try {
      $insert = $this->pdo->prepare(
        'INSERT INTO users (branch_id, full_name, email, password_hash, role, is_active)
         VALUES (?, ?, ?, ?, ?, ?)'
      );

      $records = [
        [null, 'Test admin', $adminEmail, $hash, 'admin', true],
        [null, 'Inactive admin', $inactiveEmail, $hash, 'admin', false],
        [$branchId, 'Cashier', $cashierEmail, $hash, 'cashier', true],
      ];

      foreach ($records as $record) {
        $insert->bindValue(1, $record[0], $record[0] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $insert->bindValue(2, $record[1], PDO::PARAM_STR);
        $insert->bindValue(3, $record[2], PDO::PARAM_STR);
        $insert->bindValue(4, $record[3], PDO::PARAM_STR);
        $insert->bindValue(5, $record[4], PDO::PARAM_STR);
        $insert->bindValue(6, $record[5], PDO::PARAM_BOOL);
        $insert->execute();
      }

      $this->assertNull(
        Auth::login($adminEmail, 'incorrect password')
      );

      $this->assertSame(
        'Test admin',
        Auth::login(
          strtoupper($adminEmail),
          'correct horse battery staple'
        )['full_name']
      );

      $this->assertNotNull(Auth::currentAdmin());

      $this->assertNull(
        Auth::login($inactiveEmail, 'correct horse battery staple')
      );

      $cashier = Auth::login($cashierEmail, 'correct horse battery staple');
      $this->assertSame('cashier', $cashier['role']);
      $this->assertSame($branchId, $cashier['branch_id']);
      $this->assertNull(Auth::currentAdmin());

    } finally {
      unset($_SESSION['user_id'], $_SESSION['admin_user_id']);

      $this->pdo->prepare(
        'DELETE FROM users WHERE email IN (?, ?, ?)'
      )->execute([
        $adminEmail,
        $inactiveEmail,
        $cashierEmail
      ]);
    }
  }

  public function testAdministratorCanCreateStaffAccountsThatCanSignIn(): void {
    Auth::startSession();
    unset($_SESSION['user_id'], $_SESSION['admin_user_id']);
    $branchId = (int) $this->pdo->query('SELECT id FROM branches ORDER BY id LIMIT 1')->fetchColumn();
    if ($branchId < 1) {
      $this->markTestSkipped('No branch is available for staff accounts');
    }
    $email = 'staff-' . bin2hex(random_bytes(6)) . '@example.test';
    $userId = null;

    try {
      $created = Auth::createUser('Test Cashier', $email, 'correct horse battery staple', 'cashier', $branchId);
      $userId = $created['id'];
      $this->assertSame($branchId, $created['branch_id']);
      $this->assertSame('cashier', $created['role']);

      $signedIn = Auth::login(strtoupper($email), 'correct horse battery staple');
      $this->assertSame($created['id'], $signedIn['id']);
      $this->assertSame('Test Cashier', Auth::currentUser()['full_name']);
      $this->assertContains($email, array_column(Auth::users(), 'email'));
    } finally {
      if ($userId !== null) {
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
      }
      unset($_SESSION['user_id'], $_SESSION['admin_user_id']);
    }
  }

  public function testFirstAdminSetupReplacesTheLegacySeedAndCloses(): void {
    Auth::startSession();
    unset($_SESSION['user_id'], $_SESSION['admin_user_id']);

    $email = 'bootstrap-' . bin2hex(random_bytes(6)) . '@example.test';
    $adminId = null;

    try {
      if (
        (int) $this->pdo->query(
          "SELECT COUNT(*) FROM users WHERE role = 'admin'"
        )->fetchColumn() > 0
      ) {
        $this->markTestSkipped('An administrator already exists');
      }

      if (!Auth::registrationAvailable('127.0.0.1')) {
        $this->markTestSkipped('First-admin setup is unavailable');
      }

      $insert = $this->pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role)
         VALUES (?, ?, ?, ?) RETURNING id'
      );

      $insert->execute([
        'Admin',
        $email,
        '$2y$10$replace.with.real.hash.generated.by.password_hash',
        'admin'
      ]);

      $adminId = (int) $insert->fetchColumn();

      $user = Auth::registerFirstAdmin(
        'First Admin',
        $email,
        'correct horse battery staple',
        '127.0.0.1'
      );

      $this->assertSame($adminId, $user['id']);

      $this->assertFalse(
        Auth::registrationAvailable('127.0.0.1')
      );

      $this->assertNull(
        Auth::registerFirstAdmin(
          'Second Admin',
          'second@example.test',
          'correct horse battery staple',
          '127.0.0.1'
        )
      );

      $this->assertSame(
        'First Admin',
        Auth::login(
          $email,
          'correct horse battery staple'
        )['full_name']
      );

    } finally {
      if ($adminId !== null) {
        $this->pdo->prepare(
          'DELETE FROM users WHERE id = ?'
        )->execute([$adminId]);
      }

      unset($_SESSION['user_id'], $_SESSION['admin_user_id']);
    }
  }
}