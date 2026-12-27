<?php

namespace Tests\Unit;

use App\Module\OnlyOffice;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Tests\TestCase;
use ZipArchive;

class OnlyOfficeTest extends TestCase
{
    public function test_office_secret_is_independent_and_legacy_signing_uses_literal_app_key(): void
    {
        $app = 'base64:' . base64_encode(random_bytes(32));
        $office = bin2hex(random_bytes(32));
        $config = ['document' => ['key' => 'docx-1-100'], 'editorConfig' => ['mode' => 'edit']];
        config()->set('app.key', $app);
        config()->set('dootask.office_jwt_secret', '');
        $legacy = OnlyOffice::editorToken($config);
        $this->assertSame('docx-1-100', JWT::decode($legacy, new Key($app, 'HS256'))->document->key);

        config()->set('dootask.office_jwt_secret', $office);
        $current = OnlyOffice::editorToken($config);
        $this->assertNotSame($legacy, $current);
        $this->assertSame('edit', JWT::decode($current, new Key($office, 'HS256'))->editorConfig->mode);
        $this->assertSame($app, config('app.key'));
    }

    public function test_save_requires_a_matching_signed_final_document_in_dedicated_mode(): void
    {
        $secret = bin2hex(random_bytes(32));
        config()->set('dootask.office_jwt_secret', $secret);
        $url = 'https://docs.example.test/cache/files/document.docx?expires=100';
        $key = 'docx-1-100';
        $body = ['status' => 2, 'key' => $key, 'url' => $url];
        $signature = JWT::encode($body, $secret, 'HS256');
        $this->assertTrue(OnlyOffice::validSaveToken($signature, $key, $url, 1));
        $this->assertTrue(OnlyOffice::validSaveToken(JWT::encode(['payload' => $body], $secret, 'HS256'), $key, $url, 1));
        $this->assertFalse(OnlyOffice::validSaveToken($signature, $key, $url, 2));
        $this->assertFalse(OnlyOffice::validSaveToken('', $key, $url, 1));
        $this->assertFalse(OnlyOffice::validSaveToken($signature, 'other-document', $url, 1));
        $this->assertFalse(OnlyOffice::validSaveToken($signature, $key, $url . '0', 1));
        $this->assertFalse(OnlyOffice::validSaveToken(JWT::encode($body, bin2hex(random_bytes(32)), 'HS256'), $key, $url, 1));
        $this->assertFalse(OnlyOffice::validSaveToken(JWT::encode(['status' => 1] + $body, $secret, 'HS256'), $key, $url, 1));
        $this->assertFalse(OnlyOffice::validSaveToken(JWT::encode(['exp' => time() - 60] + $body, $secret, 'HS256'), $key, $url, 1));
        $this->assertFalse(OnlyOffice::validSaveToken(OnlyOffice::editorToken(['document' => ['key' => $key]]), $key, $url, 1));
    }

    public function test_legacy_callbacks_still_check_the_key_used_in_the_storage_path(): void
    {
        config()->set('dootask.office_jwt_secret', '');
        $url = 'https://docs.example.test/cache/files/document.docx';
        $this->assertTrue(OnlyOffice::validSaveToken('', 'docx-1-100', $url, 1));
        foreach (['', '.', '..', 'docx/1', 'docx..1', "docx-1\n", str_repeat('x', 129)] as $key) {
            $this->assertFalse(OnlyOffice::validSaveToken('', $key, $url, 1));
        }
    }

    public function test_real_project_templates_match_their_own_format_only(): void
    {
        $types = ['word' => 'docx', 'excel' => 'xlsx', 'ppt' => 'pptx'];
        foreach ($types as $type => $extension) {
            $path = resource_path('assets/statics/public/assets/office/empty.' . $extension);
            $this->assertTrue(OnlyOffice::validArchive($path));
            foreach (array_keys($types) as $expected) {
                $this->assertSame($expected === $type, OnlyOffice::validArchive($path, $expected));
            }
        }
    }

    public function test_invalid_or_incomplete_archive_is_rejected_without_closing_an_unopened_zip(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'project-office-');
        try {
            file_put_contents($path, str_repeat('not a document', 20));
            $this->assertFalse(OnlyOffice::validArchive($path));
            foreach (['[Content_Types].xml', 'word/document.xml'] as $part) {
                $zip = new ZipArchive();
                $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
                $zip->addFromString($part, '<example/>');
                $zip->close();
                $this->assertFalse(OnlyOffice::validArchive($path, 'word'));
            }
        } finally {
            @unlink($path);
        }
    }
}
