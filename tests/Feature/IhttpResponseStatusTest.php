<?php

namespace Tests\Feature;

use App\Module\AIInvokeResponse;
use App\Module\Ihttp;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IhttpResponseStatusTest extends TestCase
{
    public static function statusLines(): array
    {
        return [
            ['HTTP/1.1 404 Not Found', '404', 'Not Found'],
            ['HTTP/1.1 429 Too Many Requests', '429', 'Too Many Requests'],
            ['HTTP/2 503', '503', ''],
            ['HTTP/2 404 ', '404', ''],
            ['HTTP/1.1 200 OK', '200', 'OK'],
        ];
    }

    #[DataProvider('statusLines')]
    public function test_http_status_survives_missing_or_multiword_reason_phrases(
        string $line,
        string $code,
        string $reason,
    ): void {
        $parse = new \ReflectionMethod(Ihttp::class, 'ihttp_response_parse');
        $response = $parse->invoke(null, "$line\r\nContent-Type: text/plain\r\n\r\nprovider detail");
        $this->assertSame($code, $response['code']);
        $this->assertSame($reason, $response['status']);
        $this->assertSame('provider detail', $response['content']);
        if ($code !== '200') {
            $diagnostic = AIInvokeResponse::fromHttpResponse($response, 'test-request')['data'];
            $this->assertSame('http_response', $diagnostic['failure_stage']);
            $this->assertSame('http_error', $diagnostic['failure_code']);
            $this->assertSame((int) $code, $diagnostic['http_status']);
            $this->assertStringNotContainsString('provider detail', json_encode($diagnostic));
        }
    }
}
