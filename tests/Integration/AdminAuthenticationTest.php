```php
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

  public function testOnlyActiveAdminsCanAuthenticate(): void {
    Auth::startSession();
    unset($_SESSION['admin_user_id']);

    $suffix = bin2hex(random_bytes(6));
    $adminEmail = "admin-{$suffix}@example.test";
    $inactiveEmail = "inactive-{$suffix}@example.test";
    $cashierEmail = "cashier-{$suffix}@example.test";
    $hash = password_hash('correct horse battery staple', PASSWORD_DEFAULT);

    try {
      $insert = $this->pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role, is_active)
         VALUES (?, ?, ?, ?, ?)'
      );

      $records = [
        ['Test admin', $adminEmail, $hash, 'admin', true],
        ['Inactive admin', $inactiveEmail, $hash, 'admin', false],
        ['Cashier', $cashierEmail, $hash, 'cashier', true],
      ];

      foreach ($records as $record) {
        $insert->bindValue(1, $record[0], PDO::PARAM_STR);
        $insert->bindValue(2, $record[1], PDO::PARAM_STR);
        $insert->bindValue(3, $record[2], PDO::PARAM_STR);
        $insert->bindValue(4, $record[3], PDO::PARAM_STR);
        $insert->bindValue(5, $record[4], PDO::PARAM_BOOL);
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

      $this->assertNull(
        Auth::login($cashierEmail, 'correct horse battery staple')
      );

    } finally {
      unset($_SESSION['admin_user_id']);

      $this->pdo->prepare(
        'DELETE FROM users WHERE email IN (?, ?, ?)'
      )->execute([
        $adminEmail,
        $inactiveEmail,
        $cashierEmail
      ]);
    }
  }

  public function testFirstAdminSetupReplacesTheLegacySeedAndCloses(): void {
    Auth::startSession();
    unset($_SESSION['admin_user_id']);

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

      unset($_SESSION['admin_user_id']);
    }
  }
}
```