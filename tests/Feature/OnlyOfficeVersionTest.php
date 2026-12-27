<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileContent;
use App\Module\OnlyOffice;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class OnlyOfficeVersionTest extends TestCase
{
    use DatabaseTransactions;

    private function document(): File
    {
        config()->set('dootask.file_storage_disk', 's3');
        Storage::fake('s3');
        $file = File::createInstance(['type' => 'word', 'name' => 'Office test', 'userid' => 1]);
        $this->assertTrue($file->save());
        return $file;
    }

    public function test_retried_versions_are_idempotent_and_different_bytes_preserve_history(): void
    {
        $file = $this->document();
        $key = "docx-{$file->id}-100";
        $source = resource_path('assets/statics/public/assets/office/empty.docx');
        $this->assertTrue(OnlyOffice::storeVersion($file, 1, $key, $source));
        $first = FileContent::whereFid($file->id)->sole();
        $meta = json_decode($first->content, true);
        $this->assertSame(['url'], array_keys($meta));
        $this->assertFalse(OnlyOffice::storeVersion($file, 1, $key, $source));
        $this->assertSame(1, FileContent::whereFid($file->id)->count());
        $this->assertSame(filesize($source), (int) $file->fresh()->size);

        $next = tempnam(sys_get_temp_dir(), 'office-version-');
        try {
            copy($source, $next);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($next));
            $zip->setArchiveComment('second revision');
            $zip->close();
            $this->assertTrue(OnlyOffice::storeVersion($file, 1, $key, $next));
            $last = FileContent::whereFid($file->id)->latest('id')->firstOrFail();
            $secondPath = json_decode($last->content, true)['url'];
            $this->assertNotSame($meta['url'], $secondPath);
            $this->assertSame(file_get_contents($source), Storage::disk('s3')->get($meta['url']));
            $this->assertSame(file_get_contents($next), Storage::disk('s3')->get($secondPath));
            $this->assertFalse(OnlyOffice::storeVersion($file, 1, $key, $source));
            $this->assertSame(2, FileContent::whereFid($file->id)->count());
            $this->assertSame($last->id, FileContent::whereFid($file->id)->latest('id')->value('id'));
            $this->assertSame(filesize($next), (int) $file->fresh()->size);
        } finally {
            @unlink($next);
        }
    }

    public function test_failed_upload_never_deletes_an_existing_version_or_advances_metadata(): void
    {
        $file = $this->document();
        $source = resource_path('assets/statics/public/assets/office/empty.docx');
        $this->assertTrue(OnlyOffice::storeVersion($file, 1, "docx-{$file->id}-100", $source));
        $first = FileContent::whereFid($file->id)->sole();
        $disk = Storage::disk('s3');
        $path = json_decode($first->content, true)['url'];
        $failed = \Mockery::mock();
        $failed->shouldReceive('put')->once()->andReturn(false);
        $failed->shouldNotReceive('delete');
        Storage::shouldReceive('disk')->with('s3')->once()->andReturn($failed);
        try {
            OnlyOffice::storeVersion($file, 1, "docx-{$file->id}-101", $source);
            $this->fail('An unsuccessful upload must not be acknowledged');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Unable to store persistent object', $error->getMessage());
        }
        $this->assertSame($first->id, FileContent::whereFid($file->id)->sole()->id);
        $this->assertSame($file->updated_at->toDateTimeString(), $file->fresh()->updated_at->toDateTimeString());
        $this->assertSame(file_get_contents($source), $disk->get($path));
    }

    public function test_delayed_callback_uses_the_size_of_the_locked_file_and_an_exact_object_key(): void
    {
        $file = $this->document();
        $source = resource_path('assets/statics/public/assets/office/empty.docx');
        $key = "docx-{$file->id}-100";
        $this->assertTrue(OnlyOffice::storeVersion($file, 1, $key, $source));
        $delayed = $file->fresh();
        $other = tempnam(sys_get_temp_dir(), 'office-concurrent-');
        try {
            copy($source, $other);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($other));
            $zip->setArchiveComment('another edit');
            $zip->close();
            $this->assertTrue(OnlyOffice::storeVersion($file, 1, "docx-{$file->id}-101", $other));
            $this->assertNotSame((int) $delayed->size, (int) $file->fresh()->size);
            $this->assertTrue(OnlyOffice::storeVersion($delayed, 1, strtoupper($key), $source));
            $this->assertSame(filesize($source), (int) $file->fresh()->size);
            $this->assertSame(3, FileContent::whereFid($file->id)->count());
            $this->assertFalse(OnlyOffice::storeVersion($delayed, 1, $key, $source));
        } finally {
            @unlink($other);
        }
    }

    public function test_retry_can_restore_a_missing_object_without_adding_history(): void
    {
        $file = $this->document();
        $source = resource_path('assets/statics/public/assets/office/empty.docx');
        $key = "docx-{$file->id}-100";
        $this->assertTrue(OnlyOffice::storeVersion($file, 1, $key, $source));
        $first = FileContent::whereFid($file->id)->sole();
        $path = json_decode($first->content, true)['url'];
        $disk = Storage::disk('s3');
        $this->assertTrue($disk->delete($path));
        $this->assertFalse(OnlyOffice::storeVersion($file, 1, $key, $source));
        $this->assertSame($first->id, FileContent::whereFid($file->id)->sole()->id);
        $this->assertSame(file_get_contents($source), $disk->get($path));
    }
}
