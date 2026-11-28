<?php

declare(strict_types=1);

namespace Test;

use JsonException;
use RuntimeException;

final class BitrixFailure extends RuntimeException
{
    public function __construct(string $reason, public bool $mayHaveCreated = false)
    {
        parent::__construct($reason);
    }
}

function bitrixRequest(string $method, array $data): array
{
    $webhook = trim(setting('BITRIX_WEBHOOK_URL'));
    if ($webhook === '') {
        throw new BitrixFailure('crm_not_configured');
    }

    $url = parse_url($webhook);
    if (filter_var($webhook, FILTER_VALIDATE_URL) === false
        || ($url['scheme'] ?? '') !== 'https'
        || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
        || !preg_match('~\A/rest/[0-9]+/[A-Za-z0-9_-]+/?\z~', $url['path'] ?? '')
    ) {
        throw new BitrixFailure('crm_invalid_webhook');
    }

    if (!function_exists('curl_init')) {
        throw new BitrixFailure('crm_curl_missing');
    }

    $creating = $method === 'crm.lead.add';
    $handle = curl_init(rtrim($webhook, '/') . '/' . $method . '.json');
    $options = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT_MS => 1600,
        CURLOPT_TIMEOUT_MS => 4500,
    ];
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }

    curl_setopt_array($handle, $options);
    $body = curl_exec($handle);
    if (!is_string($body)) {
        $code = curl_errno($handle);
        $sent = !in_array($code, [5, 6, 7, 35, 60, 77], true);
        throw new BitrixFailure('crm_transport_' . $code, $creating && $sent);
    }

    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if ($status < 200 || $status >= 300) {
        throw new BitrixFailure('crm_http_' . $status, $creating && ($status >= 500 || $status === 408));
    }

    try {
        $response = json_decode($body, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    } catch (JsonException) {
        throw new BitrixFailure('crm_invalid_json', $creating);
    }

    if (!empty($response['error'])) {
        throw new BitrixFailure('crm_rejected');
    }
    if (!is_array($response) || !array_key_exists('result', $response)) {
        throw new BitrixFailure('crm_invalid_result', $creating);
    }
    return $response;
}

function bitrixLeadId(mixed $value, bool $creating = false): string
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $value)) {
        throw new BitrixFailure('crm_invalid_result', $creating);
    }
    return (string) $value;
}

function findBitrixLead(string $submissionId): ?string
{
    $response = bitrixRequest('crm.lead.list', [
        'select' => ['ID', 'ORIGINATOR_ID', 'ORIGIN_ID'],
        'filter' => ['=ORIGINATOR_ID' => 'test', '=ORIGIN_ID' => $submissionId],
    ]);
    $matches = $response['result'];
    if (!is_array($matches) || array_values($matches) !== $matches) {
        throw new BitrixFailure('crm_invalid_result');
    }
    if (count($matches) > 1 || isset($response['next']) || (int) ($response['total'] ?? 0) > 1) {
        throw new BitrixFailure('crm_multiple_matches');
    }
    if ($matches === []) {
        return null;
    }
    if (($matches[0]['ORIGINATOR_ID'] ?? null) !== 'test' || ($matches[0]['ORIGIN_ID'] ?? null) !== $submissionId) {
        throw new BitrixFailure('crm_invalid_result');
    }
    return bitrixLeadId($matches[0]['ID'] ?? null);
}

function createBitrixLead(array $lead): string
{
    $fields = [
        'TITLE' => 'Заявка с сайта · ' . $lead['name'],
        'NAME' => $lead['name'],
        'PHONE' => [['VALUE' => $lead['phone'], 'VALUE_TYPE' => 'WORK']],
        'EMAIL' => [['VALUE' => $lead['email'], 'VALUE_TYPE' => 'WORK']],
        'COMMENTS' => strtr($lead['comment'], ['[' => '［', ']' => '］', '<' => '＜', '>' => '＞']),
        'ORIGINATOR_ID' => 'test',
        'ORIGIN_ID' => $lead['submission_id'],
    ];
    $response = bitrixRequest('crm.lead.add', ['fields' => $fields]);
    return bitrixLeadId($response['result'], true);
}
