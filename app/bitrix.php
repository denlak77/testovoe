<?php

declare(strict_types=1);

namespace Test;

use JsonException;
use RuntimeException;

final class BitrixFailure extends RuntimeException
{
}

function createBitrixLead(array $lead): string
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

    $fields = [
        'TITLE' => 'Заявка с сайта · ' . $lead['name'],
        'NAME' => $lead['name'],
        'PHONE' => [['VALUE' => $lead['phone'], 'VALUE_TYPE' => 'WORK']],
        'EMAIL' => [['VALUE' => $lead['email'], 'VALUE_TYPE' => 'WORK']],
        'COMMENTS' => strtr($lead['comment'], ['[' => '［', ']' => '］', '<' => '＜', '>' => '＞']),
        'ORIGINATOR_ID' => 'test',
        'ORIGIN_ID' => $lead['submission_id'],
    ];

    $handle = curl_init(rtrim($webhook, '/') . '/crm.lead.add.json');
    $options = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['fields' => $fields], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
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
        throw new BitrixFailure('crm_transport_' . curl_errno($handle));
    }

    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if ($status < 200 || $status >= 300) {
        throw new BitrixFailure('crm_http_' . $status);
    }

    try {
        $response = json_decode($body, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    } catch (JsonException) {
        throw new BitrixFailure('crm_invalid_json');
    }

    if (!empty($response['error'])) {
        throw new BitrixFailure('crm_rejected');
    }

    $id = $response['result'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $id)) {
        throw new BitrixFailure('crm_invalid_result');
    }

    return (string) $id;
}
