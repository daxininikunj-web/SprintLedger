<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;

require_once __DIR__ . '/../src/Database/ConnectionFactory.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "FAIL: integration tests must run from the command line." . PHP_EOL);
    exit(1);
}

function adminApiResult(string $state, string $label, string $detail = ''): void
{
    fwrite($state === 'FAIL' ? STDERR : STDOUT, $state . ': ' . $label
        . ($detail === '' ? '' : ' — ' . $detail) . PHP_EOL);
}

function adminApiCheck(string $label, bool $condition, string $detail = 'response did not match the expected contract'): bool
{
    global $passed, $failed;
    if (!$condition) {
        $failed = true;
        adminApiResult('FAIL', $label, $detail);
        return false;
    }

    $passed++;
    adminApiResult('PASS', $label);
    return true;
}

function adminApiSkip(string $label, string $reason): void
{
    global $skipped;
    $skipped++;
    adminApiResult('SKIP', $label, $reason);
}

/** Send a request only to the already validated local test server. */
function adminApiRequest(string $baseUrl, string $method, string $path, ?array $body = null, ?string $token = null): array
{
    $curl = curl_init($baseUrl . $path);
    if ($curl === false) {
        throw new RuntimeException('Could not initialize the local HTTP test client.');
    }

    $origin = getenv('APP_URL') ?: '';
    if ($origin === '') {
        throw new RuntimeException('APP_URL is required for same-origin integration requests.');
    }
    $headers = [
        'Accept: application/json',
        'Origin: ' . $origin,
        'X-SprintLedger-CSRF: 1',
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 15,
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }

    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if (!is_string($raw)) {
        throw new RuntimeException('The local API request failed or timed out.');
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('The local API returned invalid JSON.');
    }

    return [$status, $decoded];
}

function adminApiStatus(string $label, array $response, int $expected): bool
{
    return adminApiCheck(
        $label,
        $response[0] === $expected,
        'expected HTTP ' . $expected . ', received HTTP ' . (int) ($response[0] ?? 0)
    );
}

/** Report only exception class; messages can include local paths or request data. */
function adminApiSafeException(string $label, Throwable $exception): void
{
    adminApiResult('FAIL', $label, get_class($exception) . ' (details withheld)');
}

function adminApiHasOnlyKeys(array $row, array $expectedKeys): bool
{
    $actualKeys = array_keys($row);
    sort($actualKeys);
    sort($expectedKeys);
    return $actualKeys === $expectedKeys;
}

/** Read the JWT payload claim for this assertion only; no token is printed. */
function adminApiJwtRoleClaim(string $token): ?string
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    $payload = strtr($parts[1], '-_', '+/');
    $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
    $decoded = base64_decode($payload, true);
    if (!is_string($decoded)) {
        return null;
    }
    $claims = json_decode($decoded, true);
    return is_array($claims) && is_string($claims['role'] ?? null) ? $claims['role'] : null;
}

$allowedBaseUrls = ['http://127.0.0.1:8092', 'http://localhost:8092'];
$baseUrl = getenv('ADMIN_API_TEST_BASE_URL') ?: 'http://127.0.0.1:8092';
if (!in_array($baseUrl, $allowedBaseUrls, true)) {
    adminApiResult('FAIL', 'local target URL validation', 'only the approved loopback URLs on port 8092 are allowed');
    adminApiResult('PASS', 'cleanup', 'URL validation stopped before database access or HTTP requests');
    exit(1);
}

$databaseName = getenv('DB_NAME') ?: '';
if (strtolower($databaseName) !== 'sprintledger_test') {
    adminApiResult('FAIL', 'isolated database guard', 'DB_NAME must be exactly sprintledger_test');
    adminApiResult('PASS', 'cleanup', 'database validation stopped before connecting or sending HTTP requests');
    exit(1);
}

$databaseUser = getenv('DB_USER') ?: '';
if ($databaseUser === '' || strtolower($databaseUser) === 'root') {
    adminApiResult('FAIL', 'restricted database account guard', 'DB_USER must name the restricted application account');
    adminApiResult('PASS', 'cleanup', 'account validation stopped before connecting or sending HTTP requests');
    exit(1);
}

if (!extension_loaded('curl')) {
    adminApiResult('FAIL', 'PHP cURL extension', 'curl_init() is unavailable in this PHP configuration');
    adminApiResult('PASS', 'cleanup', 'dependency validation stopped before database access or HTTP requests');
    exit(1);
}

$passed = 0;
$skipped = 0;
$failed = false;
$cleanupPassed = false;
$pdo = null;
$runStartedAt = null;
$testId = null;
$marker = null;
$accounts = [];
$testUserId = null;
$originalRoleId = null;
$adminRoleId = null;
$roleChangeMayHaveOccurred = false;
$createdAuditDetails = [];

try {
    $pdo = ConnectionFactory::fromEnvironment();
    $runStartedAt = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    if (!is_string($runStartedAt) || $runStartedAt === '') {
        throw new RuntimeException('Could not establish the cleanup time boundary.');
    }

    $roleStatement = $pdo->prepare('SELECT id FROM roles WHERE name = :name');
    $roleStatement->execute(['name' => 'user']);
    $originalRoleId = $roleStatement->fetchColumn();
    $roleStatement->execute(['name' => 'admin']);
    $adminRoleId = $roleStatement->fetchColumn();
    if ($originalRoleId === false || $adminRoleId === false) {
        throw new RuntimeException('Required seeded roles are unavailable.');
    }
    $originalRoleId = (int) $originalRoleId;
    $adminRoleId = (int) $adminRoleId;

    $collisionFree = false;
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $testId = bin2hex(random_bytes(16));
        $marker = '[SprintLedgerAdminApiTest:' . $testId . ']';
        $accounts = [
            'task_user' => [
                'email' => 'admin-api-tasks-' . $testId . '@example.test',
                'name' => $marker . ' task contributor',
                'password' => bin2hex(random_bytes(24)),
                'attempted' => false,
                'may_exist' => false,
                'created_id' => null,
                'session' => null,
            ],
            'zero_task_user' => [
                'email' => 'admin-api-empty-' . $testId . '@example.test',
                'name' => $marker . ' zero-task user',
                'password' => bin2hex(random_bytes(24)),
                'attempted' => false,
                'may_exist' => false,
                'created_id' => null,
                'session' => null,
            ],
        ];

        $collision = $pdo->prepare('SELECT email FROM users WHERE email IN (?, ?)');
        $collision->execute([$accounts['task_user']['email'], $accounts['zero_task_user']['email']]);
        if ($collision->fetchColumn() === false) {
            $collisionFree = true;
            break;
        }
    }
    if (!$collisionFree) {
        throw new RuntimeException('Could not reserve collision-free test accounts.');
    }
    adminApiCheck('candidate account collision check', true, 'all candidate emails were absent before HTTP requests');

    $userPaths = [
        '/api/admin/users' => 'admin users',
        '/api/admin/audit-logs' => 'admin audit logs',
    ];
    foreach ($userPaths as $path => $label) {
        adminApiStatus($label . ' rejects missing authorization', adminApiRequest($baseUrl, 'GET', $path), 401);
        adminApiStatus($label . ' rejects invalid bearer token', adminApiRequest($baseUrl, 'GET', $path, null, 'not.a.valid.jwt'), 401);
    }

    foreach (array_keys($accounts) as $accountKey) {
        $accounts[$accountKey]['attempted'] = true;
        $accounts[$accountKey]['may_exist'] = true;
        $registration = adminApiRequest($baseUrl, 'POST', '/api/auth/register', [
            'name' => $accounts[$accountKey]['name'],
            'email' => $accounts[$accountKey]['email'],
            'password' => $accounts[$accountKey]['password'],
        ]);
        $accounts[$accountKey]['may_exist'] = $registration[0] === 201 || $registration[0] >= 500;
        if (!adminApiStatus('register temporary ' . str_replace('_', ' ', $accountKey), $registration, 201)) {
            continue;
        }

        $session = $registration[1];
        $user = $session['user'] ?? null;
        $token = $session['accessToken'] ?? null;
        if (!is_array($user) || !is_numeric($user['id'] ?? null) || !is_string($token) || $token === '') {
            adminApiCheck('registration response provides test identity and access token', false);
            continue;
        }
        $accounts[$accountKey]['created_id'] = (int) $user['id'];
        $accounts[$accountKey]['session'] = $session;
        adminApiCheck(
            'public registration remains contributor-only',
            ($user['role'] ?? null) === 'user'
        );
    }

    $testUserSession = $accounts['task_user']['session'];
    $zeroTaskSession = $accounts['zero_task_user']['session'];
    if (!is_array($testUserSession) || !is_array($zeroTaskSession)) {
        throw new RuntimeException('Could not establish both test contributor sessions.');
    }
    $testUserId = (int) $testUserSession['user']['id'];
    $zeroTaskUserId = (int) $zeroTaskSession['user']['id'];
    $accessToken = (string) $testUserSession['accessToken'];

    foreach ($userPaths as $path => $label) {
        adminApiStatus($label . ' rejects authenticated contributor', adminApiRequest($baseUrl, 'GET', $path, null, $accessToken), 403);
    }

    $taskFixtures = [
        ['label' => 'todo', 'status' => 'todo'],
        ['label' => 'in progress', 'status' => 'in-progress'],
        ['label' => 'done', 'status' => 'done'],
    ];
    foreach ($taskFixtures as $fixture) {
        $taskResponse = adminApiRequest($baseUrl, 'POST', '/api/tasks', [
            'title' => $marker . ' task ' . $fixture['label'],
            'description' => 'Temporary fixture for admin API aggregation coverage.',
            'status' => $fixture['status'],
            'priority' => 'medium',
            'due_date' => null,
        ], $accessToken);
        adminApiStatus('create temporary ' . $fixture['label'] . ' task', $taskResponse, 201);
    }

    $actorId = $testUserId;
    $auditFixtureStatement = $pdo->prepare(
        "INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, details, created_at)
         VALUES (:actor_id, 'ADMIN_API_TEST', 'test', :target_id, :details,
                 DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 1 DAY))"
    );
    foreach ([
        ['label' => 'nullable target', 'target_id' => null],
        ['label' => 'target one', 'target_id' => 1],
        ['label' => 'target two', 'target_id' => 2],
    ] as $fixture) {
        $details = $marker . ' audit fixture ' . $fixture['label'];
        $createdAuditDetails[] = $details;
        $auditFixtureStatement->execute([
            'actor_id' => $actorId,
            'target_id' => $fixture['target_id'],
            'details' => $details,
        ]);
    }

    $roleChangeSupported = true;
    $promotedUsersResponse = null;
    $promotedLogsResponse = null;
    try {
        // This fixture-only role change is committed so the separate HTTP server
        // sees it. The JWT remains unchanged and still carries role=user.
        $roleChangeMayHaveOccurred = true;
        $promote = $pdo->prepare('UPDATE users SET role_id = :admin_role WHERE id = :user_id AND role_id = :user_role');
        $promote->execute(['admin_role' => $adminRoleId, 'user_id' => $testUserId, 'user_role' => $originalRoleId]);
        if ($promote->rowCount() !== 1) {
            throw new RuntimeException('The isolated contributor role could not be changed for authorization coverage.');
        }

        $liveRole = $pdo->prepare('SELECT r.name FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE u.id = :id');
        $liveRole->execute(['id' => $testUserId]);
        if ($liveRole->fetchColumn() !== 'admin') {
            throw new RuntimeException('The test contributor role change was not visible in the isolated database.');
        }

        $promotedUsersResponse = adminApiRequest($baseUrl, 'GET', '/api/admin/users', null, $accessToken);
        $promotedLogsResponse = adminApiRequest($baseUrl, 'GET', '/api/admin/audit-logs', null, $accessToken);
    } catch (PDOException $exception) {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        if ($driverCode === 1142) {
            $roleChangeSupported = false;
            $roleChangeMayHaveOccurred = false;
            adminApiSkip('stale-role authorization checks', 'sprintledger_test account lacks permission to update the temporary test user role');
        } else {
            throw $exception;
        }
    } finally {
        if ($roleChangeMayHaveOccurred) {
            $restore = $pdo->prepare('UPDATE users SET role_id = :user_role WHERE id = :user_id AND email = :email AND name = :name');
            $restore->execute([
                'user_role' => $originalRoleId,
                'user_id' => $testUserId,
                'email' => $accounts['task_user']['email'],
                'name' => $accounts['task_user']['name'],
            ]);
            $verifyRestore = $pdo->prepare('SELECT role_id FROM users WHERE id = :id AND email = :email AND name = :name');
            $verifyRestore->execute([
                'id' => $testUserId,
                'email' => $accounts['task_user']['email'],
                'name' => $accounts['task_user']['name'],
            ]);
            if ((int) $verifyRestore->fetchColumn() !== $originalRoleId) {
                throw new RuntimeException('The temporary test role could not be restored.');
            }
            $roleChangeMayHaveOccurred = false;
        }
    }

    if ($roleChangeSupported) {
        adminApiStatus('same contributor token receives admin users after live DB role promotion', $promotedUsersResponse ?? [], 200);
        adminApiStatus('same contributor token receives audit logs after live DB role promotion', $promotedLogsResponse ?? [], 200);
        adminApiCheck('test JWT retains contributor role claim during live admin access', adminApiJwtRoleClaim($accessToken) === 'user');

        foreach ($userPaths as $path => $label) {
            adminApiStatus($label . ' denies the same token after role is restored', adminApiRequest($baseUrl, 'GET', $path, null, $accessToken), 403);
        }
    }

    // A database-backed contributor-to-admin-to-contributor transition proves
    // both endpoint 200 and 403 behavior without creating an admin publicly.
    if ($roleChangeSupported && is_array($promotedUsersResponse) && $promotedUsersResponse[0] === 200) {
        $users = $promotedUsersResponse[1]['users'] ?? null;
        $expectedUserKeys = ['created_at', 'done_count', 'email', 'id', 'in_progress_count', 'name', 'role', 'todo_count', 'total_tasks'];
        if (is_array($users)) {
            $taskUserRow = null;
            $zeroTaskRow = null;
            $allRowsSafe = true;
            $userIds = [];
            foreach ($users as $row) {
                if (!is_array($row) || !adminApiHasOnlyKeys($row, $expectedUserKeys)) {
                    $allRowsSafe = false;
                    continue;
                }
                $rowHasExpectedTypes = is_int($row['id'])
                    && is_string($row['name'])
                    && is_string($row['email'])
                    && in_array($row['role'], ['admin', 'user'], true)
                    && is_string($row['created_at'])
                    && is_int($row['total_tasks'])
                    && is_int($row['todo_count'])
                    && is_int($row['in_progress_count'])
                    && is_int($row['done_count']);
                $allRowsSafe = $allRowsSafe && $rowHasExpectedTypes;
                $userIds[] = $row['id'];
                if ((int) ($row['id'] ?? 0) === $testUserId) {
                    $taskUserRow = $row;
                }
                if ((int) ($row['id'] ?? 0) === $zeroTaskUserId) {
                    $zeroTaskRow = $row;
                }
            }
            adminApiCheck('admin users response contains users array and only safe contract fields', $allRowsSafe);
            adminApiCheck('admin users response contains no duplicate user rows', count($userIds) === count(array_unique($userIds)));
            adminApiCheck('admin users includes the temporary contributor', is_array($taskUserRow));
            adminApiCheck('temporary user response reflects the current database admin role', is_array($taskUserRow)
                && $taskUserRow['role'] === 'admin');
            adminApiCheck('admin users task aggregation is correct', is_array($taskUserRow)
                && (int) $taskUserRow['total_tasks'] === 3
                && (int) $taskUserRow['todo_count'] === 1
                && (int) $taskUserRow['in_progress_count'] === 1
                && (int) $taskUserRow['done_count'] === 1);
            adminApiCheck('admin users includes an account with zero tasks', is_array($zeroTaskRow)
                && (int) $zeroTaskRow['total_tasks'] === 0
                && (int) $zeroTaskRow['todo_count'] === 0
                && (int) $zeroTaskRow['in_progress_count'] === 0
                && (int) $zeroTaskRow['done_count'] === 0);
        } else {
            adminApiCheck('admin users response contains users array', false);
        }
    }

    if ($roleChangeSupported && is_array($promotedLogsResponse) && $promotedLogsResponse[0] === 200) {
        $logs = $promotedLogsResponse[1]['logs'] ?? null;
        $expectedLogKeys = ['action', 'actor_email', 'actor_name', 'created_at', 'details', 'id', 'target_id', 'target_type'];
        $wellFormed = is_array($logs) && count($logs) <= 100;
        if (is_array($logs)) {
            foreach ($logs as $log) {
                if (!is_array($log) || !adminApiHasOnlyKeys($log, $expectedLogKeys)) {
                    $wellFormed = false;
                    break;
                }
                if (!is_int($log['id'])
                    || !is_string($log['action'])
                    || !is_string($log['target_type'])
                    || (!is_null($log['target_id']) && !is_int($log['target_id']))
                    || !is_string($log['details'])
                    || !is_string($log['created_at'])
                    || !is_string($log['actor_name'])
                    || !is_string($log['actor_email'])
                ) {
                    $wellFormed = false;
                    break;
                }
            }
        }
        adminApiCheck('audit logs response contains at most 100 safe contract records', $wellFormed);

        if (is_array($logs)) {
            $ordered = true;
            for ($index = 1, $count = count($logs); $index < $count; $index++) {
                $previous = $logs[$index - 1];
                $current = $logs[$index];
                $previousDate = (string) ($previous['created_at'] ?? '');
                $currentDate = (string) ($current['created_at'] ?? '');
                $previousId = (int) ($previous['id'] ?? 0);
                $currentId = (int) ($current['id'] ?? 0);
                if ($previousDate < $currentDate || ($previousDate === $currentDate && $previousId < $currentId)) {
                    $ordered = false;
                    break;
                }
            }
            adminApiCheck('audit logs are newest-first with descending ID tie-break', $ordered);

            $returnedFixtureDetails = array_column($logs, 'details');
            $fixturePositions = [];
            foreach ($createdAuditDetails as $details) {
                $position = array_search($details, $returnedFixtureDetails, true);
                if ($position !== false) {
                    $fixturePositions[] = $position;
                }
            }
            adminApiCheck('all test audit fixtures are present in the bounded result', count($fixturePositions) === count($createdAuditDetails));

            $nullableTargetFound = false;
            foreach ($logs as $log) {
                if (($log['details'] ?? null) === $createdAuditDetails[0]) {
                    $nullableTargetFound = array_key_exists('target_id', $log) && $log['target_id'] === null;
                    break;
                }
            }
            adminApiCheck('nullable audit target_id is preserved as JSON null', $nullableTargetFound);
        }

        // The schema requires a non-null actor_user_id with an enforced foreign
        // key. Creating an orphan actor row would require disabling that safety.
        adminApiSkip('audit actor fallback', 'audit_logs.actor_user_id is NOT NULL and foreign-key constrained; an unavailable actor cannot be created safely');
    }

    if (!$roleChangeSupported) {
        adminApiSkip('admin endpoint response contracts', 'live-role authorization could not be safely exercised with the configured test database permissions');
    }
} catch (Throwable $exception) {
    $failed = true;
    adminApiSafeException('admin API integration stopped', $exception);
} finally {
    if ($pdo instanceof PDO && $roleChangeMayHaveOccurred && is_int($testUserId) && is_int($originalRoleId)) {
        try {
            $restore = $pdo->prepare('UPDATE users SET role_id = :user_role WHERE id = :user_id AND email = :email AND name = :name');
            $restore->execute([
                'user_role' => $originalRoleId,
                'user_id' => $testUserId,
                'email' => $accounts['task_user']['email'],
                'name' => $accounts['task_user']['name'],
            ]);
            $verifyRestore = $pdo->prepare('SELECT role_id FROM users WHERE id = :id AND email = :email AND name = :name');
            $verifyRestore->execute([
                'id' => $testUserId,
                'email' => $accounts['task_user']['email'],
                'name' => $accounts['task_user']['name'],
            ]);
            if ((int) $verifyRestore->fetchColumn() !== $originalRoleId) {
                throw new RuntimeException('The temporary role was not restored.');
            }
            $roleChangeMayHaveOccurred = false;
            adminApiResult('PASS', 'role restoration', 'temporary test contributor role restored');
        } catch (Throwable $restoreException) {
            $failed = true;
            adminApiSafeException('role restoration failed', $restoreException);
        }
    }

    if (!$pdo instanceof PDO || !is_string($runStartedAt) || $accounts === []) {
        $cleanupPassed = true;
        adminApiResult('PASS', 'cleanup', 'no test account creation request was sent');
    } else {
        try {
            $cleanupFailed = false;
            $ownedUsers = [];
            $findOwned = $pdo->prepare(
                'SELECT id, email, name FROM users
                 WHERE email = :email AND name = :name AND created_at >= :started_at'
            );

            foreach ($accounts as $account) {
                if (!$account['attempted']) {
                    continue;
                }
                $findOwned->execute([
                    'email' => $account['email'],
                    'name' => $account['name'],
                    'started_at' => $runStartedAt,
                ]);
                $row = $findOwned->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    if ($account['may_exist']) {
                        $cleanupFailed = true;
                        adminApiResult('FAIL', 'account cleanup ownership verification', 'an attempted account may exist but no exact test-owned row was found');
                    }
                    continue;
                }
                if ($account['created_id'] !== null && (int) $row['id'] !== $account['created_id']) {
                    $cleanupFailed = true;
                    adminApiResult('FAIL', 'account cleanup ownership verification', 'database user ID did not match the registration response');
                    continue;
                }
                $ownedUsers[] = $row;
            }

            foreach ($ownedUsers as $ownedUser) {
                $ownedId = (int) $ownedUser['id'];
                $deleteAudit = $pdo->prepare(
                    'DELETE FROM audit_logs
                     WHERE actor_user_id = :actor_id AND details LIKE :details_prefix AND created_at >= :started_at'
                );
                $deleteAudit->execute([
                    'actor_id' => $ownedId,
                    'details_prefix' => $marker . ' audit fixture %',
                    'started_at' => $runStartedAt,
                ]);

                $deleteTasks = $pdo->prepare(
                    'DELETE FROM tasks
                     WHERE user_id = :user_id AND title LIKE :title_prefix AND created_at >= :started_at'
                );
                $deleteTasks->execute([
                    'user_id' => $ownedId,
                    'title_prefix' => $marker . ' task %',
                    'started_at' => $runStartedAt,
                ]);
            }
            adminApiResult('PASS', 'task and explicit audit fixture cleanup', 'deleted only marker-matched fixtures owned by the exact test accounts');

            $deleteUser = $pdo->prepare(
                'DELETE FROM users
                 WHERE id = :id AND email = :email AND name = :name AND created_at >= :started_at'
            );
            foreach ($ownedUsers as $ownedUser) {
                $deleteUser->execute([
                    'id' => $ownedUser['id'],
                    'email' => $ownedUser['email'],
                    'name' => $ownedUser['name'],
                    'started_at' => $runStartedAt,
                ]);
                if ($deleteUser->rowCount() !== 1) {
                    $cleanupFailed = true;
                }
            }

            $verifyNoOwnedUsers = $pdo->prepare(
                'SELECT COUNT(*) FROM users WHERE email = :email AND name = :name AND created_at >= :started_at'
            );
            foreach ($accounts as $account) {
                $verifyNoOwnedUsers->execute([
                    'email' => $account['email'],
                    'name' => $account['name'],
                    'started_at' => $runStartedAt,
                ]);
                if ((int) $verifyNoOwnedUsers->fetchColumn() !== 0) {
                    $cleanupFailed = true;
                }
            }

            $cleanupPassed = !$cleanupFailed;
            adminApiResult(
                $cleanupPassed ? 'PASS' : 'FAIL',
                'account and related-record cleanup',
                $cleanupPassed
                    ? count($ownedUsers) . ' exact test-owned account(s) removed; their refresh tokens and remaining actor audit rows cascade'
                    : 'one or more exact test-owned records could not be verified as removed'
            );
        } catch (Throwable $cleanupException) {
            $failed = true;
            $cleanupPassed = false;
            adminApiSafeException('cleanup failed; inspect isolated test data before retrying', $cleanupException);
        }
    }
}

$overallFailed = $failed || !$cleanupPassed;
adminApiResult($overallFailed ? 'FAIL' : 'PASS', 'test summary',
    $passed . ' passed, ' . $skipped . ' skipped, ' . ($overallFailed ? 'at least 1' : '0') . ' failed');
exit($overallFailed ? 1 : 0);
