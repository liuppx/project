<?php

namespace Tests\Feature;

use App\Module\AIInvokeResponse;
use App\Module\Base;
use Tests\TestCase;

class AIInvokeResponseTest extends TestCase
{
    public function test_it_keeps_only_response_identity_and_supported_usage_fields(): void
    {
        $result = AIInvokeResponse::fromHttpResponse([
            'headers' => ['X-Trace-Id' => 'trace-123'],
            'content' => json_encode([
                'id' => 'chatcmpl-123',
                'model' => 'provider-model-alias',
                'choices' => [['message' => ['content' => '{"name":"sample"}']]],
                'usage' => [
                    'prompt_tokens' => 12,
                    'completion_tokens' => 7,
                    'total_tokens' => 19,
                    'prompt_tokens_details' => ['cached_tokens' => 3, 'unknown' => 'ignored'],
                    'provider_cost' => 0.02,
                    'unknown' => 'ignored',
                ],
            ], JSON_UNESCAPED_UNICODE),
        ], 'request-123');

        $this->assertFalse(Base::isError($result));
        $this->assertSame('{"name":"sample"}', $result['data']['content']);
        $this->assertSame('request-123', $result['data']['request_id']);
        $this->assertSame('chatcmpl-123', $result['data']['response_id']);
        $this->assertSame('provider-model-alias', $result['data']['response_model']);
        $this->assertSame('response_body', $result['data']['response_model_source']);
        $this->assertSame('trace-123', $result['data']['response_trace_id']);
        $this->assertSame('response_body', $result['data']['usage_source']);
        $this->assertSame([
            'prompt_tokens' => 12,
            'completion_tokens' => 7,
            'total_tokens' => 19,
            'prompt_tokens_details' => ['cached_tokens' => 3],
        ], $result['data']['response_usage']);
    }

    public function test_missing_usage_remains_unknown_instead_of_becoming_zero(): void
    {
        $result = AIInvokeResponse::fromHttpResponse([
            'content' => json_encode(['choices' => [['message' => ['content' => 'ok']]]]),
        ], 'request-456');

        $this->assertFalse(Base::isError($result));
        $this->assertNull($result['data']['response_model']);
        $this->assertNull($result['data']['response_usage']);
        $this->assertSame('not_returned', $result['data']['usage_source']);
        $this->assertNull($result['data']['response_trace_id']);
    }

    public function test_unrecognized_usage_fields_are_marked_separately_from_missing_usage(): void
    {
        $result = AIInvokeResponse::fromHttpResponse([
            'content' => json_encode([
                'choices' => [['message' => ['content' => 'ok']]],
                'usage' => ['provider_specific_count' => 9],
            ]),
        ], 'request-987');

        $this->assertFalse(Base::isError($result));
        $this->assertNull($result['data']['response_usage']);
        $this->assertSame('unrecognized', $result['data']['usage_source']);
    }

    public function test_invalid_response_body_is_rejected_without_persisting_it(): void
    {
        $result = AIInvokeResponse::fromHttpResponse(['content' => '{"error":"provider detail"}'], 'request-789');

        $this->assertTrue(Base::isError($result));
        $this->assertSame('AI 接口返回数据格式错误', $result['msg']);
        $this->assertSame('invalid_response', $result['data']['failure_code']);
        $this->assertSame('request-789', $result['data']['request_id']);
        $this->assertStringNotContainsString('provider detail', json_encode($result['data']));
    }

    public function test_http_errors_return_status_and_bounded_metadata_without_provider_body(): void
    {
        $result = AIInvokeResponse::fromHttpResponse([
            'code' => '429',
            'headers' => ['X-Trace-Id' => 'router-trace-429'],
            'content' => '{"error":"private provider response"}',
        ], 'request-429');

        $this->assertTrue(Base::isError($result));
        $this->assertSame('http_error', $result['data']['failure_code']);
        $this->assertSame(429, $result['data']['http_status']);
        $this->assertSame('request-429', $result['data']['request_id']);
        $this->assertSame('router-trace-429', $result['data']['response_trace_id']);
        $this->assertStringNotContainsString('private provider response', json_encode($result['data']));
    }

    public function test_model_source_follows_the_normalized_response_model(): void
    {
        foreach ([null, '', '   ', ['unexpected' => 'value'], 7, '  model-alias  ', '0'] as $model) {
            $result = AIInvokeResponse::fromHttpResponse([
                'content' => json_encode([
                    'model' => $model,
                    'choices' => [['message' => ['content' => 'ok']]],
                ]),
            ], 'request-model');
            $expected = is_string($model) && trim($model) !== '' ? trim($model) : null;

            $this->assertSame($expected, $result['data']['response_model']);
            $this->assertSame($expected !== null ? 'response_body' : null, $result['data']['response_model_source']);
        }
    }

    public function test_usage_counts_remain_exact_nonnegative_integers_at_the_platform_limit(): void
    {
        $maximum = (string) PHP_INT_MAX;
        foreach ([PHP_INT_MAX, $maximum, '000' . $maximum, '+' . $maximum] as $value) {
            $this->assertSame(['total_tokens' => PHP_INT_MAX], AIInvokeResponse::normalizeUsage(['total_tokens' => $value]));
        }
        foreach ([(float) PHP_INT_MAX, sprintf('%.0f', (float) PHP_INT_MAX), $maximum . '0', INF, NAN, -1, 1.5] as $value) {
            $this->assertNull(AIInvokeResponse::normalizeUsage(['total_tokens' => $value]));
        }
        foreach ([0, '0', '000', '-0', 0.0] as $value) {
            $this->assertSame(['total_tokens' => 0], AIInvokeResponse::normalizeUsage(['total_tokens' => $value]));
        }
        foreach ([12.0, '12.0', '1.2e1'] as $value) {
            $this->assertSame(['total_tokens' => 12], AIInvokeResponse::normalizeUsage(['total_tokens' => $value]));
        }
        $this->assertSame(['input_tokens_details' => ['text_tokens' => 0]], AIInvokeResponse::normalizeUsage([
            'input_tokens_details' => ['cached_tokens' => $maximum . '0', 'text_tokens' => 0],
        ]));

        $result = AIInvokeResponse::fromHttpResponse([
            'content' => json_encode([
                'choices' => [['message' => ['content' => 'ok']]],
                'usage' => ['total_tokens' => (float) PHP_INT_MAX],
            ]),
        ], 'request-usage-limit');
        $this->assertNull($result['data']['response_usage']);
        $this->assertSame('unrecognized', $result['data']['usage_source']);
    }
}
