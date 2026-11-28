<?php

declare(strict_types=1);

namespace Test;

use PDO;
use PDOException;
use RuntimeException;
use stdClass;

final class SubmissionConflict extends RuntimeException
{
}

/** @return array{array<string, string>, array<string, string>} */
function validateLead(stdClass $input): array
{
    $text = static function (string $field) use ($input): string {
        return isset($input->$field) && is_string($input->$field) ? trim($input->$field) : '';
    };

    $id = strtolower($text('submission_id'));
    $name = $text('name');
    $phone = $text('phone');
    $digits = preg_replace('/\D/', '', $phone);
    $email = $text('email');
    $comment = str_replace(["\r\n", "\r"], "\n", $text('comment'));

    $errors = [];
    if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id)) {
        $errors['submission_id'] = 'Обновите страницу и попробуйте ещё раз.';
    }
    if (!preg_match("/\A[\p{L}\p{M}][\p{L}\p{M}\p{Zs}.'’\-]{0,99}\z/u", $name)) {
        $errors['name'] = 'Введите имя длиной до 100 символов.';
    }
    if (!preg_match('/\A(?:\+?7|8)[0-9() .-]{10,31}\z/', $phone) || strlen($digits) !== 11) {
        $errors['phone'] = 'Введите 11 цифр в формате +7 (900) 000-00-01.';
    }
    if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors['email'] = 'Введите корректный email.';
    }
    if (!preg_match('/\A.{1,2000}\z/su', $comment) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $comment)) {
        $errors['comment'] = 'Введите комментарий длиной от 1 до 2000 символов.';
    }

    return [[
        'submission_id' => $id,
        'name' => $name,
        'phone' => '+7' . substr($digits, 1),
        'email' => $email,
        'comment' => $comment,
    ], $errors];
}

/** Returns true for a new row and false when the same submission already exists. */
function saveLead(PDO $connection, array $lead): bool
{
    $insert = $connection->prepare(
        'INSERT INTO leads (submission_id, name, phone, email, comment)
         VALUES (:submission_id, :name, :phone, :email, :comment)'
    );

    try {
        $insert->execute($lead);
        return true;
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
            throw $error;
        }

        $lookup = $connection->prepare('SELECT name, phone, email, comment FROM leads WHERE submission_id = ?');
        $lookup->execute([$lead['submission_id']]);
        $existing = $lookup->fetch();
        if ($existing === false) {
            throw $error;
        }
        $existing['phone'] = preg_replace('/\A(?:\+?7|8)([0-9]{10})\z/', '+7$1', $existing['phone']);
        unset($lead['submission_id']);
        if ($existing !== $lead) {
            throw new SubmissionConflict();
        }
        return false;
    }
}

function deliverNewLead(PDO $connection, array $lead): void
{
    $attempt = $connection->prepare(
        "UPDATE leads
         SET attempts = attempts + 1, last_attempt_at = CURRENT_TIMESTAMP, create_started_at = CURRENT_TIMESTAMP
         WHERE submission_id = ? AND status = 'saved' AND attempts = 0"
    );
    $attempt->execute([$lead['submission_id']]);
    if ($attempt->rowCount() !== 1) {
        return;
    }

    try {
        $crmId = createBitrixLead($lead);
    } catch (\Throwable $error) {
        $reason = $error instanceof BitrixFailure ? $error->getMessage() : 'crm_internal_error';
        $retry = $connection->prepare("UPDATE leads SET status = 'retry', last_error = ? WHERE submission_id = ?");
        $retry->execute([$reason, $lead['submission_id']]);
        return;
    }

    $sent = $connection->prepare(
        "UPDATE leads
         SET status = 'sent', crm_id = ?, sent_at = CURRENT_TIMESTAMP, create_started_at = NULL, last_error = NULL
         WHERE submission_id = ?"
    );
    $sent->execute([$crmId, $lead['submission_id']]);
}
