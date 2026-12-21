<?php

namespace Tests\Feature;

use App\Module\AI;
use App\Module\Base;
use Tests\TestCase;

class AIRequestTest extends TestCase
{
    public function test_raw_http_metadata_mode_preserves_ihttp_response_envelope(): void
    {
        $ai = new class(['messages' => []]) extends AI {
            public bool $receivedHttpMetadata = false;

            protected function sendHttpRequest(string $url, mixed $post, array $headers, int $timeout, bool $includeHttpMetadata): array
            {
                $this->receivedHttpMetadata = $includeHttpMetadata;
                return Base::retSuccess('200', [
                    'code' => '200',
                    'headers' => ['X-Trace-Id' => 'trace-raw'],
                    'content' => '{"choices":[{"message":{"content":"response"}}]}',
                ]);
            }
        };
        $ai->setProvider(['api_key' => 'test-key', 'base_url' => 'https://example.test/v1']);

        $result = $ai->request(true, true);

        $this->assertFalse(Base::isError($result));
        $this->assertTrue($ai->receivedHttpMetadata);
        $this->assertSame('trace-raw', $result['data']['headers']['X-Trace-Id']);
        $this->assertSame('200', $result['data']['code']);
    }

    public function test_raw_body_mode_keeps_its_existing_string_contract(): void
    {
        $ai = new class(['messages' => []]) extends AI {
            public bool $receivedHttpMetadata = true;

            protected function sendHttpRequest(string $url, mixed $post, array $headers, int $timeout, bool $includeHttpMetadata): array
            {
                $this->receivedHttpMetadata = $includeHttpMetadata;
                return Base::retSuccess('200', '{"choices":[{"message":{"content":"response"}}]}');
            }
        };
        $ai->setProvider(['api_key' => 'test-key', 'base_url' => 'https://example.test/v1']);

        $result = $ai->request(true);

        $this->assertFalse(Base::isError($result));
        $this->assertFalse($ai->receivedHttpMetadata);
        $this->assertIsString($result['data']);
    }
}
