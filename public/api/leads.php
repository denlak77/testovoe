<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/app/config.php';
require dirname(__DIR__, 2) . '/app/lead.php';
require dirname(__DIR__, 2) . '/app/bitrix.php';
require dirname(__DIR__, 2) . '/app/priority.php';

function respond(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['message' => 'Используйте форму для отправки заявки.']);
}

$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
if ($contentType !== 'application/json') {
    respond(415, ['message' => 'Не удалось прочитать заявку.']);
}

$limit = 16384;
$body = file_get_contents('php://input', false, null, 0, $limit + 1);
if ($body === false) {
    respond(400, ['message' => 'Не удалось прочитать заявку.']);
}
if (strlen($body) > $limit) {
    respond(413, ['message' => 'Заявка слишком большая.']);
}

try {
    $input = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    respond(400, ['message' => 'Не удалось прочитать заявку.']);
}
if (!$input instanceof stdClass) {
    respond(400, ['message' => 'Не удалось прочитать заявку.']);
}

[$lead, $errors] = Test\validateLead($input);
if ($errors !== []) {
    respond(422, [
        'message' => $errors['submission_id'] ?? 'Проверьте отмеченные поля.',
        'errors' => $errors,
    ]);
}

try {
    $connection = Test\database();
    $created = Test\saveLead($connection, $lead);
} catch (Test\SubmissionConflict) {
    respond(409, ['message' => 'Заявка с предыдущими данными принята. Нажмите «Отправить заявку» ещё раз, чтобы отправить новую.']);
} catch (Throwable $error) {
    error_log('Lead persistence failed (' . get_class($error) . ').');
    respond(500, ['message' => 'Не удалось принять заявку. Попробуйте ещё раз.']);
}

if ($created) {
    try {
        Test\deliverLead($connection, $lead['submission_id']);
    } catch (Throwable $error) {
        error_log('Saved lead delivery could not be recorded (' . get_class($error) . ').');
    }
}

respond($created ? 201 : 200, ['message' => 'Заявка принята. Мы свяжемся с вами по указанным контактам.']);
