<?php

declare(strict_types=1);

use SprintLedger\Database\ConnectionFactory;

require_once __DIR__ . '/../src/Database/ConnectionFactory.php';

function taskTestResult(string $state, string $name, string $detail = ''): void
{
    echo $state . ': ' . $name . ($detail === '' ? '' : ' — ' . $detail) . PHP_EOL;
}

function taskTestRequest(string $baseUrl, string $method, string $path, ?array $body = null, ?string $token = null): array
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

function taskTestCheck(string $name, bool $condition, string $failureDetail = 'response did not match the expected contract'): bool
{
    global $passed, $failed;
    if (!$condition) {
        $failed = true;
        taskTestResult('FAIL', $name, $failureDetail);
        return false;
    }
    $passed++;
    taskTestResult('PASS', $name);
    return true;
}

function taskTestStatus(string $name, array $response, int $expected): bool
{
    return taskTestCheck(
        $name,
        $response[0] === $expected,
        'expected HTTP ' . $expected . ', received HTTP ' . $response[0]
    );
}

function taskTestSkip(string $name, string $reason): void
{
    global $skipped;
    $skipped++;
    taskTestResult('SKIP', $name, $reason);
}

function taskTestSession(array $response): ?array
{
    $session = $response[1] ?? null;
    if (!is_array($session) || !isset($session['user']['id'], $session['user']['role'], $session['accessToken'])) {
        return null;
    }
    return $session;
}

function taskTestCreateAdminThroughCli(array $details): int
{
    $phpIni = php_ini_loaded_file();
    $command = $phpIni === false
        ? [PHP_BINARY, __DIR__ . '/../scripts/create-admin.php']
        : [PHP_BINARY, '-c', $phpIni, __DIR__ . '/../scripts/create-admin.php'];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the owner CLI provisioning command.');
    }
    fwrite($pipes[0], json_encode($details, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return proc_close($process);
}

$allowedBaseUrls = ['http://127.0.0.1:8092', 'http://localhost:8092'];
$baseUrl = getenv('TASK_TEST_BASE_URL') ?: 'http://127.0.0.1:8092';
if (!in_array($baseUrl, $allowedBaseUrls, true)) {
    taskTestResult('FAIL', 'local target URL validation', 'only the approved local host and port are allowed');
    taskTestResult('PASS', 'cleanup', 'stopped before database connection or HTTP requests');
    exit(1);
}
if (!extension_loaded('curl')) {
    taskTestResult('FAIL', 'PHP cURL extension', 'curl_init() is unavailable in this PHP configuration');
    taskTestResult('PASS', 'cleanup', 'stopped before database connection or HTTP requests');
    exit(1);
}
$testDatabaseName = getenv('DB_NAME') ?: '';
if (!str_ends_with(strtolower($testDatabaseName), '_test')) {
    taskTestResult('FAIL', 'isolated database guard', 'DB_NAME must be a disposable database ending in _test');
    taskTestResult('PASS', 'cleanup', 'database guard stopped before any database or HTTP request');
    exit(1);
}

$passed = 0;
$skipped = 0;
$failed = false;
$cleanupPassed = false;
$pdo = null;
$runStartedAt = null;
$accounts = [];
$trackedTaskIds = [];
$adminSession = null;

try {
    $pdo = ConnectionFactory::fromEnvironment();
    $runStartedAt = $pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
    if (!is_string($runStartedAt) || $runStartedAt === '') {
        throw new RuntimeException('Could not establish the cleanup time boundary.');
    }

    $testId = bin2hex(random_bytes(16));
    $marker = '[SprintLedgerTaskTest:' . $testId . ']';
    $accounts = [
        'owner_a' => ['email' => 'task-a-' . $testId . '@example.test', 'name' => $marker . ' owner A', 'password' => bin2hex(random_bytes(24)), 'attempted' => false, 'may_exist' => false, 'created_id' => null],
        'owner_b' => ['email' => 'task-b-' . $testId . '@example.test', 'name' => $marker . ' owner B', 'password' => bin2hex(random_bytes(24)), 'attempted' => false, 'may_exist' => false, 'created_id' => null],
        'admin' => ['email' => 'task-admin-' . $testId . '@example.test', 'name' => $marker . ' test admin', 'password' => bin2hex(random_bytes(24)), 'attempted' => false, 'may_exist' => false, 'created_id' => null],
    ];

    $collisionCheck = $pdo->prepare('SELECT email FROM users WHERE email IN (?, ?, ?)');
    $collisionCheck->execute(array_column($accounts, 'email'));
    if ($collisionCheck->fetchColumn() !== false) {
        throw new RuntimeException('A randomly generated candidate email already exists; no HTTP requests were sent.');
    }
    $passed++;
    taskTestResult('PASS', 'test account collision check', 'all candidate emails were absent before HTTP requests');

    $adminCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE r.name = 'admin'"
    )->fetchColumn();
    if ($adminCount === 0) {
        // This test is restricted to an isolated *_test database. Use the same
        // owner-only CLI path as production, never an HTTP admin setup route.
        $accounts['admin']['attempted'] = true;
        $accounts['admin']['may_exist'] = true;
        taskTestCheck('test admin provisioned through owner CLI', taskTestCreateAdminThroughCli([
            'name' => $accounts['admin']['name'],
            'email' => $accounts['admin']['email'],
            'password' => $accounts['admin']['password'],
        ]) === 0);
        $findAdmin = $pdo->prepare(
            "SELECT u.id FROM users u INNER JOIN roles r ON r.id = u.role_id
             WHERE u.email = :email AND u.name = :name AND r.name = 'admin' AND u.created_at >= :started_at"
        );
        $findAdmin->execute(['email' => $accounts['admin']['email'], 'name' => $accounts['admin']['name'], 'started_at' => $runStartedAt]);
        $adminId = $findAdmin->fetchColumn();
        $accounts['admin']['created_id'] = $adminId === false ? null : (int) $adminId;
        if ($adminId === false) {
            $accounts['admin']['may_exist'] = false;
        }
        $adminEmail = $accounts['admin']['email'];
        $adminPassword = $accounts['admin']['password'];
    } else {
        $adminEmail = getenv('TASK_TEST_ADMIN_EMAIL');
        $adminPassword = getenv('TASK_TEST_ADMIN_PASSWORD');
        if ($adminEmail === false || $adminEmail === '' || $adminPassword === false || $adminPassword === '') {
            taskTestSkip('admin authorization coverage', 'the isolated test database already has an admin; test credentials were not configured');
        }
    }

    if (isset($adminEmail, $adminPassword) && $adminEmail !== false && $adminEmail !== '' && $adminPassword !== false && $adminPassword !== '') {
        $adminLogin = taskTestRequest($baseUrl, 'POST', '/api/auth/login', ['email' => $adminEmail, 'password' => $adminPassword]);
        if (taskTestStatus('admin login for authorization coverage', $adminLogin, 200)) {
            $adminSession = taskTestSession($adminLogin);
            taskTestCheck('authenticated test account is an admin', ($adminSession['user']['role'] ?? null) === 'admin');
        }
    }

    foreach (['owner_a', 'owner_b'] as $accountKey) {
        $accounts[$accountKey]['attempted'] = true;
        $accounts[$accountKey]['may_exist'] = true;
        $registration = taskTestRequest($baseUrl, 'POST', '/api/auth/register', [
            'name' => $accounts[$accountKey]['name'],
            'email' => $accounts[$accountKey]['email'],
            'password' => $accounts[$accountKey]['password'],
        ]);
        if (taskTestStatus('register test ' . $accountKey, $registration, 201)) {
            $session = taskTestSession($registration);
            $accounts[$accountKey]['created_id'] = $session === null ? null : (int) $session['user']['id'];
            $accounts[$accountKey]['session'] = $session;
            taskTestCheck('registered ' . $accountKey . ' has user role', ($session['user']['role'] ?? null) === 'user');
        } elseif ($registration[0] > 0 && $registration[0] < 500) {
            $accounts[$accountKey]['may_exist'] = false;
        }
    }

    $sessionA = $accounts['owner_a']['session'] ?? null;
    $sessionB = $accounts['owner_b']['session'] ?? null;
    if ($sessionA === null || $sessionB === null) {
        throw new RuntimeException('Could not establish both isolated regular test accounts.');
    }
    $userA = (int) $sessionA['user']['id'];
    $userB = (int) $sessionB['user']['id'];
    $tokenA = (string) $sessionA['accessToken'];
    $tokenB = (string) $sessionB['accessToken'];

    taskTestStatus('unauthenticated task list is rejected', taskTestRequest($baseUrl, 'GET', '/api/tasks'), 401);
    taskTestStatus('unsupported task collection method is rejected', taskTestRequest($baseUrl, 'PUT', '/api/tasks', null, $tokenA), 405);
    taskTestStatus('invalid status filter is rejected', taskTestRequest($baseUrl, 'GET', '/api/tasks?status=unknown', null, $tokenA), 400);
    taskTestStatus('invalid overdue filter is rejected', taskTestRequest($baseUrl, 'GET', '/api/tasks?overdue=yes', null, $tokenA), 400);
    taskTestStatus('invalid pagination is rejected', taskTestRequest($baseUrl, 'GET', '/api/tasks?page=0', null, $tokenA), 400);

    $taskAResponse = taskTestRequest($baseUrl, 'POST', '/api/tasks', [
        'title' => 'Owner A task ' . $testId,
        'description' => 'Created by the task integration test.',
        'status' => 'todo',
        'priority' => 'high',
        'due_date' => '2030-04-15',
    ], $tokenA);
    if (taskTestStatus('create task for owner A', $taskAResponse, 201)) {
        $taskA = $taskAResponse[1]['task'] ?? [];
        $taskAId = (int) ($taskA['id'] ?? 0);
        if ($taskAId > 0) {
            $trackedTaskIds[] = $taskAId;
        }
        taskTestCheck('created task response matches React contract',
            isset($taskA['id'], $taskA['title'], $taskA['description'], $taskA['status'], $taskA['priority'],
                $taskA['due_date'], $taskA['user_id'], $taskA['created_at'], $taskA['updated_at'],
                $taskA['owner_name'], $taskA['owner_email'], $taskA['owner_role'])
            && ($taskA['user_id'] ?? null) === $userA
            && ($taskA['owner_role'] ?? null) === 'user');
    } else {
        $taskAId = 0;
    }

    $taskBResponse = taskTestRequest($baseUrl, 'POST', '/api/tasks', [
        'title' => 'Owner B task ' . $testId,
        'description' => 'Private task for the second test user.',
        'status' => 'in-progress',
        'priority' => 'medium',
        'due_date' => null,
    ], $tokenB);
    if (taskTestStatus('create task for owner B', $taskBResponse, 201)) {
        $taskBId = (int) ($taskBResponse[1]['task']['id'] ?? 0);
        if ($taskBId > 0) {
            $trackedTaskIds[] = $taskBId;
        }
    } else {
        $taskBId = 0;
    }

    // due_date is a date-only field; PHP and React both treat today's date as UTC.
    // Build unique overdue fixtures for boundary, null, status, ownership and page checks.
    $utcToday = (string) $pdo->query('SELECT UTC_DATE()')->fetchColumn();
    $pastDueDate = (new DateTimeImmutable($utcToday, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
    $fixturePrefix = 'Overdue filter fixture ' . $testId;
    $createOverdueFixture = static function (
        string $label,
        string $status,
        ?string $dueDate,
        int $ownerId,
        string $token
    ) use (&$trackedTaskIds, $baseUrl, $fixturePrefix): int {
        $response = taskTestRequest($baseUrl, 'POST', '/api/tasks', [
            'title' => $fixturePrefix . ' ' . $label,
            'description' => 'Created only for overdue filter integration coverage.',
            'status' => $status,
            'priority' => 'medium',
            'due_date' => $dueDate,
            'user_id' => $ownerId,
        ], $token);
        if (!taskTestStatus('create overdue fixture ' . $label, $response, 201)) {
            return 0;
        }
        $taskId = (int) ($response[1]['task']['id'] ?? 0);
        taskTestCheck('overdue fixture ' . $label . ' has an ID', $taskId > 0);
        if ($taskId > 0) {
            $trackedTaskIds[] = $taskId;
        }
        return $taskId;
    };

    $overdueA1 = $createOverdueFixture('owner A past due to do', 'todo', $pastDueDate, $userA, $tokenA);
    $overdueA2 = $createOverdueFixture('owner A past due in progress', 'in-progress', $pastDueDate, $userA, $tokenA);
    $dueTodayA = $createOverdueFixture('owner A due today', 'in-progress', $utcToday, $userA, $tokenA);
    $noDueDateA = $createOverdueFixture('owner A no due date', 'todo', null, $userA, $tokenA);
    $completedPastDueA = $createOverdueFixture('owner A completed past due', 'done', $pastDueDate, $userA, $tokenA);
    $overdueB1 = $createOverdueFixture('owner B past due', 'todo', $pastDueDate, $userB, $tokenB);

    if ($overdueA1 > 0 && $overdueA2 > 0 && $dueTodayA > 0 && $noDueDateA > 0 && $completedPastDueA > 0 && $overdueB1 > 0) {
        $fixtureSearch = rawurlencode($fixturePrefix);
        $ownerAOverduePage1 = taskTestRequest(
            $baseUrl,
            'GET',
            '/api/tasks?overdue=1&search=' . $fixtureSearch . '&ownerId=' . $userB . '&page=1&limit=1',
            null,
            $tokenA
        );
        if (taskTestStatus('contributor overdue page one is returned', $ownerAOverduePage1, 200)) {
            $page = $ownerAOverduePage1[1];
            $pageTask = $page['tasks'][0] ?? [];
            taskTestCheck('overdue includes past-due unfinished tasks and paginates',
                (int) ($page['pagination']['total'] ?? 0) === 2
                && (int) ($page['pagination']['totalPages'] ?? 0) === 2
                && (int) ($page['pagination']['page'] ?? 0) === 1
                && (int) ($page['summary']['overdue'] ?? 0) === 2
                && in_array((int) ($pageTask['id'] ?? 0), [$overdueA1, $overdueA2], true)
                && !in_array((int) ($pageTask['id'] ?? 0), [$dueTodayA, $noDueDateA, $completedPastDueA, $overdueB1], true)
                && (int) ($pageTask['user_id'] ?? 0) === $userA);
        }

        $ownerAOverduePage2 = taskTestRequest(
            $baseUrl,
            'GET',
            '/api/tasks?overdue=1&search=' . $fixtureSearch . '&ownerId=' . $userB . '&page=2&limit=1',
            null,
            $tokenA
        );
        if (taskTestStatus('contributor overdue page two is returned', $ownerAOverduePage2, 200)) {
            $pageTask = $ownerAOverduePage2[1]['tasks'][0] ?? [];
            taskTestCheck('overdue filtering excludes due-today, completed, and other-owner tasks',
                (int) ($ownerAOverduePage2[1]['pagination']['page'] ?? 0) === 2
                && in_array((int) ($pageTask['id'] ?? 0), [$overdueA1, $overdueA2], true)
                && !in_array((int) ($pageTask['id'] ?? 0), [$dueTodayA, $noDueDateA, $completedPastDueA, $overdueB1], true)
                && (int) ($pageTask['user_id'] ?? 0) === $userA);
        }
    } else {
        taskTestCheck('overdue fixture setup completed', false, 'one or more uniquely tracked fixture tasks could not be created');
    }

    taskTestStatus('invalid calendar date is rejected', taskTestRequest($baseUrl, 'POST', '/api/tasks', [
        'title' => 'Invalid date task', 'description' => '', 'due_date' => '2030-02-30',
    ], $tokenA), 400);
    taskTestStatus('short task title is rejected', taskTestRequest($baseUrl, 'POST', '/api/tasks', [
        'title' => 'x', 'description' => '',
    ], $tokenA), 400);

    if ($taskAId > 0 && $taskBId > 0) {
        $listA = taskTestRequest($baseUrl, 'GET', '/api/tasks?status=todo&priority=high&search=' . rawurlencode('Owner A task') . '&page=1&limit=1&ownerId=' . $userB, null, $tokenA);
        if (taskTestStatus('regular user task list is owner-scoped with filters', $listA, 200)) {
            $listedTasks = $listA[1]['tasks'] ?? [];
            taskTestCheck('regular user cannot widen list through ownerId', is_array($listedTasks)
                && count($listedTasks) === 1
                && (int) ($listedTasks[0]['user_id'] ?? 0) === $userA
                && (int) ($listA[1]['pagination']['limit'] ?? 0) === 1
                && isset($listA[1]['summary']['overdue']));
        }

        $updateA = taskTestRequest($baseUrl, 'PATCH', '/api/tasks/' . $taskAId, [
            'title' => 'Owner A task updated ' . $testId,
            'description' => 'Updated through the PATCH contract.',
            'status' => 'done',
            'priority' => 'urgent',
            'due_date' => null,
        ], $tokenA);
        if (taskTestStatus('owner updates own task', $updateA, 200)) {
            taskTestCheck('PATCH returns updated task contract', ($updateA[1]['task']['status'] ?? null) === 'done'
                && ($updateA[1]['task']['priority'] ?? null) === 'urgent'
                && array_key_exists('due_date', $updateA[1]['task'])
                && $updateA[1]['task']['due_date'] === null
                && ($updateA[1]['task']['description'] ?? null) === 'Updated through the PATCH contract.');
        }
        taskTestStatus('empty PATCH body is rejected', taskTestRequest($baseUrl, 'PATCH', '/api/tasks/' . $taskAId, [], $tokenA), 400);
        taskTestStatus('user cannot create task for another owner', taskTestRequest($baseUrl, 'POST', '/api/tasks', [
            'title' => 'Forbidden assignment', 'description' => '', 'user_id' => $userB,
        ], $tokenA), 403);
        taskTestStatus('user cannot reassign own task to another owner', taskTestRequest($baseUrl, 'PATCH', '/api/tasks/' . $taskAId, [
            'user_id' => $userB,
        ], $tokenA), 403);
        taskTestStatus('user cannot update another user task', taskTestRequest($baseUrl, 'PATCH', '/api/tasks/' . $taskBId, [
            'title' => 'Cross-owner update attempt',
        ], $tokenA), 403);
        taskTestStatus('user cannot delete another user task', taskTestRequest($baseUrl, 'DELETE', '/api/tasks/' . $taskBId, null, $tokenA), 403);
        taskTestStatus('missing task returns 404', taskTestRequest($baseUrl, 'PATCH', '/api/tasks/' . PHP_INT_MAX, [
            'status' => 'done',
        ], $tokenA), 404);

        $deleteA = taskTestRequest($baseUrl, 'DELETE', '/api/tasks/' . $taskAId, null, $tokenA);
        if (taskTestStatus('owner deletes own task', $deleteA, 200)) {
            taskTestCheck('delete response matches React contract', ($deleteA[1]['deleted'] ?? null) === true
                && (int) ($deleteA[1]['id'] ?? 0) === $taskAId);
        }
        taskTestStatus('deleted task subsequently returns 404', taskTestRequest($baseUrl, 'DELETE', '/api/tasks/' . $taskAId, null, $tokenA), 404);
    }

    $seed = taskTestRequest($baseUrl, 'POST', '/api/tasks/seed', null, $tokenA);
    if (taskTestStatus('seed compatibility endpoint', $seed, 201)) {
        taskTestCheck('seed response matches React contract', (int) ($seed[1]['inserted'] ?? 0) === 6);
    }

    if ($adminSession !== null && $taskBId > 0) {
        $adminToken = (string) $adminSession['accessToken'];
        if ($overdueA1 > 0 && $overdueA2 > 0 && $overdueB1 > 0) {
            $fixtureSearch = rawurlencode($fixturePrefix);
            $adminOverduePage1 = taskTestRequest(
                $baseUrl,
                'GET',
                '/api/tasks?overdue=1&search=' . $fixtureSearch . '&page=1&limit=2',
                null,
                $adminToken
            );
            $adminOverduePage2 = taskTestRequest(
                $baseUrl,
                'GET',
                '/api/tasks?overdue=1&search=' . $fixtureSearch . '&page=2&limit=2',
                null,
                $adminToken
            );
            if (taskTestStatus('admin overdue page one is returned', $adminOverduePage1, 200)
                && taskTestStatus('admin overdue page two is returned', $adminOverduePage2, 200)) {
                $adminPageOne = $adminOverduePage1[1];
                $adminPageTwo = $adminOverduePage2[1];
                $adminOverdueIds = array_map(
                    static fn (array $task): int => (int) ($task['id'] ?? 0),
                    array_merge($adminPageOne['tasks'] ?? [], $adminPageTwo['tasks'] ?? [])
                );
                sort($adminOverdueIds);
                $expectedOverdueIds = [$overdueA1, $overdueA2, $overdueB1];
                sort($expectedOverdueIds);
                taskTestCheck('admin sees all owners’ overdue tasks across pages',
                    $adminOverdueIds === $expectedOverdueIds
                    && (int) ($adminPageOne['pagination']['total'] ?? 0) === 3
                    && (int) ($adminPageOne['pagination']['totalPages'] ?? 0) === 2
                    && (int) ($adminPageTwo['pagination']['page'] ?? 0) === 2);
            }
        } else {
            taskTestCheck('admin overdue authorization coverage', false, 'overdue fixtures were not all created');
        }

        $adminAllTasks = taskTestRequest($baseUrl, 'GET', '/api/tasks?limit=50', null, $adminToken);
        if (taskTestStatus('admin can list tasks across owners', $adminAllTasks, 200)) {
            $adminAllOwners = array_map(static fn (array $task): int => (int) ($task['user_id'] ?? 0), $adminAllTasks[1]['tasks'] ?? []);
            taskTestCheck('admin-wide list includes test tasks from both owners', in_array($userA, $adminAllOwners, true)
                && in_array($userB, $adminAllOwners, true));
        }
        $adminList = taskTestRequest($baseUrl, 'GET', '/api/tasks?ownerId=' . $userB, null, $adminToken);
        if (taskTestStatus('admin can list another user tasks', $adminList, 200)) {
            $adminTasks = $adminList[1]['tasks'] ?? [];
            taskTestCheck('admin owner filter returns the requested owner', is_array($adminTasks)
                && count($adminTasks) >= 1
                && (int) ($adminTasks[0]['user_id'] ?? 0) === $userB);
        }

        $assigned = taskTestRequest($baseUrl, 'POST', '/api/tasks', [
            'title' => 'Admin assigned task ' . $testId,
            'description' => 'Created by the test admin for owner B.',
            'status' => 'todo', 'priority' => 'low', 'due_date' => null, 'user_id' => $userB,
        ], $adminToken);
        if (taskTestStatus('admin can assign task to another user', $assigned, 201)) {
            $assignedId = (int) ($assigned[1]['task']['id'] ?? 0);
            if ($assignedId > 0) {
                $trackedTaskIds[] = $assignedId;
            }
            taskTestCheck('admin assignment returns selected owner', (int) ($assigned[1]['task']['user_id'] ?? 0) === $userB);
        } else {
            $assignedId = 0;
        }

        $adminUpdate = taskTestRequest($baseUrl, 'PATCH', '/api/tasks/' . $taskBId, ['status' => 'done'], $adminToken);
        taskTestStatus('admin can update another user task', $adminUpdate, 200);
        $adminDelete = taskTestRequest($baseUrl, 'DELETE', '/api/tasks/' . $taskBId, null, $adminToken);
        taskTestStatus('admin can delete another user task', $adminDelete, 200);
        if ($assignedId > 0) {
            taskTestStatus('admin can delete an assigned task', taskTestRequest($baseUrl, 'DELETE', '/api/tasks/' . $assignedId, null, $adminToken), 200);
        }

        $auditCheck = $pdo->prepare(
            "SELECT COUNT(*) FROM audit_logs WHERE actor_user_id = :actor_id AND target_type = 'task'
             AND target_id = :target_id AND action = :action AND created_at >= :started_at"
        );
        $auditCheck->execute(['actor_id' => (int) $adminSession['user']['id'], 'target_id' => $taskBId,
            'action' => 'ADMIN_UPDATE_TASK', 'started_at' => $runStartedAt]);
        taskTestCheck('admin task update writes audit event', (int) $auditCheck->fetchColumn() > 0);
        $auditCheck->execute(['actor_id' => (int) $adminSession['user']['id'], 'target_id' => $taskBId,
            'action' => 'ADMIN_DELETE_TASK', 'started_at' => $runStartedAt]);
        taskTestCheck('admin task deletion writes audit event', (int) $auditCheck->fetchColumn() > 0);
        if ($assignedId > 0) {
            $auditCheck->execute(['actor_id' => (int) $adminSession['user']['id'], 'target_id' => $assignedId,
                'action' => 'ASSIGN_TASK', 'started_at' => $runStartedAt]);
            taskTestCheck('admin assignment writes audit event', (int) $auditCheck->fetchColumn() > 0);
        }
    } elseif ($skipped === 0 || $adminSession === null) {
        taskTestSkip('admin task ownership and audit coverage', 'no authenticated admin test session is available');
    }
} catch (Throwable $exception) {
    $failed = true;
    // Do not print exception messages; they can contain paths or request data.
    taskTestResult('FAIL', 'integration run stopped', get_class($exception));
} finally {
    if ($pdo === null || $runStartedAt === null || $accounts === []) {
        $cleanupPassed = true;
        taskTestResult('PASS', 'cleanup', 'no test accounts were sent to the API');
    } else {
        try {
            $cleanupHadProblem = false;
            $accountRows = [];
            $findAccount = $pdo->prepare(
                'SELECT id, email, name FROM users
                 WHERE email = :email AND name = :name AND created_at >= :started_at'
            );
            foreach ($accounts as $key => $account) {
                if (!$account['attempted']) {
                    continue;
                }
                $findAccount->execute([
                    'email' => $account['email'], 'name' => $account['name'], 'started_at' => $runStartedAt,
                ]);
                $row = $findAccount->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    if ($account['may_exist']) {
                        $failed = true;
                        $cleanupHadProblem = true;
                        taskTestResult('FAIL', 'cleanup ownership verification', 'an attempted account creation may have succeeded but no exact test-owned row was found');
                    }
                    continue;
                }
                if ($account['created_id'] !== null && (int) $row['id'] !== $account['created_id']) {
                    $failed = true;
                    $cleanupHadProblem = true;
                    taskTestResult('FAIL', 'cleanup ownership verification', 'the returned user ID did not match the exact marker and email');
                    continue;
                }
                $accountRows[] = $row;
            }

            $ownedUserIds = array_map(static fn (array $row): int => (int) $row['id'], $accountRows);
            $ownedTaskIds = array_values(array_unique(array_filter($trackedTaskIds, static fn (int $id): bool => $id > 0)));
            if ($ownedUserIds !== []) {
                $marks = implode(',', array_fill(0, count($ownedUserIds), '?'));
                $findTasks = $pdo->prepare('SELECT id FROM tasks WHERE user_id IN (' . $marks . ')');
                $findTasks->execute($ownedUserIds);
                foreach ($findTasks->fetchAll(PDO::FETCH_COLUMN) as $taskId) {
                    $ownedTaskIds[] = (int) $taskId;
                }
                $ownedTaskIds = array_values(array_unique($ownedTaskIds));
            }

            // Existing admins may be actors in these audit rows. Remove only
            // recent task audit rows whose target IDs belong to this run's
            // isolated test accounts and test-created tasks.
            if ($ownedTaskIds !== []) {
                $marks = implode(',', array_fill(0, count($ownedTaskIds), '?'));
                $deleteAudit = $pdo->prepare(
                    "DELETE FROM audit_logs WHERE target_type = 'task' AND target_id IN ({$marks}) AND created_at >= ?"
                );
                $deleteAudit->execute([...$ownedTaskIds, $runStartedAt]);
            }

            $deleteAccount = $pdo->prepare(
                'DELETE FROM users WHERE id = :id AND email = :email AND name = :name AND created_at >= :started_at'
            );
            $removed = 0;
            foreach ($accountRows as $row) {
                $deleteAccount->execute([
                    'id' => $row['id'], 'email' => $row['email'], 'name' => $row['name'], 'started_at' => $runStartedAt,
                ]);
                if ($deleteAccount->rowCount() !== 1) {
                    $failed = true;
                    $cleanupHadProblem = true;
                    taskTestResult('FAIL', 'cleanup delete verification', 'an exact test-owned account was not deleted once');
                } else {
                    $removed++;
                }
            }

            $cleanupPassed = !$cleanupHadProblem;
            if ($cleanupPassed) {
                taskTestResult('PASS', 'cleanup', $removed . ' exact test-owned account(s) removed; task rows and related user tokens/audit actor rows cascade');
            } else {
                taskTestResult('FAIL', 'cleanup', 'one or more test-owned accounts could not be verified or removed');
            }
        } catch (Throwable $cleanupException) {
            $cleanupPassed = false;
            $failed = true;
            taskTestResult('FAIL', 'cleanup', 'cleanup operation failed (' . get_class($cleanupException) . ')');
        }
    }
}

$overallFailed = $failed || !$cleanupPassed;
taskTestResult($overallFailed ? 'FAIL' : 'PASS', 'test summary',
    $passed . ' passed, ' . $skipped . ' skipped, ' . ($overallFailed ? 'at least 1' : '0') . ' failed');
exit($overallFailed ? 1 : 0);
