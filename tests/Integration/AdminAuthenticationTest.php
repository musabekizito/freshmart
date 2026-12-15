<?php
use FreshMart\Auth;
use FreshMart\Database;
use PHPUnit\Framework\TestCase;

final class AdminAuthenticationTest extends TestCase {
  private PDO $pdo;

  protected function setUp(): void {
    try { $this->pdo = Database::pdo(); } catch (\Throwable) { $this->markTestSkipped('Database unavailable'); }
  }

  public function testOnlyActiveAdminsCanAuthenticate(): void {
    Auth::startSession();
    unset($_SESSION['admin_user_id']);
    $suffix = bin2hex(random_bytes(6));
    $adminEmail = "admin-{$suffix}@example.test";
    $inactiveEmail = "inactive-{$suffix}@example.test";
    $cashierEmail = "cashier-{$suffix}@example.test";
    $hash = password_hash('correct horse battery staple', PASSWORD_DEFAULT);

    $insert = $this->pdo->prepare(
      'INSERT INTO users (full_name, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, ?)'
    );
    $insert->execute(['Test admin', $adminEmail, $hash, 'admin', true]);
    $insert->execute(['Inactive admin', $inactiveEmail, $hash, 'admin', false]);
    $insert->execute(['Cashier', $cashierEmail, $hash, 'cashier', true]);

    try {
      $this->assertNull(Auth::login($adminEmail, 'incorrect password'));
      $this->assertSame('Test admin', Auth::login(strtoupper($adminEmail), 'correct horse battery staple')['full_name']);
      $this->assertNotNull(Auth::currentAdmin());
      $this->assertNull(Auth::login($inactiveEmail, 'correct horse battery staple'));
      $this->assertNull(Auth::login($cashierEmail, 'correct horse battery staple'));
    } finally {
      unset($_SESSION['admin_user_id']);
      $this->pdo->prepare('DELETE FROM users WHERE email IN (?, ?, ?)')->execute([$adminEmail, $inactiveEmail, $cashierEmail]);
    }
  }

  public function testFirstAdminSetupReplacesTheLegacySeedAndCloses(): void {
    Auth::startSession();
    unset($_SESSION['admin_user_id']);
    $previousSetupKey = getenv('ADMIN_SETUP_KEY');
    $setupKey = bin2hex(random_bytes(32));
    putenv('ADMIN_SETUP_KEY=' . $setupKey);
    $email = 'bootstrap-' . bin2hex(random_bytes(6)) . '@example.test';
    $adminId = null;

    try {
      if ((int)$this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0) {
        $this->markTestSkipped('An administrator already exists');
      }
      if (!Auth::registrationAvailable()) { $this->markTestSkipped('First-admin setup is not configured'); }
      $insert = $this->pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, ?) RETURNING id'
      );
      $insert->execute(['Admin', $email, '$2y$10$replace.with.real.hash.generated.by.password_hash', 'admin']);
      $adminId = (int)$insert->fetchColumn();

      $user = Auth::registerFirstAdmin('First Admin', $email, 'correct horse battery staple', $setupKey);
      $this->assertSame($adminId, $user['id']);
      $this->assertFalse(Auth::registrationAvailable());
      $this->assertNull(Auth::registerFirstAdmin('Second Admin', 'second@example.test', 'correct horse battery staple', $setupKey));
      $this->assertSame('First Admin', Auth::login($email, 'correct horse battery staple')['full_name']);
    } finally {
      if ($adminId !== null) { $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$adminId]); }
      unset($_SESSION['admin_user_id']);
      if ($previousSetupKey === false) { putenv('ADMIN_SETUP_KEY'); }
      else { putenv('ADMIN_SETUP_KEY=' . $previousSetupKey); }
    }
  }
}
