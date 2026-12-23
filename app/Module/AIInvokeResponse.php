<?php

namespace App\Module;

/**
 * Extracts bounded audit metadata from an OpenAI-compatible AI response.
 */
class AIInvokeResponse
{
    private const USAGE_FIELDS = [
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'input_tokens',
        'output_tokens',
        'cache_read_input_tokens',
        'cache_creation_input_tokens',
        'cached_tokens',
        'cache_read_tokens',
        'cache_write_tokens',
    ];

    private const USAGE_DETAIL_FIELDS = [
        'prompt_tokens_details' => ['cached_tokens', 'audio_tokens', 'text_tokens'],
        'completion_tokens_details' => ['reasoning_tokens', 'audio_tokens', 'text_tokens', 'accepted_prediction_tokens', 'rejected_prediction_tokens'],
        'input_tokens_details' => ['cached_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens', 'audio_tokens', 'text_tokens'],
        'output_tokens_details' => ['reasoning_tokens', 'audio_tokens', 'text_tokens'],
    ];

    public static function fromHttpResponse(array $response, string $requestId): array
    {
        $responseBody = $response['content'] ?? '';
        $body = is_string($responseBody) ? Base::json2array($responseBody) : [];
        $httpStatus = self::httpStatus($response['code'] ?? null);
        $usage = self::normalizeUsage($body['usage'] ?? null);
        $usageSource = $usage !== null
            ? 'response_body'
            : (is_array($body['usage'] ?? null) ? 'unrecognized' : 'not_returned');
        $responseModel = self::limitString($body['model'] ?? null);
        $metadata = [
            'request_id' => self::limitString($requestId, 64),
            'response_id' => self::limitString($body['id'] ?? null),
            'response_model' => $responseModel,
            'response_model_source' => $responseModel !== null ? 'response_body' : null,
            'response_trace_id' => self::responseHeader($response['headers'] ?? [], 'X-Trace-Id'),
            'response_usage' => $usage,
            'usage_source' => $usageSource,
        ];
        if ($httpStatus !== null && ($httpStatus < 200 || $httpStatus >= 300)) {
            return Base::retError('AI 接口请求失败', $metadata + [
                'failure_stage' => 'http_response',
                'failure_code' => 'http_error',
                'http_status' => $httpStatus,
            ]);
        }

        $content = $body['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            return Base::retError('AI 接口返回数据格式错误', $metadata + [
                'failure_stage' => 'response_validation',
                'failure_code' => 'invalid_response',
            ]);
        }

        return Base::retSuccess('success', array_merge($metadata, [
            'content' => trim($content),
        ]));
    }

    private static function httpStatus(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }
        $status = (int) $value;
        return $status >= 100 && $status <= 599 ? $status : null;
    }

    public static function normalizeUsage(mixed $usage): ?array
    {
        if (!is_array($usage)) {
            return null;
        }

        $normalized = [];
        foreach (self::USAGE_FIELDS as $field) {
            $value = self::tokenCount($usage[$field] ?? null);
            if ($value !== null) {
                $normalized[$field] = $value;
            }
        }
        foreach (self::USAGE_DETAIL_FIELDS as $field => $allowedDetails) {
            if (!is_array($usage[$field] ?? null)) {
                continue;
            }
            $details = [];
            foreach ($allowedDetails as $detail) {
                $value = self::tokenCount($usage[$field][$detail] ?? null);
                if ($value !== null) {
                    $details[$detail] = $value;
                }
            }
            if ($details !== []) {
                $normalized[$field] = $details;
            }
        }

        return $normalized === [] ? null : $normalized;
    }

    private static function tokenCount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_float($value) && !(is_string($value) && is_numeric($value))) {
            return null;
        }
        if (is_string($value) && preg_match('/^\+?[0-9]+$/D', trim($value))) {
            // Compare decimal strings before casting so large counts cannot saturate PHP_INT_MAX.
            $digits = ltrim(trim($value), '+0');
            $maximum = (string) PHP_INT_MAX;
            if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
                return null;
            }
            return $digits === '' ? 0 : (int) $digits;
        }
        $number = (float) $value;
        // The floating-point representation of PHP_INT_MAX rounds up on 64-bit platforms.
        if (!is_finite($number) || $number < 0 || floor($number) !== $number || $number >= (float) PHP_INT_MAX) {
            return null;
        }
        return (int) $number;
    }

    private static function responseHeader(mixed $headers, string $name): ?string
    {
        if (!is_array($headers)) {
            return null;
        }
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) !== 0) {
                continue;
            }
            if (is_array($value)) {
                $value = reset($value);
            }
            return self::limitString($value);
        }
        return null;
    }

    private static function limitString(mixed $value, int $length = 191): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        return mb_substr(trim($value), 0, $length);
    }
}
