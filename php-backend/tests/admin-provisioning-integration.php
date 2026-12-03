<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;

require_once __DIR__ . '/../src/Database/ConnectionFactory.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FAIL: this test must run from the command line." . PHP_EOL);
    exit(1);
}

function adminTestResult(string $state, string $name, string $detail = ''): void
{
    fwrite($state === 'FAIL' ? STDERR : STDOUT, $state . ': ' . $name
        . ($detail === '' ? '' : ' — ' . $detail) . PHP_EOL);
}

function invokeAdminCommand(array $payload): array
{
    $phpIni = php_ini_loaded_file();
    $command = $phpIni === false
        ? [PHP_BINARY, __DIR__ . '/../scripts/create-admin.php']
        : [PHP_BINARY, '-c', $phpIni, __DIR__ . '/../scripts/create-admin.php'];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the CLI provisioning command.');
    }
    fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    return [$exitCode, (string) $stdout, (string) $stderr];
}

$dbName = getenv('DB_NAME') ?: '';
if (!str_ends_with(strtolower($dbName), '_test')) {
    adminTestResult('FAIL', 'isolated database guard', 'DB_NAME must be a disposable database ending in _test');
    exit(1);
}

$passed = 0;
$failed = false;
$cleaned = false;
$pdo = null;
$email = null;
$secondEmail = null;
$marker = null;
$secondMarker = null;
$runStartedAt = null;
$createdId = null;

try {
    $pdo = ConnectionFactory::fromEnvironment();
    $runStartedAt = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    $existingAdminCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.name = 'admin'"
    )->fetchColumn();
    if ($existingAdminCount !== 0) {
        throw new RuntimeException('Disposable test database must start with no administrator.');
    }

    $id = bin2hex(random_bytes(16));
    $marker = '[SprintLedgerAdminCliTest:' . $id . ']';
    $secondMarker = $marker . ' second';
    $email = 'admin-cli-' . $id . '@example.test';
    $secondEmail = 'admin-second-' . $id . '@example.test';
    $collision = $pdo->prepare('SELECT email FROM users WHERE email IN (?, ?)');
    $collision->execute([$email, $secondEmail]);
    if ($collision->fetchColumn() !== false) {
        throw new RuntimeException('A generated test email already exists.');
    }
    adminTestResult('PASS', 'test email collision check');
    $passed++;

    $firstPassword = bin2hex(random_bytes(24));
    [$firstCode] = invokeAdminCommand(['name' => $marker . ' first admin', 'email' => $email, 'password' => $firstPassword]);
    $findCreated = $pdo->prepare(
        "SELECT u.id FROM users u INNER JOIN roles r ON r.id = u.role_id
         WHERE u.email = :email AND u.name = :name AND r.name = 'admin' AND u.created_at >= :started_at"
    );
    $findCreated->execute(['email' => $email, 'name' => $marker . ' first admin', 'started_at' => $runStartedAt]);
    $rowId = $findCreated->fetchColumn();
    if ($firstCode !== 0 || $rowId === false) {
        throw new RuntimeException('The owner CLI command did not create the first administrator.');
    }
    $createdId = (int) $rowId;
    $hashQuery = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
    $hashQuery->execute(['id' => $createdId]);
    $hash = $hashQuery->fetchColumn();
    if (!is_string($hash) || !password_verify($firstPassword, $hash)) {
        throw new RuntimeException('The CLI-created password hash could not be verified.');
    }
    adminTestResult('PASS', 'CLI creates first administrator with a password hash');
    $passed++;

    [$secondCode] = invokeAdminCommand([
        'name' => $secondMarker,
        'email' => $secondEmail,
        'password' => bin2hex(random_bytes(24)),
    ]);
    $adminCountAfterSecond = (int) $pdo->query(
        "SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.name = 'admin'"
    )->fetchColumn();
    if ($secondCode === 0 || $adminCountAfterSecond !== 1) {
        throw new RuntimeException('A second CLI attempt was not rejected without changing the admin count.');
    }
    adminTestResult('PASS', 'second initial-admin attempt rejected safely');
    $passed++;
} catch (Throwable $exception) {
    $failed = true;
    adminTestResult('FAIL', 'admin provisioning integration', get_class($exception) . ': ' . $exception->getMessage());
} finally {
    if ($pdo instanceof PDO && is_string($email) && is_string($secondEmail) && is_string($marker) && is_string($secondMarker) && is_string($runStartedAt)) {
        try {
            $cleaned = true;
            foreach ([[$email, $marker . ' first admin'], [$secondEmail, $secondMarker]] as [$candidateEmail, $candidateName]) {
                $owned = $pdo->prepare(
                    "SELECT u.id FROM users u INNER JOIN roles r ON r.id = u.role_id
                     WHERE u.email = :email AND u.name = :name AND r.name = 'admin' AND u.created_at >= :started_at"
                );
                $owned->execute(['email' => $candidateEmail, 'name' => $candidateName, 'started_at' => $runStartedAt]);
                $row = $owned->fetchColumn();
                if ($candidateEmail === $email && $row !== false && $createdId !== null && (int) $row !== $createdId) {
                    $cleaned = false;
                    continue;
                }
                if ($row !== false) {
                    $delete = $pdo->prepare(
                        'DELETE FROM users WHERE id = :id AND email = :email AND name = :name AND created_at >= :started_at'
                    );
                    $delete->execute(['id' => $row, 'email' => $candidateEmail, 'name' => $candidateName, 'started_at' => $runStartedAt]);
                    $cleaned = $cleaned && $delete->rowCount() === 1;
                }
            }
        } catch (Throwable) {
            $cleaned = false;
        }
    }
    adminTestResult($cleaned ? 'PASS' : 'FAIL', 'cleanup', $cleaned ? 'only the identified test admin was removed' : 'test admin cleanup was not verified');
}

adminTestResult(!$failed && $cleaned ? 'PASS' : 'FAIL', 'test summary', $passed . ' passed, 0 skipped, ' . ($failed || !$cleaned ? 'at least 1' : '0') . ' failed');
exit($failed || !$cleaned ? 1 : 0);
