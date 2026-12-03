<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;
use SprintLedger\Http\AuthCookie;
use SprintLedger\Http\HttpException;
use SprintLedger\Middleware\AuthMiddleware;
use SprintLedger\Services\JwtService;

require_once __DIR__ . '/../src/Http/HttpException.php';
require_once __DIR__ . '/../src/Http/AuthCookie.php';
require_once __DIR__ . '/../src/Database/ConnectionFactory.php';
require_once __DIR__ . '/../src/Services/JwtService.php';
require_once __DIR__ . '/../src/Services/AuthService.php';
require_once __DIR__ . '/../src/Middleware/AuthMiddleware.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FAIL: integration tests must run from the command line." . PHP_EOL);
    exit(1);
}

function reportResult(string $result, string $label, string $detail = ''): void
{
    $suffix = $detail === '' ? '' : ' — ' . $detail;
    fwrite($result === 'FAIL' ? STDERR : STDOUT, $result . ': ' . $label . $suffix . PHP_EOL);
}

/** Collect values whose variable names identify them as secrets or personal data. */
function collectSensitiveValues(mixed $value, array &$sensitiveValues, string $key = ''): void
{
    if (is_array($value)) {
        foreach ($value as $childKey => $childValue) {
            collectSensitiveValues($childValue, $sensitiveValues, (string) $childKey);
        }
        return;
    }

    if (is_string($value) && $value !== ''
        && preg_match('/password|secret|token|passcode|email/i', $key) === 1
    ) {
        $sensitiveValues[] = $value;
    }
}

/** Show useful failure details while redacting credentials, tokens, and emails. */
function reportSafeException(string $label, Throwable $exception): void
{
    $sensitiveValues = [];
    foreach (['DB_PASSWORD', 'DB_USER', 'DB_HOST', 'DB_NAME', 'JWT_SECRET', 'ADMIN_PASSCODE'] as $name) {
        $value = getenv($name);
        if (is_string($value) && $value !== '') {
            $sensitiveValues[] = $value;
        }
    }
    foreach (['password', 'adminPasscode', 'passcode', 'validSession', 'rotated', 'register', 'testAccounts'] as $name) {
        if (array_key_exists($name, $GLOBALS)) {
            collectSensitiveValues($GLOBALS[$name], $sensitiveValues, $name);
        }
    }

    // Replace longer strings first so a short value cannot partially mask a longer one.
    usort($sensitiveValues, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));
    $message = $exception->getMessage();
    foreach (array_unique($sensitiveValues) as $sensitiveValue) {
        $message = str_replace($sensitiveValue, '[redacted]', $message);
    }
    $message = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email redacted]', $message) ?? '[message unavailable]';
    $message = preg_replace('/\bBearer\s+\S+/i', 'Bearer [redacted]', $message) ?? '[message unavailable]';
    $message = preg_replace('/\beyJ[A-Za-z0-9_-]*\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/', '[JWT redacted]', $message) ?? '[message unavailable]';
    $message = preg_replace('/\b[a-f0-9]{64}\b/i', '[token redacted]', $message) ?? '[message unavailable]';
    $message = preg_replace('/mysql:[^\s]*/i', '[database connection details redacted]', $message) ?? '[message unavailable]';
    $message = substr($message, 0, 500);

    // Use only the basename so a local Windows username/path is not printed.
    $sourceFile = basename($exception->getFile());
    reportResult('FAIL', $label, get_class($exception) . ': ' . $message . ' at ' . $sourceFile . ':' . $exception->getLine());
}

function sendApiRequest(
    string $baseUrl,
    string $method,
    string $path,
    ?array $body = null,
    ?string $accessToken = null,
    ?string $candidateKey = null,
    ?string $cookieOverride = null,
    bool $omitCookie = false,
    ?string $originOverride = null,
    bool $includeCsrfHeader = true,
    bool $includeOriginHeader = true
): array {
    global $testAccounts, $refreshCookie, $lastRefreshCookieHeader;

    // Mark the candidate before network I/O so a timeout after a committed
    // request still leaves enough information for ownership-checked cleanup.
    if ($candidateKey !== null) {
        $testAccounts[$candidateKey]['attempted'] = true;
    }

    $curl = curl_init($baseUrl . $path);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize the HTTP test client.');
    }

    $origin = $originOverride ?? (getenv('APP_URL') ?: '');
    if ($includeOriginHeader && $origin === '') {
        throw new RuntimeException('APP_URL is required for same-origin integration requests.');
    }
    $headers = ['Accept: application/json'];
    if ($includeOriginHeader) {
        $headers[] = 'Origin: ' . $origin;
    }
    if ($includeCsrfHeader) {
        $headers[] = 'X-SprintLedger-CSRF: 1';
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($accessToken !== null) {
        $headers[] = 'Authorization: Bearer ' . $accessToken;
    }
    $requestCookie = $cookieOverride ?? $refreshCookie;
    if (!$omitCookie && is_string($requestCookie) && $requestCookie !== '') {
        $headers[] = 'Cookie: ' . AuthCookie::NAME . '=' . $requestCookie;
    }

    $setCookieHeader = null;
    curl_setopt($curl, CURLOPT_HEADERFUNCTION, static function ($handle, string $line) use (&$setCookieHeader): int {
        if (stripos($line, 'Set-Cookie: ' . AuthCookie::NAME . '=') === 0) {
            $setCookieHeader = trim(substr($line, strlen('Set-Cookie: ')));
        }
        return strlen($line);
    });

    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }

    $responseBody = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if (is_string($setCookieHeader)) {
        $lastRefreshCookieHeader = $setCookieHeader;
        $cookiePair = explode(';', $setCookieHeader, 2)[0];
        $cookieValue = substr($cookiePair, strlen(AuthCookie::NAME) + 1);
        $refreshCookie = $cookieValue === '' ? null : $cookieValue;
    }
    if (!is_string($responseBody)) {
        if ($candidateKey !== null) {
            $testAccounts[$candidateKey]['creationMayHaveSucceeded'] = true;
        }
        throw new RuntimeException('The local API request failed or timed out.');
    }

    if ($candidateKey !== null) {
        $testAccounts[$candidateKey]['responseReceived'] = true;
        $testAccounts[$candidateKey]['responseStatus'] = $status;
        $testAccounts[$candidateKey]['creationMayHaveSucceeded'] = $status === 0 || $status === 201 || $status >= 500;
    }

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('The local API returned invalid JSON.');
    }

    // Remember server-returned IDs, but cleanup still works when a request
    // timed out after commit and no response body reached this test process.
    if ($candidateKey !== null && isset($decoded['user']['id']) && is_numeric($decoded['user']['id'])) {
        $responseUser = $decoded['user'];
        if (($responseUser['email'] ?? null) === $testAccounts[$candidateKey]['email']
            && ($responseUser['name'] ?? null) === $testAccounts[$candidateKey]['name']
        ) {
            $testAccounts[$candidateKey]['createdId'] = (int) $responseUser['id'];
        }
    }

    return [$status, $decoded];
}

function expectStatus(string $label, array $response, int $expected): void
{
    global $passed, $failed;
    if ($response[0] !== $expected) {
        $failed = true;
        reportResult('FAIL', $label, 'expected HTTP ' . $expected . ', received ' . $response[0]);
        throw new RuntimeException('An HTTP status check failed.');
    }

    $passed++;
    reportResult('PASS', $label, 'HTTP ' . $expected);
}

function expectCondition(string $label, bool $condition, string $failureDetail): void
{
    global $passed, $failed;
    if (!$condition) {
        $failed = true;
        reportResult('FAIL', $label, $failureDetail);
        throw new RuntimeException('An assertion failed.');
    }

    $passed++;
    reportResult('PASS', $label);
}

function skipCheck(string $label, string $reason): void
{
    global $skipped;
    $skipped++;
    reportResult('SKIP', $label, $reason);
}

function makeExpiredJwt(string $secret, int $userId, string $email): string
{
    $encode = static fn (string $part): string => rtrim(strtr(base64_encode($part), '+/', '-_'), '=');
    $header = $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $payload = $encode(json_encode([
        'sub' => $userId,
        'email' => $email,
        'role' => 'user',
        'iat' => time() - 1200,
        'exp' => time() - 600,
    ], JSON_THROW_ON_ERROR));
    $unsigned = $header . '.' . $payload;
    return $unsigned . '.' . $encode(hash_hmac('sha256', $unsigned, $secret, true));
}

$allowedBaseUrls = [
    'http://127.0.0.1:8092',
    'http://localhost:8092',
];
$baseUrl = getenv('AUTH_TEST_BASE_URL') ?: 'http://127.0.0.1:8092';
if (!in_array($baseUrl, $allowedBaseUrls, true)) {
    reportResult('FAIL', 'local target URL validation', 'only the approved loopback URL and port are allowed');
    reportResult('PASS', 'cleanup', 'URL validation stopped the run before any HTTP request');
    exit(1);
}

$testOrigin = getenv('APP_URL') ?: '';
if ($testOrigin === '' || AuthCookie::normalizeOrigin($testOrigin) === null) {
    reportResult('FAIL', 'frontend origin configuration', 'APP_URL must contain the expected frontend origin');
    reportResult('PASS', 'cleanup', 'configuration validation stopped the run before database or HTTP access');
    exit(1);
}

$jwtSecret = getenv('JWT_SECRET');
if ($jwtSecret === false || strlen($jwtSecret) < 32 || str_contains($jwtSecret, 'replace_with')) {
    reportResult('FAIL', 'JWT_SECRET configuration', 'a configured secret of at least 32 bytes is required');
    reportResult('PASS', 'cleanup', 'configuration validation stopped the run before any HTTP request');
    exit(1);
}

$testDatabaseName = getenv('DB_NAME') ?: '';
if (!str_ends_with(strtolower($testDatabaseName), '_test')) {
    reportResult('FAIL', 'isolated database guard', 'DB_NAME must be a disposable database ending in _test');
    reportResult('PASS', 'cleanup', 'database guard stopped the run before any database or HTTP request');
    exit(1);
}

try {
    // Validate the same secret requirements as the application without outputting it.
    new JwtService($jwtSecret);
} catch (Throwable) {
    reportResult('FAIL', 'JWT_SECRET configuration', 'the configured secret was rejected');
    reportResult('PASS', 'cleanup', 'configuration validation stopped the run before any HTTP request');
    exit(1);
}

if (!extension_loaded('curl')) {
    reportResult('FAIL', 'PHP cURL extension', 'curl_init() is unavailable in the PHP configuration used for this CLI run');
    reportResult('PASS', 'cleanup', 'dependency check stopped the run before any database connection or HTTP request');
    exit(1);
}

$passed = 0;
$skipped = 0;
$failed = false;
$cleanupPassed = false;
$testAccounts = [];
$refreshCookie = null;
$lastRefreshCookieHeader = null;
$pdo = null;
$runStartedAt = null;
$testId = null;

try {
    $pdo = ConnectionFactory::fromEnvironment();
    $runStartedAt = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    if (!is_string($runStartedAt) || $runStartedAt === '') {
        throw new RuntimeException('Could not establish the database cleanup time boundary.');
    }

    // Use 128 random bits and reserve every possible test email before any HTTP request.
    // If any address already exists, discard the whole candidate set and regenerate.
    $candidateEmails = [];
    $collisionFree = false;
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $testId = bin2hex(random_bytes(16));
        $marker = '[SprintLedgerAuthTest:' . $testId . ']';
        $candidateEmails = [
            'regular_user' => 'auth-user-' . $testId . '@example.test',
        ];

        $placeholders = implode(',', array_fill(0, count($candidateEmails), '?'));
        $collisionQuery = $pdo->prepare('SELECT email FROM users WHERE email IN (' . $placeholders . ')');
        $collisionQuery->execute(array_values($candidateEmails));
        if ($collisionQuery->fetchColumn() === false) {
            $collisionFree = true;
            $testAccounts = [
                'regular_user' => ['email' => $candidateEmails['regular_user'], 'name' => $marker . ' regular user', 'attempted' => false, 'createdId' => null, 'creationMayHaveSucceeded' => false],
            ];
            break;
        }
    }

    if (!$collisionFree) {
        throw new RuntimeException('Could not reserve collision-free test account emails.');
    }
    $passed++;
    reportResult('PASS', 'test account collision check', 'all candidate emails were absent before HTTP requests');

    $password = bin2hex(random_bytes(16));
    $candidateRegistration = [
        'name' => $testAccounts['regular_user']['name'],
        'email' => $testAccounts['regular_user']['email'],
        'password' => $password,
    ];
    expectStatus('cross-origin registration rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/register', $candidateRegistration, null, 'regular_user', null, false, 'http://evil.example'
    ), 403);
    expectStatus('registration without CSRF header rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/register', $candidateRegistration, null, 'regular_user', null, false, null, false
    ), 403);
    expectStatus('registration without Origin rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/register', $candidateRegistration, null, 'regular_user', null, false, null, true, false
    ), 403);
    expectStatus('refresh without cookie rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, null, true
    ), 401);
    expectStatus('invalid refresh cookie rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, bin2hex(random_bytes(32))
    ), 401);

    expectStatus('public admin bootstrap status removed', sendApiRequest(
        $baseUrl, 'GET', '/api/auth/bootstrap-status'
    ), 404);
    expectStatus('public admin creation route removed', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/setup-admin', ['name' => 'Visitor', 'email' => 'visitor@example.test', 'password' => 'not-a-real-password']
    ), 404);

    $register = sendApiRequest($baseUrl, 'POST', '/api/auth/register', [
        'name' => $testAccounts['regular_user']['name'],
        'email' => $testAccounts['regular_user']['email'],
        'password' => $password,
        'role' => 'admin', // Verify public input cannot choose a privileged role.
    ], null, 'regular_user');
    expectStatus('successful registration', $register, 201);
    expectCondition(
        'public registration assigns regular role',
        ($register[1]['user']['role'] ?? null) === 'user'
            && isset($register[1]['accessToken'], $register[1]['expiresAt'])
            && !array_key_exists('refreshToken', $register[1]),
        'registration response or role does not match the frontend contract'
    );

    $registrationCookie = $refreshCookie;
    $cookieHeader = (string) $lastRefreshCookieHeader;
    $expectedSecureCookie = str_starts_with(strtolower($testOrigin), 'https://');
    expectCondition(
        'registration sets a host-only HttpOnly refresh cookie with the expected flags',
        is_string($registrationCookie)
            && preg_match('/^' . preg_quote(AuthCookie::NAME, '/') . '=[a-f0-9]{64};/D', $cookieHeader) === 1
            && stripos($cookieHeader, 'Path=' . AuthCookie::PATH) !== false
            && stripos($cookieHeader, 'HttpOnly') !== false
            && stripos($cookieHeader, 'SameSite=Lax') !== false
            && stripos($cookieHeader, 'Domain=') === false
            && (stripos($cookieHeader, 'Secure') !== false) === $expectedSecureCookie,
        'refresh cookie flags did not match the configured origin'
    );

    $testUserId = (int) ($register[1]['user']['id'] ?? 0);
    $testAccounts['regular_user']['createdId'] = $testUserId > 0 ? $testUserId : null;
    $expiredRefreshCookie = bin2hex(random_bytes(32));
    $expiredRefresh = $pdo->prepare(
        'INSERT INTO refresh_tokens (user_id, token_hash, expires_at)
         VALUES (:user_id, :token_hash, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE))'
    );
    $expiredRefresh->execute([
        'user_id' => $testUserId,
        'token_hash' => hash('sha256', $expiredRefreshCookie),
    ]);
    expectStatus('expired refresh cookie rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, $expiredRefreshCookie
    ), 401);
    $storedUser = $pdo->prepare('SELECT password_hash FROM users WHERE email = :email AND name = :name');
    $storedUser->execute([
        'email' => $testAccounts['regular_user']['email'],
        'name' => $testAccounts['regular_user']['name'],
    ]);
    $storedPasswordHash = $storedUser->fetchColumn();
    expectCondition(
        'password stored as a verifiable hash',
        is_string($storedPasswordHash) && $storedPasswordHash !== $password
            && password_verify($password, $storedPasswordHash),
        'stored password hash was absent or invalid'
    );

    $storedRefresh = $pdo->prepare(
        'SELECT token_hash FROM refresh_tokens
         WHERE user_id = :user_id AND token_hash = :token_hash'
    );
    $storedRefresh->execute([
        'user_id' => $testUserId,
        'token_hash' => hash('sha256', (string) $registrationCookie),
    ]);
    $storedRefreshHash = $storedRefresh->fetchColumn();
    expectCondition(
        'refresh token stored as a SHA-256 hash',
        is_string($registrationCookie)
            && is_string($storedRefreshHash)
            && hash_equals(hash('sha256', $registrationCookie), $storedRefreshHash)
            && !hash_equals($registrationCookie, $storedRefreshHash),
        'stored refresh token did not match the expected hash'
    );

    $csrfCookie = $registrationCookie;
    expectStatus('refresh without CSRF header rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, $csrfCookie, false, null, false
    ), 403);
    expectStatus('refresh rejects an unapproved origin', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, $csrfCookie, false, 'http://evil.example'
    ), 403);

    expectStatus('duplicate email rejected', sendApiRequest($baseUrl, 'POST', '/api/auth/register', [
        'name' => $testAccounts['regular_user']['name'],
        'email' => $testAccounts['regular_user']['email'],
        'password' => $password,
    ], null, 'regular_user'), 409);
    expectStatus('cross-origin login rejected', sendApiRequest(
        $baseUrl,
        'POST',
        '/api/auth/login',
        ['email' => $testAccounts['regular_user']['email'], 'password' => $password],
        null,
        null,
        null,
        false,
        'http://evil.example'
    ), 403);
    expectStatus('login without CSRF header rejected', sendApiRequest(
        $baseUrl,
        'POST',
        '/api/auth/login',
        ['email' => $testAccounts['regular_user']['email'], 'password' => $password],
        null,
        null,
        null,
        false,
        null,
        false
    ), 403);
    $login = sendApiRequest($baseUrl, 'POST', '/api/auth/login', [
        'email' => $testAccounts['regular_user']['email'], 'password' => $password,
    ]);
    expectStatus('successful login', $login, 200);
    $loginCookie = $refreshCookie;
    expectCondition(
        'login returns no refresh token in JSON',
        !array_key_exists('refreshToken', $login[1]) && is_string($loginCookie),
        'refresh credential appeared in JSON or its cookie was missing'
    );
    expectStatus('incorrect password rejected', sendApiRequest($baseUrl, 'POST', '/api/auth/login', [
        'email' => $testAccounts['regular_user']['email'], 'password' => 'wrong-' . $password,
    ]), 401);

    $validSession = $register[1];
    expectStatus('valid access token verified by /me', sendApiRequest(
        $baseUrl, 'GET', '/api/auth/me', null, $validSession['accessToken']
    ), 200);
    expectStatus('invalid access token rejected', sendApiRequest(
        $baseUrl, 'GET', '/api/auth/me', null, 'not.a.valid.jwt'
    ), 401);
    expectStatus('expired access token rejected', sendApiRequest(
        $baseUrl,
        'GET',
        '/api/auth/me',
        null,
        makeExpiredJwt($jwtSecret, $testUserId, $testAccounts['regular_user']['email'])
    ), 401);
    expectStatus('unauthorized /me request rejected', sendApiRequest($baseUrl, 'GET', '/api/auth/me'), 401);

    $rotated = sendApiRequest($baseUrl, 'POST', '/api/auth/refresh', null, null, null, $loginCookie);
    expectStatus('refresh token rotated', $rotated, 200);
    $rotatedCookie = $refreshCookie;
    expectCondition(
        'refresh rotates only the cookie and returns no token in JSON',
        is_string($loginCookie)
            && is_string($rotatedCookie)
            && $rotatedCookie !== $loginCookie
            && !array_key_exists('refreshToken', $rotated[1]),
        'refresh cookie did not rotate or raw refresh token appeared in JSON'
    );
    $expireRevokedToken = $pdo->prepare(
        'UPDATE refresh_tokens SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)
         WHERE user_id = :user_id AND token_hash = :token_hash AND revoked_at IS NOT NULL'
    );
    $expireRevokedToken->execute([
        'user_id' => $testUserId,
        'token_hash' => hash('sha256', (string) $loginCookie),
    ]);
    expectCondition(
        'revoked token replay fixture is present',
        $expireRevokedToken->rowCount() === 1,
        'the rotated token was not marked revoked before replay testing'
    );
    expectStatus('revoked refresh token reuse rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, $loginCookie
    ), 401);
    expectStatus('replayed token revokes the replacement cookie', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, $rotatedCookie
    ), 401);
    $activeRefreshCount = $pdo->prepare(
        'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = :user_id AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()'
    );
    $activeRefreshCount->execute(['user_id' => $testUserId]);
    expectCondition(
        'refresh-token replay revokes every active session for the user',
        (int) $activeRefreshCount->fetchColumn() === 0,
        'an active refresh session remained after replay detection'
    );

    // A separate fresh login verifies explicit logout while its cookie is active.
    $logoutLogin = sendApiRequest($baseUrl, 'POST', '/api/auth/login', [
        'email' => $testAccounts['regular_user']['email'], 'password' => $password,
    ]);
    expectStatus('fresh login for logout test', $logoutLogin, 200);
    $logoutCookie = $refreshCookie;
    expectStatus('logout without CSRF header rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/logout', null, null, null, $logoutCookie, false, null, false
    ), 403);
    expectStatus('logout rejects an unapproved origin', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/logout', null, null, null, $logoutCookie, false, 'http://evil.example'
    ), 403);
    $logoutResponse = sendApiRequest($baseUrl, 'POST', '/api/auth/logout', null, null, null, $logoutCookie);
    expectStatus('successful logout', $logoutResponse, 200);
    expectCondition(
        'logout confirms revocation and expires the refresh cookie',
        ($logoutResponse[1]['revoked'] ?? false) === true
            && is_string($lastRefreshCookieHeader)
            && stripos($lastRefreshCookieHeader, 'Max-Age=0') !== false
            && stripos($lastRefreshCookieHeader, 'Path=' . AuthCookie::PATH) !== false
            && stripos($lastRefreshCookieHeader, 'HttpOnly') !== false
            && stripos($lastRefreshCookieHeader, 'SameSite=Lax') !== false,
        'logout did not confirm revocation or clear the cookie with matching attributes'
    );
    expectStatus('logged-out refresh cookie rejected', sendApiRequest(
        $baseUrl, 'POST', '/api/auth/refresh', null, null, null, $logoutCookie
    ), 401);

    // This is a direct unit check of the reusable role guard. The requested
    // auth routes contain no admin-only HTTP endpoint, so HTTP RBAC is not tested here.
    $middleware = (new ReflectionClass(AuthMiddleware::class))->newInstanceWithoutConstructor();
    try {
        $middleware->requireRole(['id' => $testUserId, 'role' => 'user'], 'admin');
        $failed = true;
        reportResult('FAIL', 'unit role guard rejects regular user', 'the guard allowed an admin-only operation');
    } catch (HttpException $exception) {
        if ($exception->statusCode !== 403) {
            $failed = true;
            reportResult('FAIL', 'unit role guard rejects regular user', 'unexpected status from role guard');
        } else {
            $passed++;
            reportResult('PASS', 'unit role guard rejects regular user', 'HTTP 403 exception');
        }
    }
    skipCheck('HTTP admin-only authorization', 'no admin-only HTTP route exists in the implemented auth endpoint set');
} catch (Throwable $exception) {
    $failed = true;
    reportSafeException('integration run stopped', $exception);
} finally {
    if ($pdo === null || $runStartedAt === null || $testAccounts === []) {
        // No HTTP request is sent until PDO and the collision preflight succeed.
        $cleanupPassed = true;
        reportResult('PASS', 'cleanup', 'no test requests were sent; no test account could have been created');
    } else {
        try {
            $ownedAccountQuery = $pdo->prepare(
                'SELECT id FROM users
                 WHERE email = :email AND name = :name AND created_at >= :run_started_at'
            );
            $deleteOwnedAccount = $pdo->prepare(
                'DELETE FROM users
                 WHERE id = :id AND email = :email AND name = :name AND created_at >= :run_started_at'
            );
            $removed = 0;
            $cleanupHadProblem = false;

            foreach ($testAccounts as $candidate) {
                if (!$candidate['attempted']) {
                    continue;
                }

                $ownedAccountQuery->execute([
                    'email' => $candidate['email'],
                    'name' => $candidate['name'],
                    'run_started_at' => $runStartedAt,
                ]);
                $ownedId = $ownedAccountQuery->fetchColumn();
                if ($ownedId === false) {
                    if ($candidate['creationMayHaveSucceeded'] || $candidate['createdId'] !== null) {
                        $cleanupHadProblem = true;
                        reportResult(
                            'FAIL',
                            'cleanup ownership verification',
                            'an attempted create may have succeeded, but no matching local database row was found'
                        );
                    }
                    continue;
                }

                $ownedId = (int) $ownedId;
                if ($candidate['createdId'] !== null && $candidate['createdId'] !== $ownedId) {
                    $cleanupHadProblem = true;
                    reportResult('FAIL', 'cleanup ownership check', 'candidate ID did not match the API response');
                    continue;
                }

                $deleteOwnedAccount->execute([
                    'id' => $ownedId,
                    'email' => $candidate['email'],
                    'name' => $candidate['name'],
                    'run_started_at' => $runStartedAt,
                ]);
                if ($deleteOwnedAccount->rowCount() !== 1) {
                    $cleanupHadProblem = true;
                    reportResult('FAIL', 'cleanup delete verification', 'the owned test account was not removed exactly once');
                    continue;
                }
                $removed++;
            }

            if ($cleanupHadProblem) {
                $failed = true;
                reportResult('FAIL', 'cleanup', 'one or more test-owned accounts could not be safely removed');
            } else {
                $cleanupPassed = true;
                reportResult(
                    'PASS',
                    'cleanup',
                    $removed . ' test-owned account(s) removed; related refresh-token and actor audit rows cascade by schema'
                );
            }
        } catch (Throwable $cleanupException) {
            $failed = true;
            reportSafeException('cleanup failed; inspect local database state before retrying', $cleanupException);
        }
    }
}

reportResult(
    $failed || !$cleanupPassed ? 'FAIL' : 'PASS',
    'test summary',
    $passed . ' passed, ' . $skipped . ' skipped, ' . ($failed || !$cleanupPassed ? 'at least 1' : '0') . ' failed'
);

if ($failed || !$cleanupPassed) {
    exit(1);
}
