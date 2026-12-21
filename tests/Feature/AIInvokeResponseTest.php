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
}
