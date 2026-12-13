<?php
namespace FreshMart;
use PDO;
final class Database {
  public static function pdo(): PDO {
    static $pdo = null;
    return $pdo ??= new PDO(
      sprintf('pgsql:host=%s;port=%s;dbname=%s', self::setting('DB_HOST', 'localhost'), self::setting('DB_PORT', '5432'), self::setting('DB_NAME', 'freshmart_db')),
      self::setting('DB_USER', 'freshmart'), self::setting('DB_PASSWORD', ''),
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  }

  private static function setting(string $name, string $default): string {
    $value = getenv($name);
    if ($value !== false && $value !== '') { return $value; }
    static $fileSettings = null;
    if ($fileSettings === null) {
      $path = dirname(__DIR__) . '/.env';
      $fileSettings = is_file($path) ? parse_ini_file($path, false, INI_SCANNER_RAW) : [];
      if ($fileSettings === false) { throw new \RuntimeException('Unable to read the application .env file'); }
    }
    return (string)($fileSettings[$name] ?? $default);
  }
}
