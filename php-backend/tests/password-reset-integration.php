<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;
use SprintLedger\Http\AuthCookie;

require_once __DIR__ . '/../src/Database/ConnectionFactory.php';
require_once __DIR__ . '/../src/Http/AuthCookie.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FAIL: integration tests must run from the command line." . PHP_EOL);
    exit(1);
}

function resetTestResult(string $state, string $label, string $detail = ''): void
{
    fwrite($state === 'FAIL' ? STDERR : STDOUT, $state . ': ' . $label
        . ($detail === '' ? '' : ' — ' . $detail) . PHP_EOL);
}

function resetApi(
    string $baseUrl,
    string $path,
    ?array $body = null,
    ?string $cookieOverride = null,
    bool $omitCookie = false,
    ?string $originOverride = null,
    bool $includeCsrfHeader = true
): array
{
    global $refreshCookie, $lastRefreshCookieHeader;

    $handle = curl_init($baseUrl . $path);
    if ($handle === false) {
        throw new RuntimeException('Could not initialize local HTTP test client.');
    }
    $origin = $originOverride ?? (getenv('APP_URL') ?: '');
    if ($origin === '') {
        throw new RuntimeException('APP_URL is required for same-origin integration requests.');
    }
    $headers = ['Accept: application/json', 'Origin: ' . $origin];
    if ($includeCsrfHeader) {
        $headers[] = 'X-SprintLedger-CSRF: 1';
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $requestCookie = $cookieOverride ?? $refreshCookie;
    if (!$omitCookie && is_string($requestCookie) && $requestCookie !== '') {
        $headers[] = 'Cookie: ' . AuthCookie::NAME . '=' . $requestCookie;
    }

    $setCookieHeader = null;
    curl_setopt($handle, CURLOPT_HEADERFUNCTION, static function ($curl, string $line) use (&$setCookieHeader): int {
        if (stripos($line, 'Set-Cookie: ' . AuthCookie::NAME . '=') === 0) {
            $setCookieHeader = trim(substr($line, strlen('Set-Cookie: ')));
        }
        return strlen($line);
    });
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 15,
    ]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if (is_string($setCookieHeader)) {
        $lastRefreshCookieHeader = $setCookieHeader;
        $cookiePair = explode(';', $setCookieHeader, 2)[0];
        $cookieValue = substr($cookiePair, strlen(AuthCookie::NAME) + 1);
        $refreshCookie = $cookieValue === '' ? null : $cookieValue;
    }
    if (!is_string($raw)) {
        throw new RuntimeException('The local API request failed or timed out.');
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('The local API returned invalid JSON.');
    }
    return [$status, $decoded];
}

function resetCheck(string $label, bool $condition, string $detail = 'check did not match the expected result'): void
{
    global $passed, $failed;
    if (!$condition) {
        $failed = true;
        resetTestResult('FAIL', $label, $detail);
        return;
    }
    $passed++;
    resetTestResult('PASS', $label);
}

function findResetMessage(string $outbox, array $before, string $recipient): array
{
    foreach (glob(rtrim($outbox, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.eml') ?: [] as $file) {
        if (in_array($file, $before, true)) {
            continue;
        }
        $content = file_get_contents($file);
        if (!is_string($content) || !str_starts_with($content, 'To: ' . $recipient . "\r\n")) {
            continue;
        }
        if (preg_match('~reset-password#token=([a-f0-9]{64})~', $content, $match) === 1) {
            return [$file, $match[1]];
        }
    }
    throw new RuntimeException('A matching private local reset message was not written.');
}

function startConsumeWorker(string $token, string $password): array
{
    $pipes = [];
    $process = proc_open(
        php_ini_loaded_file() === false
            ? [PHP_BINARY, __DIR__ . '/password-reset-consume-worker.php']
            : [PHP_BINARY, '-c', php_ini_loaded_file(), __DIR__ . '/password-reset-consume-worker.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start concurrent reset worker.');
    }
    fwrite($pipes[0], json_encode(['token' => $token, 'password' => $password], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    return [$process, $pipes];
}

$allowedUrls = ['http://127.0.0.1:8092', 'http://localhost:8092'];
$baseUrl = getenv('RESET_TEST_BASE_URL') ?: 'http://127.0.0.1:8092';
$outbox = getenv('MAIL_LOCAL_OUTBOX') ?: '';
$rateKey = getenv('RESET_RATE_LIMIT_KEY') ?: '';
if (!in_array($baseUrl, $allowedUrls, true)) {
    resetTestResult('FAIL', 'local target URL validation', 'only the approved loopback URLs are allowed');
    exit(1);
}
$testOrigin = getenv('APP_URL') ?: '';
if ($testOrigin === '' || AuthCookie::normalizeOrigin($testOrigin) === null) {
    resetTestResult('FAIL', 'frontend origin configuration', 'APP_URL must contain the expected frontend origin');
    exit(1);
}
$testDatabaseName = getenv('DB_NAME') ?: '';
if (!str_ends_with(strtolower($testDatabaseName), '_test')) {
    resetTestResult('FAIL', 'isolated database guard', 'DB_NAME must be a disposable database ending in _test');
    exit(1);
}
if (!extension_loaded('curl') || $rateKey === '' || getenv('MAIL_TRANSPORT') !== 'local' || !is_dir($outbox)) {
    resetTestResult('FAIL', 'local test configuration', 'cURL, local mail outbox, and reset rate-limit key are required');
    exit(1);
}

$passed = 0;
$failed = false;
$accountCleanupState = 'SKIP';
$outboxCleanupPassed = true;
$rateCleanupState = 'SKIP';
$pdo = null;
$email = null;
$name = null;
$userId = null;
$runStartedAt = null;
$newMessages = [];
$refreshCookie = null;
$lastRefreshCookieHeader = null;
$beforeMessages = glob(rtrim($outbox, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.eml') ?: [];
$ipRateBaseline = [];
$ipRateHash = hash_hmac('sha256', '127.0.0.1', $rateKey);
$ipRateWindow = gmdate('Y-m-d H:i:s', intdiv(time(), 600) * 600);
$oldPassword = bin2hex(random_bytes(24));
$newPassword = bin2hex(random_bytes(24));
$testId = bin2hex(random_bytes(16));
$name = '[SprintLedgerPasswordResetTest:' . $testId . '] test user';
$email = 'password-reset-' . $testId . '@example.test';

try {
    $pdo = ConnectionFactory::fromEnvironment();
    $runStartedAt = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    $readRateBaseline = $pdo->prepare(
        'SELECT attempts FROM password_reset_rate_limits
         WHERE operation = :operation AND subject_hash = :subject_hash AND window_start = :window_start'
    );
    foreach (['request_ip', 'validate_ip', 'confirm_ip'] as $operation) {
        $readRateBaseline->execute(['operation' => $operation, 'subject_hash' => $ipRateHash, 'window_start' => $ipRateWindow]);
        $existingAttempts = $readRateBaseline->fetchColumn();
        $ipRateBaseline[$operation] = $existingAttempts === false ? null : (int) $existingAttempts;
    }
    $collision = $pdo->prepare('SELECT id FROM users WHERE email = :email');
    $collision->execute(['email' => $email]);
    if ($collision->fetchColumn() !== false) {
        throw new RuntimeException('Generated test email already exists; no HTTP request was sent.');
    }
    resetCheck('candidate email absent before HTTP requests', true);

    $registration = resetApi($baseUrl, '/api/auth/register', [
        'name' => $name,
        'email' => $email,
        'password' => $oldPassword,
    ]);
    if ($registration[0] !== 201 || !isset($registration[1]['user']['id'], $registration[1]['accessToken'])
        || array_key_exists('refreshToken', $registration[1]) || !is_string($refreshCookie)
    ) {
        throw new RuntimeException('Test account registration did not return the expected session.');
    }
    $preResetCookie = $refreshCookie;
    $userId = (int) $registration[1]['user']['id'];
    resetCheck('test account registered as contributor', ($registration[1]['user']['role'] ?? null) === 'user');

    $knownResponse = resetApi($baseUrl, '/api/auth/password-reset/request', ['email' => $email]);
    $unknownResponse = resetApi($baseUrl, '/api/auth/password-reset/request', ['email' => 'unknown-' . $testId . '@example.test']);
    resetCheck(
        'registered-email reset request status',
        $knownResponse[0] === 202,
        'received HTTP ' . $knownResponse[0] . '; expected HTTP 202'
    );
    resetCheck(
        'unregistered-email reset request status',
        $unknownResponse[0] === 202,
        'received HTTP ' . $unknownResponse[0] . '; expected HTTP 202'
    );
    $publicBodiesMatch = $knownResponse[1] === $unknownResponse[1];
    resetCheck(
        'registered and unregistered public response bodies match',
        $publicBodiesMatch,
        $publicBodiesMatch ? 'JSON bodies match' : 'JSON bodies differ; response contents withheld'
    );
    [$firstMessage, $firstToken] = findResetMessage($outbox, $beforeMessages, $email);
    $newMessages[] = $firstMessage;
    $storedHashQuery = $pdo->prepare('SELECT token_hash FROM password_reset_tokens WHERE user_id = :id ORDER BY id DESC LIMIT 1');
    $storedHashQuery->execute(['id' => $userId]);
    resetCheck('only a SHA-256 reset token hash is stored', hash_equals(hash('sha256', $firstToken), (string) $storedHashQuery->fetchColumn()));

    $secondRequest = resetApi($baseUrl, '/api/auth/password-reset/request', ['email' => $email]);
    resetCheck('new request retains generic response', $secondRequest === $knownResponse);
    [$secondMessage, $secondToken] = findResetMessage($outbox, [...$beforeMessages, $firstMessage], $email);
    $newMessages[] = $secondMessage;
    resetCheck('previous unused reset link is invalidated', resetApi($baseUrl, '/api/auth/password-reset/validate', ['token' => $firstToken])[0] === 410);
    resetCheck('current reset link validates', resetApi($baseUrl, '/api/auth/password-reset/validate', ['token' => $secondToken]) === [200, ['valid' => true]]);

    $expiredToken = bin2hex(random_bytes(32));
    $insertExpired = $pdo->prepare(
        'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE))'
    );
    $insertExpired->execute(['user_id' => $userId, 'token_hash' => hash('sha256', $expiredToken)]);
    resetCheck('expired reset token is rejected', resetApi($baseUrl, '/api/auth/password-reset/validate', ['token' => $expiredToken])[0] === 410);

    $workerOne = startConsumeWorker($secondToken, $newPassword);
    $workerTwo = startConsumeWorker($secondToken, $newPassword);
    $outputOne = stream_get_contents($workerOne[1][1]);
    fclose($workerOne[1][1]);
    fclose($workerOne[1][2]);
    $exitOne = proc_close($workerOne[0]);
    $outputTwo = stream_get_contents($workerTwo[1][1]);
    fclose($workerTwo[1][1]);
    fclose($workerTwo[1][2]);
    $exitTwo = proc_close($workerTwo[0]);
    $raceOutcomes = [$outputOne, $outputTwo];
    sort($raceOutcomes);
    resetCheck('concurrent consumption permits exactly one reset',
        $exitOne === 0 && $exitTwo === 0 && $raceOutcomes === ['CONSUMED', 'REJECTED']);

    resetCheck('reused reset token is rejected', resetApi($baseUrl, '/api/auth/password-reset/confirm', [
        'token' => $secondToken, 'password' => $newPassword,
    ])[0] === 410);
    resetCheck('old password no longer works', resetApi($baseUrl, '/api/auth/login', ['email' => $email, 'password' => $oldPassword])[0] === 401);
    $newPasswordLogin = resetApi($baseUrl, '/api/auth/login', ['email' => $email, 'password' => $newPassword]);
    resetCheck('new password works', $newPasswordLogin[0] === 200 && !array_key_exists('refreshToken', $newPasswordLogin[1]));
    $postResetCookie = $refreshCookie;
    resetCheck('new password login issued a private refresh cookie', is_string($postResetCookie));
    resetCheck('pre-reset refresh cookie is revoked', resetApi(
        $baseUrl, '/api/auth/refresh', null, $preResetCookie
    )[0] === 401);

    $thirdRequest = resetApi($baseUrl, '/api/auth/password-reset/request', ['email' => $email]);
    resetCheck('per-account request limit keeps the same public response', $thirdRequest === $knownResponse);
    [$thirdMessage] = findResetMessage($outbox, [...$beforeMessages, ...$newMessages], $email);
    $newMessages[] = $thirdMessage;
    $emailLimitedResponse = resetApi($baseUrl, '/api/auth/password-reset/request', ['email' => $email]);
    resetCheck('email-based suppression does not reveal account state', $emailLimitedResponse === $knownResponse);
    $afterEmailLimitMessages = glob(rtrim($outbox, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.eml') ?: [];
    resetCheck('email rate limit suppresses additional delivery', count(array_diff($afterEmailLimitMessages, [...$beforeMessages, ...$newMessages])) === 0);

    $repeatedValidateToken = bin2hex(random_bytes(32));
    $tokenValidateLimited = false;
    for ($attempt = 0; $attempt < 11; $attempt++) {
        $response = resetApi($baseUrl, '/api/auth/password-reset/validate', ['token' => $repeatedValidateToken]);
        if ($response[0] === 429) {
            $tokenValidateLimited = true;
            break;
        }
    }
    resetCheck('token validation also limits repeated attempts against one token', $tokenValidateLimited);

    $repeatedConfirmToken = bin2hex(random_bytes(32));
    $tokenConfirmLimited = false;
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $response = resetApi($baseUrl, '/api/auth/password-reset/confirm', [
            'token' => $repeatedConfirmToken, 'password' => $newPassword,
        ]);
        if ($response[0] === 429) {
            $tokenConfirmLimited = true;
            break;
        }
    }
    resetCheck('confirmation also limits repeated attempts against one token', $tokenConfirmLimited);

    // Exercise the persistent per-IP request limit without producing email.
    $requestLimited = false;
    for ($attempt = 0; $attempt < 32; $attempt++) {
        $response = resetApi($baseUrl, '/api/auth/password-reset/request', [
            'email' => 'rate-limit-' . $testId . '-' . $attempt . '@example.test',
        ]);
        if ($response[0] === 429) {
            $requestLimited = true;
            break;
        }
    }
    resetCheck('request endpoint enforces an IP-based rate limit', $requestLimited);

    $validateLimited = false;
    for ($attempt = 0; $attempt < 62; $attempt++) {
        $response = resetApi($baseUrl, '/api/auth/password-reset/validate', ['token' => bin2hex(random_bytes(32))]);
        if ($response[0] === 429) {
            $validateLimited = true;
            break;
        }
    }
    resetCheck('token validation endpoint enforces an IP-based rate limit', $validateLimited);

    $confirmLimited = false;
    for ($attempt = 0; $attempt < 22; $attempt++) {
        $response = resetApi($baseUrl, '/api/auth/password-reset/confirm', [
            'token' => bin2hex(random_bytes(32)), 'password' => $newPassword,
        ]);
        if ($response[0] === 429) {
            $confirmLimited = true;
            break;
        }
    }
    resetCheck('confirmation endpoint enforces an IP-based rate limit', $confirmLimited);
} catch (Throwable $exception) {
    $failed = true;
    resetTestResult('FAIL', 'password reset integration stopped', get_class($exception) . ': ' . preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email redacted]', $exception->getMessage()));
} finally {
    if ($pdo instanceof PDO && is_string($email) && is_string($name) && is_string($runStartedAt)) {
        $accountCleanupState = 'FAIL';
        try {
            $findOwned = $pdo->prepare(
                "SELECT u.id FROM users u INNER JOIN roles r ON r.id = u.role_id
                 WHERE u.email = :email AND u.name = :name AND r.name = 'user' AND u.created_at >= :started_at"
            );
            $findOwned->execute(['email' => $email, 'name' => $name, 'started_at' => $runStartedAt]);
            $ownedId = $findOwned->fetchColumn();
            if ($ownedId === false) {
                $accountCleanupState = $userId === null ? 'PASS' : 'FAIL';
            } elseif ($userId !== null && (int) $ownedId !== $userId) {
                $accountCleanupState = 'FAIL';
            } else {
                $delete = $pdo->prepare('DELETE FROM users WHERE id = :id AND email = :email AND name = :name AND created_at >= :started_at');
                $delete->execute(['id' => $ownedId, 'email' => $email, 'name' => $name, 'started_at' => $runStartedAt]);
                $accountCleanupState = $delete->rowCount() === 1 ? 'PASS' : 'FAIL';
            }
        } catch (Throwable) {
            $accountCleanupState = 'FAIL';
        }
    }

    if (is_string($email)) {
        $messageFiles = glob(rtrim($outbox, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.eml');
        if ($messageFiles === false) {
            $outboxCleanupPassed = false;
        } else {
            foreach ($messageFiles as $messageFile) {
                if (in_array($messageFile, $beforeMessages, true)) {
                    continue;
                }
                $content = @file_get_contents($messageFile);
                if (!is_string($content)) {
                    $outboxCleanupPassed = false;
                    continue;
                }
                if (str_starts_with($content, 'To: ' . $email . "\r\n") && !@unlink($messageFile)) {
                    $outboxCleanupPassed = false;
                }
            }
        }
    }
    if ($pdo instanceof PDO && $ipRateBaseline !== []) {
        $rateCleanupState = 'PASS';
        try {
            $restore = $pdo->prepare(
                'INSERT INTO password_reset_rate_limits (operation, subject_hash, window_start, attempts)
                 VALUES (:operation, :subject_hash, :window_start, :attempts)
                 ON DUPLICATE KEY UPDATE attempts = VALUES(attempts)'
            );
            $remove = $pdo->prepare(
                'DELETE FROM password_reset_rate_limits
                 WHERE operation = :operation AND subject_hash = :subject_hash AND window_start = :window_start'
            );
            foreach ($ipRateBaseline as $operation => $attempts) {
                if ($attempts === null) {
                    $remove->execute(['operation' => $operation, 'subject_hash' => $ipRateHash, 'window_start' => $ipRateWindow]);
                } else {
                    $restore->execute(['operation' => $operation, 'subject_hash' => $ipRateHash, 'window_start' => $ipRateWindow, 'attempts' => $attempts]);
                }
            }
        } catch (Throwable) {
            $rateCleanupState = 'FAIL';
        }
    }

    resetTestResult(
        $accountCleanupState,
        'account cleanup',
        match ($accountCleanupState) {
            'PASS' => 'test account was removed or no test account was created',
            'FAIL' => 'test account cleanup could not be verified',
            default => 'database connection or cleanup boundary was unavailable; no account cleanup was attempted',
        }
    );
    resetTestResult(
        $outboxCleanupPassed ? 'PASS' : 'FAIL',
        'outbox cleanup',
        $outboxCleanupPassed ? 'new messages for the exact test recipient were removed' : 'one or more new outbox files could not be safely checked or removed'
    );
    resetTestResult(
        $rateCleanupState,
        'rate-limit cleanup',
        match ($rateCleanupState) {
            'PASS' => 'captured localhost IP counters were restored to their pre-test values',
            'FAIL' => 'captured localhost IP counters could not be restored',
            default => 'rate-limit cleanup was not needed or no database baseline was available',
        }
    );
}

$cleanupFailed = $accountCleanupState === 'FAIL' || !$outboxCleanupPassed || $rateCleanupState === 'FAIL';
resetTestResult(!$failed && !$cleanupFailed ? 'PASS' : 'FAIL', 'test summary', $passed . ' passed, 0 skipped, ' . ($failed || $cleanupFailed ? 'at least 1' : '0') . ' failed');
exit($failed || $cleanupFailed ? 1 : 0);
