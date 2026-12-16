<?php
namespace FreshMart;

final class Auth {
  private const UNCONFIGURED_ADMIN_HASH = '$2y$10$replace.with.real.hash.generated.by.password_hash';

  public static function localDevelopmentMode(): bool {
    return getenv('APP_ENV') === 'development' && getenv('APP_AUTH_DISABLED') === '1';
  }

  public static function startSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
      'lifetime' => 0,
      'path' => '/',
      'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
      'httponly' => true,
      'samesite' => 'Lax',
    ]);
    session_start();
  }

  public static function login(string $email, string $password): ?array {
    $statement = Database::pdo()->prepare(
      'SELECT id, full_name, email, password_hash, role, branch_id FROM users WHERE LOWER(email) = LOWER(?) AND is_active = TRUE LIMIT 1'
    );
    $statement->execute([trim($email)]);
    $user = $statement->fetch();
    if (!$user || ($user['role'] !== 'admin' && $user['branch_id'] === null) || !password_verify($password, $user['password_hash'])) {
      return null;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
      Database::pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }
    return self::publicUser($user);
  }

  public static function currentUser(): ?array {
    $userId = $_SESSION['user_id'] ?? $_SESSION['admin_user_id'] ?? null;
    if (!is_int($userId) || $userId < 1) { return null; }

    $statement = Database::pdo()->prepare(
      'SELECT id, full_name, email, role, branch_id FROM users WHERE id = ? AND is_active = TRUE'
    );
    $statement->execute([$userId]);
    $user = $statement->fetch();
    if (!$user || ($user['role'] !== 'admin' && $user['branch_id'] === null)) {
      unset($_SESSION['user_id'], $_SESSION['admin_user_id']);
      return null;
    }
    $_SESSION['user_id'] = (int)$user['id'];
    unset($_SESSION['admin_user_id']);
    return self::publicUser($user);
  }

  public static function currentAdmin(): ?array {
    $user = self::currentUser();
    if ($user === null || $user['role'] !== 'admin') { return null; }
    return ['id' => $user['id'], 'full_name' => $user['full_name'], 'email' => $user['email']];
  }

  public static function createUser(
    string $fullName,
    string $email,
    string $password,
    string $role,
    mixed $branchId
  ): array {
    $fullName = trim($fullName);
    $email = strtolower(trim($email));
    if ($fullName === '' || strlen($fullName) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120 || strlen($password) < 12) {
      throw new \InvalidArgumentException('Enter a valid name and email, and a password of at least 12 characters');
    }
    if (!in_array($role, ['admin', 'manager', 'cashier', 'storekeeper'], true)) {
      throw new \InvalidArgumentException('Select a valid account role');
    }

    if ($role === 'admin') {
      $branchId = null;
    } else {
      $branchId = filter_var($branchId, FILTER_VALIDATE_INT);
      if ($branchId === false || $branchId < 1) {
        throw new \InvalidArgumentException('Select a branch for this account');
      }
      $branchCheck = Database::pdo()->prepare('SELECT 1 FROM branches WHERE id = ?');
      $branchCheck->execute([$branchId]);
      if (!$branchCheck->fetchColumn()) {
        throw new \InvalidArgumentException('Select an existing branch');
      }
    }

    $emailCheck = Database::pdo()->prepare('SELECT 1 FROM users WHERE LOWER(email) = LOWER(?)');
    $emailCheck->execute([$email]);
    if ($emailCheck->fetchColumn()) {
      throw new \InvalidArgumentException('That email address is already in use');
    }

    $statement = Database::pdo()->prepare(
      'INSERT INTO users (branch_id, full_name, email, password_hash, role, is_active)
       VALUES (?, ?, ?, ?, ?, TRUE) RETURNING id, full_name, email, role, branch_id'
    );
    try {
      $statement->execute([
        $branchId,
        $fullName,
        $email,
        password_hash($password, PASSWORD_DEFAULT),
        $role,
      ]);
    } catch (\PDOException $e) {
      if ($e->getCode() === '23505') {
        throw new \InvalidArgumentException('That email address is already in use');
      }
      throw $e;
    }
    return self::publicUser($statement->fetch());
  }

  public static function users(): array {
    $users = Database::pdo()->query(
      'SELECT u.id, u.branch_id, b.name AS branch, u.full_name, u.email, u.role, u.is_active, u.created_at
       FROM users u LEFT JOIN branches b ON b.id = u.branch_id ORDER BY u.id'
    )->fetchAll();
    foreach ($users as &$user) {
      $user['is_active'] = in_array($user['is_active'], [true, 1, '1', 't'], true);
    }
    unset($user);
    return $users;
  }

  public static function updateUser(
    int $id,
    string $fullName,
    string $email,
    string $role,
    mixed $branchId,
    bool $isActive,
    int $actorId
  ): array {
    $fullName = trim($fullName);
    $email = strtolower(trim($email));
    if ($id < 1 || $fullName === '' || strlen($fullName) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
      throw new \InvalidArgumentException('Enter a valid name and email');
    }
    if (!in_array($role, ['admin', 'manager', 'cashier', 'storekeeper'], true)) {
      throw new \InvalidArgumentException('Select a valid account role');
    }

    if ($role === 'admin') {
      $branchId = null;
    } else {
      $branchId = filter_var($branchId, FILTER_VALIDATE_INT);
      if ($branchId === false || $branchId < 1) {
        throw new \InvalidArgumentException('Select a branch for this account');
      }
    }

    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
      if ($branchId !== null) {
        $branchCheck = $pdo->prepare('SELECT 1 FROM branches WHERE id = ?');
        $branchCheck->execute([$branchId]);
        if (!$branchCheck->fetchColumn()) {
          throw new \InvalidArgumentException('Select an existing branch');
        }
      }

      $existing = $pdo->prepare('SELECT role, is_active FROM users WHERE id = ?');
      $existing->execute([$id]);
      $user = $existing->fetch();
      if (!$user) {
        throw new \OutOfBoundsException('User not found');
      }
      $emailCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(email) = LOWER(?) AND id <> ?');
      $emailCheck->execute([$email, $id]);
      if ($emailCheck->fetchColumn()) {
        throw new \InvalidArgumentException('That email address is already in use');
      }
      if ($actorId === $id && (!$isActive || $role !== $user['role'])) {
        throw new \DomainException('You cannot deactivate yourself or change your own role');
      }
      if ($user['role'] === 'admin' && self::isActive($user['is_active']) && (!$isActive || $role !== 'admin')) {
        $admins = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = TRUE");
        if ((int)$admins->fetchColumn() <= 1) {
          throw new \DomainException('The last active administrator cannot be deactivated or demoted');
        }
      }

      $statement = $pdo->prepare(
        'UPDATE users SET branch_id = ?, full_name = ?, email = ?, role = ?, is_active = ?
         WHERE id = ? RETURNING id, branch_id, full_name, email, role, is_active'
      );
      $statement->execute([$branchId, $fullName, $email, $role, $isActive, $id]);
      $updated = $statement->fetch();
      $pdo->commit();
      $updated['is_active'] = self::isActive($updated['is_active']);
      return self::publicUser($updated) + ['is_active' => $updated['is_active']];
    } catch (\PDOException $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      if ($e->getCode() === '23505') {
        throw new \InvalidArgumentException('That email address is already in use');
      }
      if ($e->getCode() === '23503') {
        throw new \InvalidArgumentException('Select an existing branch');
      }
      throw $e;
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }

  public static function deactivateUser(int $id, int $actorId): array {
    if ($id < 1) { throw new \InvalidArgumentException('Select a valid user'); }
    if ($actorId === $id) { throw new \DomainException('You cannot deactivate your own account'); }

    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
      $statement = $pdo->prepare('SELECT role, is_active FROM users WHERE id = ?');
      $statement->execute([$id]);
      $user = $statement->fetch();
      if (!$user) {
        throw new \OutOfBoundsException('User not found');
      }
      if ($user['role'] === 'admin' && self::isActive($user['is_active'])) {
        $admins = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = TRUE");
        if ((int)$admins->fetchColumn() <= 1) {
          throw new \DomainException('The last active administrator cannot be deactivated');
        }
      }

      $pdo->prepare('UPDATE users SET is_active = FALSE WHERE id = ?')->execute([$id]);
      $pdo->commit();
      return ['id' => $id, 'is_active' => false];
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }

  public static function resetUserPassword(int $id, string $password): array {
    if ($id < 1) { throw new \InvalidArgumentException('Select a valid user'); }
    if (strlen($password) < 12) {
      throw new \InvalidArgumentException('Password must be at least 12 characters');
    }
    $statement = Database::pdo()->prepare(
      'UPDATE users SET password_hash = ? WHERE id = ? RETURNING id'
    );
    $statement->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    $userId = $statement->fetchColumn();
    if ($userId === false) {
      throw new \OutOfBoundsException('User not found');
    }
    return ['id' => (int)$userId, 'password_reset' => true];
  }

  public static function changePassword(int $userId, string $currentPassword, string $newPassword): array {
    if ($userId < 1) { throw new \InvalidArgumentException('Sign in with a user account to change its password'); }
    if (strlen($newPassword) < 12) {
      throw new \InvalidArgumentException('Password must be at least 12 characters');
    }

    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $statement = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? AND is_active = TRUE FOR UPDATE');
      $statement->execute([$userId]);
      $passwordHash = $statement->fetchColumn();
      if ($passwordHash === false) {
        throw new \OutOfBoundsException('Active account not found');
      }
      if (!password_verify($currentPassword, $passwordHash)) {
        throw new \DomainException('Current password is incorrect');
      }
      if (password_verify($newPassword, $passwordHash)) {
        throw new \InvalidArgumentException('Choose a password different from your current password');
      }

      $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
      $pdo->commit();
      if (session_status() === PHP_SESSION_ACTIVE) { session_regenerate_id(true); }
      return ['password_changed' => true];
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }
  }

  private static function isActive(mixed $value): bool {
    return in_array($value, [true, 1, '1', 't'], true);
  }

  public static function canAccess(string $role, string $path, string $method): bool {
    $method = strtoupper($method);
    if ($role === 'admin') { return true; }
    if ($path === '/api/logs' || str_starts_with($path, '/api/users/') || $path === '/api/users'
      || preg_match('#^/api/branches/\d+$#', $path) || ($path === '/api/branches' && $method !== 'GET')
      || preg_match('#^/api/suppliers/\d+$#', $path) || ($path === '/api/suppliers' && $method !== 'GET')
      || $path === '/api/db-check') { return false; }
    if ($path === '/api/auth/change-password' && $method === 'POST') { return true; }
    if ($role === 'manager') { return true; }

    if ($method === 'GET' && in_array($path, ['/api/branches', '/api/categories', '/api/suppliers', '/api/products', '/api/inventory/low-stock'], true)) {
      return true;
    }
    if ($method === 'GET' && preg_match('#^/api/products/\d+$#', $path)) { return true; }

    if ($role === 'cashier') {
      return ($method === 'POST' && ($path === '/api/sales' || $path === '/api/customers'))
        || ($method === 'GET' && in_array($path, ['/api/customers', '/api/customers/all'], true));
    }
    if ($role === 'storekeeper') {
      return ($path === '/api/purchase-orders' && in_array($method, ['GET', 'POST'], true))
        || (preg_match('#^/api/purchase-orders/\d+$#', $path) && in_array($method, ['GET', 'PUT', 'DELETE'], true))
        || ($path === '/api/purchase-orders/receive' && $method === 'POST');
    }
    return false;
  }

  public static function logout(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
      $params = session_get_cookie_params();
      setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
      ]);
    }
    session_destroy();
  }

  public static function registrationAvailable(string $remoteAddress, string $serverAddress = ''): bool {
    if (!self::isLocalAddress($remoteAddress, $serverAddress)) { return false; }
    $statement = Database::pdo()->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND password_hash <> ?");
    $statement->execute([self::UNCONFIGURED_ADMIN_HASH]);
    return (int)$statement->fetchColumn() === 0;
  }

  public static function registerFirstAdmin(
    string $fullName,
    string $email,
    string $password,
    string $remoteAddress,
    string $serverAddress = ''
  ): ?array {
    if (!self::isLocalAddress($remoteAddress, $serverAddress)) { return null; }

    $fullName = trim($fullName);
    $email = strtolower(trim($email));
    if ($fullName === '' || strlen($fullName) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120 || strlen($password) < 12) {
      throw new \InvalidArgumentException('Enter a valid name and email, and a password of at least 12 characters');
    }

    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
      $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
      $placeholder = $pdo->prepare("SELECT id FROM users WHERE role = 'admin' AND password_hash = ? ORDER BY id LIMIT 1");
      $placeholder->execute([self::UNCONFIGURED_ADMIN_HASH]);
      $placeholderId = $placeholder->fetchColumn();
      $existingAdmins = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND password_hash <> ?");
      $existingAdmins->execute([self::UNCONFIGURED_ADMIN_HASH]);
      if ((int)$existingAdmins->fetchColumn() > 0) {
        $pdo->rollBack();
        return null;
      }

      if ($placeholderId === false) {
        $emailCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(?)');
        $emailCheck->execute([$email]);
      } else {
        $emailCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(?) AND id <> ?');
        $emailCheck->execute([$email, $placeholderId]);
      }
      if ((int)$emailCheck->fetchColumn() > 0) {
        throw new \InvalidArgumentException('That email address is already in use');
      }

      $passwordHash = password_hash($password, PASSWORD_DEFAULT);
      if ($placeholderId === false) {
        $insert = $pdo->prepare(
          "INSERT INTO users (full_name, email, password_hash, role, is_active)
           VALUES (?, ?, ?, 'admin', TRUE) RETURNING id"
        );
        $insert->execute([$fullName, $email, $passwordHash]);
        $userId = (int)$insert->fetchColumn();
      } else {
        $update = $pdo->prepare(
          "UPDATE users SET branch_id = NULL, full_name = ?, email = ?, password_hash = ?, is_active = TRUE
           WHERE id = ? RETURNING id"
        );
        $update->execute([$fullName, $email, $passwordHash, $placeholderId]);
        $userId = (int)$update->fetchColumn();
      }
      $user = ['id' => $userId, 'full_name' => $fullName, 'email' => $email, 'role' => 'admin', 'branch_id' => null];
      $pdo->commit();
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    return $user;
  }

  public static function isLocalAddress(string $address, string $serverAddress = ''): bool {
    $packedAddress = inet_pton($address);
    if ($packedAddress === false) { return false; }
    $normalizedAddress = self::normalizeAddress($packedAddress);
    if (strlen($normalizedAddress) === 4 && ord($normalizedAddress[0]) === 127) { return true; }
    if (strlen($normalizedAddress) === 16 && $normalizedAddress === inet_pton('::1')) { return true; }

    $normalizedServerAddress = self::normalizeAddress(inet_pton($serverAddress) ?: '');
    return $normalizedServerAddress !== '' && $normalizedAddress === $normalizedServerAddress;
  }

  private static function normalizeAddress(string $packedAddress): string {
    if (strlen($packedAddress) === 16
      && substr($packedAddress, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
      return substr($packedAddress, 12);
    }
    return $packedAddress;
  }

  private static function publicUser(array $user): array {
    return [
      'id' => (int)$user['id'],
      'full_name' => $user['full_name'],
      'email' => $user['email'],
      'role' => $user['role'],
      'branch_id' => $user['branch_id'] === null ? null : (int)$user['branch_id'],
    ];
  }
}
