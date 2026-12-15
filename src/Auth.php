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
      'SELECT id, full_name, email, password_hash, role FROM users WHERE LOWER(email) = LOWER(?) AND is_active = TRUE LIMIT 1'
    );
    $statement->execute([trim($email)]);
    $user = $statement->fetch();
    if (!$user || $user['role'] !== 'admin' || !password_verify($password, $user['password_hash'])) {
      return null;
    }

    session_regenerate_id(true);
    $_SESSION['admin_user_id'] = (int)$user['id'];
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
      Database::pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }
    return self::publicUser($user);
  }

  public static function currentAdmin(): ?array {
    $userId = $_SESSION['admin_user_id'] ?? null;
    if (!is_int($userId) || $userId < 1) { return null; }

    $statement = Database::pdo()->prepare(
      "SELECT id, full_name, email FROM users WHERE id = ? AND role = 'admin' AND is_active = TRUE"
    );
    $statement->execute([$userId]);
    $user = $statement->fetch();
    if (!$user) {
      unset($_SESSION['admin_user_id']);
      return null;
    }
    return ['id' => (int)$user['id'], 'full_name' => $user['full_name'], 'email' => $user['email']];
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
      $user = ['id' => $userId, 'full_name' => $fullName, 'email' => $email];
      $pdo->commit();
    } catch (\Throwable $e) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $e;
    }

    session_regenerate_id(true);
    $_SESSION['admin_user_id'] = $user['id'];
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
    return ['id' => (int)$user['id'], 'full_name' => $user['full_name'], 'email' => $user['email']];
  }
}
