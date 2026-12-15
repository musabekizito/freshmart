<?php
require __DIR__ . '/../vendor/autoload.php';

use FreshMart\Database;

function prompt(string $label): string {
  fwrite(STDOUT, $label);
  return trim((string)fgets(STDIN));
}

function promptPassword(): string {
  if (PHP_OS_FAMILY === 'Windows') {
    $command = 'powershell -NoProfile -Command "$s=Read-Host \'Admin password\' -AsSecureString; $p=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($s); try {[Console]::Write([Runtime.InteropServices.Marshal]::PtrToStringBSTR($p))} finally {[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($p)}"';
    $process = proc_open($command, [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Unable to start a hidden password prompt'); }
    $password = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) { throw new RuntimeException('Unable to read the administrator password'); }
    return (string)$password;
  }

  fwrite(STDOUT, 'Admin password: ');
  exec('stty -echo');
  try {
    $password = trim((string)fgets(STDIN));
  } finally {
    exec('stty echo');
    fwrite(STDOUT, PHP_EOL);
  }
  return $password;
}

$fullName = prompt('Admin full name: ');
$email = prompt('Admin email: ');
$password = promptPassword();
$confirmation = promptPassword();

if ($fullName === '' || strlen($fullName) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120 || strlen($password) < 12 || $password !== $confirmation) {
  fwrite(STDERR, "Enter a name (max 100 characters), valid email (max 120 characters), and matching passwords of at least 12 characters.\n");
  exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$statement = Database::pdo()->prepare(
  "INSERT INTO users (full_name, email, password_hash, role, is_active)
   VALUES (?, ?, ?, 'admin', TRUE)
   ON CONFLICT (email) DO UPDATE
   SET full_name = EXCLUDED.full_name, password_hash = EXCLUDED.password_hash, role = 'admin', is_active = TRUE"
);
$statement->execute([$fullName, strtolower($email), $hash]);
fwrite(STDOUT, "Admin account ready for {$email}.\n");
