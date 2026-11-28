<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/config.php';
require dirname(__DIR__, 2) . '/app/lead.php';
require dirname(__DIR__, 2) . '/app/bitrix.php';
require dirname(__DIR__, 2) . '/app/priority.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function returnToAdmin(): void
{
    header('Location: /admin/', true, 303);
    exit;
}

try {
    $password = Test\setting('ADMIN_PASSWORD');
    $service = Test\setting('DB_HOST', '127.0.0.1') . '/' . Test\setting('DB_NAME', 'test');
} catch (Throwable) {
    $password = '';
    $service = 'unavailable';
}

session_name('test_admin_' . substr(hash('sha256', $service), 0, 10));
session_start([
    'use_strict_mode' => 1,
    'use_only_cookies' => 1,
    'cookie_path' => '/admin/',
    'cookie_httponly' => true,
    'cookie_secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'cookie_samesite' => 'Strict',
]);

$available = strlen($password) >= 12;
$credential = hash('sha256', $password);
$authenticated = $available && hash_equals($credential, $_SESSION['admin_auth'] ?? '');
$csrf = $_SESSION['admin_csrf'] ??= bin2hex(random_bytes(32));
$error = null;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($method, ['GET', 'POST', 'HEAD'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}

if (!$available) {
    http_response_code(503);
} elseif ($method === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
        http_response_code(403);
        exit('Сессия устарела. Откройте страницу заново.');
    }

    $action = $_POST['action'] ?? '';
    if ($action === 'login' && !$authenticated) {
        $entered = $_POST['password'] ?? '';
        if (is_string($entered) && strlen($entered) <= 1024 && hash_equals($credential, hash('sha256', $entered))) {
            session_regenerate_id(true);
            $_SESSION['admin_auth'] = $credential;
            $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
            returnToAdmin();
        }
        http_response_code(401);
        $error = 'Неверный пароль.';
    } elseif (!$authenticated) {
        http_response_code(403);
        exit('Войдите, чтобы выполнить действие.');
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        returnToAdmin();
    } elseif ($action === 'retry') {
        $submissionId = $_POST['submission_id'] ?? '';
        if (!is_string($submissionId) || !Test\isSubmissionId($submissionId)) {
            http_response_code(400);
            exit('Некорректный ключ заявки.');
        }

        try {
            $result = Test\deliverLead(Test\database(), $submissionId, true);
            $_SESSION['admin_notice'] = match ($result) {
                'sent' => 'Заявка доставлена. ID лида указан в списке.',
                'waiting' => 'Предыдущая отправка ещё не подтверждена. Повторите после минуты с момента попытки.',
                'busy' => 'Заявка уже обрабатывается. Обновите список чуть позже.',
                'missing' => 'Заявка не найдена.',
                default => 'Отправка не прошла. Причина указана в списке.',
            };
        } catch (Throwable $failure) {
            error_log('Admin retry failed (' . get_class($failure) . ').');
            $_SESSION['admin_notice'] = 'Не удалось завершить попытку отправки.';
        }
        returnToAdmin();
    } else {
        http_response_code(400);
        exit('Неизвестное действие.');
    }
}

$rows = [];
$page = 1;
$pageCount = 1;
$notice = null;
$labels = ['saved' => 'Сохранена', 'retry' => 'Нужно повторить', 'sent' => 'Отправлена'];
$priorities = ['low' => 'Низкий', 'normal' => 'Обычный', 'high' => 'Высокий'];
$prioritySources = ['ai' => 'AI', 'fallback' => 'По умолчанию'];
if ($authenticated) {
    $notice = $_SESSION['admin_notice'] ?? null;
    unset($_SESSION['admin_notice']);
    try {
        $database = Test\database();
        $pageSize = 25;
        $count = (int) $database->query('SELECT COUNT(*) FROM leads')->fetchColumn();
        $pageCount = max(1, (int) ceil($count / $pageSize));
        $requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = min($pageCount, $requestedPage ?: 1);
        $select = $database->prepare(
            'SELECT id, submission_id, name, phone, email, comment, priority, priority_source, ai_error,
             status, attempts, crm_id, last_error, created_at
             FROM leads ORDER BY id DESC LIMIT ? OFFSET ?'
        );
        $select->bindValue(1, $pageSize, PDO::PARAM_INT);
        $select->bindValue(2, ($page - 1) * $pageSize, PDO::PARAM_INT);
        $select->execute();
        $rows = $select->fetchAll();
    } catch (Throwable $failure) {
        http_response_code(503);
        error_log('Admin list unavailable (' . get_class($failure) . ').');
        $error = 'Список заявок временно недоступен.';
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Заявки · test</title>
    <link rel="stylesheet" href="/assets/style.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
<?php if (!$authenticated): ?>
    <main class="admin-login">
        <h1>Вход в список заявок</h1>
        <?php if (!$available): ?>
            <p class="admin-error" role="alert">Вход временно недоступен.</p>
        <?php else: ?>
            <?php if ($error !== null): ?><p class="admin-error" role="alert"><?= escape($error) ?></p><?php endif; ?>
            <form method="post" action="/admin/">
                <input type="hidden" name="action" value="login">
                <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
                <label for="password">Пароль</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                <button type="submit">Войти</button>
            </form>
        <?php endif; ?>
        <a href="/">К форме заявки</a>
    </main>
<?php else: ?>
    <main class="admin-page">
        <header class="admin-header">
            <h1>Заявки</h1>
            <form method="post" action="/admin/">
                <input type="hidden" name="action" value="logout">
                <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
                <button type="submit">Выйти</button>
            </form>
        </header>
        <?php if ($notice !== null): ?><p class="admin-notice" role="status"><?= escape($notice) ?></p><?php endif; ?>
        <?php if ($error !== null): ?>
            <p class="admin-error" role="alert"><?= escape($error) ?></p>
        <?php elseif ($rows === []): ?>
            <p>Заявок пока нет.</p>
        <?php else: ?>
            <div class="admin-table" role="region" aria-label="Список заявок" tabindex="0">
                <table>
                    <thead>
                        <tr><th scope="col">Заявка</th><th scope="col">Контакты</th><th scope="col">Комментарий</th>
                            <th scope="col">Приоритет</th><th scope="col">Доставка</th><th scope="col">Действие</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr data-lead-id="<?= escape($row['id']) ?>">
                            <td><strong>№<?= escape($row['id']) ?></strong><br><small><?= escape($row['created_at']) ?></small></td>
                            <td><strong><?= escape($row['name']) ?></strong><br><?= escape($row['phone']) ?><br><?= escape($row['email']) ?></td>
                            <td class="admin-comment"><?= escape($row['comment']) ?></td>
                            <td>
                                <?php if ($row['priority_source'] === 'pending'): ?>
                                    <small>Не рассчитан</small>
                                <?php else: ?>
                                    <strong><?= escape($priorities[$row['priority']]) ?></strong><br>
                                    <small><?= escape($prioritySources[$row['priority_source']]) ?></small>
                                    <?php if ($row['ai_error'] !== null): ?><div><code><?= escape($row['ai_error']) ?></code></div><?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="admin-status <?= escape($row['status']) ?>"><?= escape($labels[$row['status']]) ?></span>
                                <?php if ($row['crm_id'] !== null): ?><div>Лид №<?= escape($row['crm_id']) ?></div><?php endif; ?>
                                <small>Попыток: <?= escape($row['attempts']) ?></small>
                                <?php if ($row['last_error'] !== null): ?><div><code><?= escape($row['last_error']) ?></code></div><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($row['status'] !== 'sent'): ?>
                                    <form method="post" action="/admin/">
                                        <input type="hidden" name="action" value="retry">
                                        <input type="hidden" name="csrf" value="<?= escape($csrf) ?>">
                                        <input type="hidden" name="submission_id" value="<?= escape($row['submission_id']) ?>">
                                        <button type="submit"><?= $row['status'] === 'saved' ? 'Отправить в CRM' : 'Повторить отправку' ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pageCount > 1): ?>
                <nav class="admin-pagination" aria-label="Страницы заявок">
                    <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">Назад</a><?php endif; ?>
                    <span>Страница <?= $page ?> из <?= $pageCount ?></span>
                    <?php if ($page < $pageCount): ?><a href="?page=<?= $page + 1 ?>">Дальше</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </main>
<?php endif; ?>
</body>
</html>
