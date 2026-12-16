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

  public function testAdministratorCanUpdateResetAndDeactivateAnExistingAccount(): void {
    Auth::startSession();
    unset($_SESSION['user_id'], $_SESSION['admin_user_id']);
    $branchId = (int) $this->pdo->query('SELECT id FROM branches ORDER BY id LIMIT 1')->fetchColumn();
    if ($branchId < 1) {
      $this->markTestSkipped('No branch is available for staff accounts');
    }

    $suffix = bin2hex(random_bytes(6));
    $adminEmail = "manager-admin-{$suffix}@example.test";
    $userEmail = "managed-user-{$suffix}@example.test";
    $updatedEmail = "updated-user-{$suffix}@example.test";
    $password = 'initial password 123';
    $adminId = null;
    $userId = null;
    $saleId = null;

    try {
      $insertAdmin = $this->pdo->prepare(
        "INSERT INTO users (full_name, email, password_hash, role, is_active)
         VALUES ('Test administrator', ?, ?, 'admin', TRUE) RETURNING id"
      );
      $insertAdmin->execute([$adminEmail, password_hash($password, PASSWORD_DEFAULT)]);
      $adminId = (int) $insertAdmin->fetchColumn();

      $insertUser = $this->pdo->prepare(
        'INSERT INTO users (branch_id, full_name, email, password_hash, role, is_active)
         VALUES (?, ?, ?, ?, ?, TRUE) RETURNING id'
      );
      $insertUser->execute([$branchId, 'Existing cashier', $userEmail, password_hash($password, PASSWORD_DEFAULT), 'cashier']);
      $userId = (int) $insertUser->fetchColumn();
      $_SESSION['user_id'] = $adminId;

      $updated = Auth::updateUser($userId, 'Updated staff member', $updatedEmail, 'manager', $branchId, true, $adminId);
      $this->assertSame('Updated staff member', $updated['full_name']);
      $this->assertSame('manager', $updated['role']);
      $this->assertTrue($updated['is_active']);

      Auth::resetUserPassword($userId, 'replacement password 456');
      $this->assertSame($userId, Auth::login($updatedEmail, 'replacement password 456')['id']);

      $insertSale = $this->pdo->prepare('INSERT INTO sales (branch_id, cashier_id) VALUES (?, ?) RETURNING id');
      $insertSale->execute([$branchId, $userId]);
      $saleId = (int) $insertSale->fetchColumn();

      Auth::deactivateUser($userId, $adminId);
      $this->assertNull(Auth::login($updatedEmail, 'replacement password 456'));
      $accounts = array_values(array_filter(Auth::users(), static fn(array $account): bool => $account['id'] === $userId));
      $this->assertFalse($accounts[0]['is_active']);
      $sale = $this->pdo->prepare('SELECT cashier_id FROM sales WHERE id = ?');
      $sale->execute([$saleId]);
      $this->assertSame($userId, (int) $sale->fetchColumn());

      try {
        Auth::deactivateUser($adminId, $adminId);
        $this->fail('An administrator must not deactivate their own account');
      } catch (\DomainException $e) {
        $this->assertStringContainsString('your own account', $e->getMessage());
      }
    } finally {
      if ($saleId !== null) {
        $this->pdo->prepare('DELETE FROM sales WHERE id = ?')->execute([$saleId]);
      }
      if ($userId !== null) {
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
      }
      if ($adminId !== null) {
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$adminId]);
      }
      unset($_SESSION['user_id'], $_SESSION['admin_user_id']);
    }
  }

  public function testUserCanChangeOwnPasswordWithTheCurrentPassword(): void {
    Auth::startSession();
    unset($_SESSION['user_id'], $_SESSION['admin_user_id']);
    $email = 'password-change-' . bin2hex(random_bytes(6)) . '@example.test';
    $userId = null;

    try {
      $insert = $this->pdo->prepare(
        "INSERT INTO users (full_name, email, password_hash, role, is_active)
         VALUES ('Password test user', ?, ?, 'admin', TRUE) RETURNING id"
      );
      $insert->execute([$email, password_hash('current password 123', PASSWORD_DEFAULT)]);
      $userId = (int)$insert->fetchColumn();
      $_SESSION['user_id'] = $userId;

      try {
        Auth::changePassword($userId, 'wrong current password', 'replacement password 456');
        $this->fail('A wrong current password must be rejected');
      } catch (\DomainException $e) {
        $this->assertSame('Current password is incorrect', $e->getMessage());
      }

      $this->assertSame(
        ['password_changed' => true],
        Auth::changePassword($userId, 'current password 123', 'replacement password 456')
      );
      $this->assertNull(Auth::login($email, 'current password 123'));
      $this->assertSame($userId, Auth::login($email, 'replacement password 456')['id']);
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