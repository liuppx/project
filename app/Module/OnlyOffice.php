<?php

namespace App\Module;

use App\Exceptions\ApiException;
use App\Models\AbstractModel;
use App\Models\File;
use App\Models\FileContent;
use App\Services\PersistentStorage;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use ZipArchive;

final class OnlyOffice
{
    public static function editorToken(array $config): string
    {
        // Existing plugin installations sign with the literal application key.
        $secret = (string) config('dootask.office_jwt_secret');
        return JWT::encode($config, $secret !== '' ? $secret : config('app.key'), 'HS256');
    }

    public static function validSaveToken(string $token, string $key, string $url, int $fileId): bool
    {
        if (!preg_match('/^[A-Za-z0-9_=-][A-Za-z0-9_.=-]{0,127}$/D', $key) || str_contains($key, '..')) {
            return false;
        }
        $secret = (string) config('dootask.office_jwt_secret');
        if ($secret === '') {
            // Legacy installations only authenticate the Project user in the callback URL.
            return true;
        }
        // Bind the file ID in the unsigned query string to the signed editor key.
        if (!preg_match('/^[A-Za-z0-9_]+-' . $fileId . '(?:-[0-9]+)?$/D', $key)) {
            return false;
        }
        try {
            $claims = JWT::decode($token, new Key($secret, 'HS256'));
        } catch (\UnexpectedValueException | \DomainException $e) {
            return false;
        }

        // Body tokens sign the fields directly. Authorization header tokens wrap them.
        $payload = $claims->payload ?? $claims;
        return ($payload->status ?? null) === 2
            && ($payload->key ?? null) === $key
            && ($payload->url ?? null) === $url;
    }

    public static function validArchive(string $path, ?string $type = null): bool
    {
        $parts = ['word' => 'word/document.xml', 'excel' => 'xl/workbook.xml', 'ppt' => 'ppt/presentation.xml'];
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        try {
            if (empty($zip->statName('[Content_Types].xml')['size'])) {
                return false;
            }
            foreach ($parts as $format => $part) {
                if (($type === null || $type === $format) && !empty($zip->statName($part)['size'])) {
                    return true;
                }
            }
            return false;
        } finally {
            $zip->close();
        }
    }

    public static function save(File $file, int $userId, string $key, string $source): bool
    {
        $temporary = storage_path('app/tmp/office-content/' . bin2hex(random_bytes(16)));
        try {
            $result = Ihttp::downloadOffice($source, $temporary, $file->type);
            if (!$result['ok']) {
                \Log::error('OnlyOffice document download rejected', [
                    'file_id' => $file->id,
                    'status' => $result['status'],
                    'size' => $result['size'],
                    'error' => $result['error'],
                ]);
                return false;
            }

            if (!self::storeVersion($file, $userId, $key, $temporary)) {
                return true;
            }
        } catch (\Throwable $e) {
            // An upload or commit can succeed before a timeout. A retry may share the object.
            \Log::error('OnlyOffice document save failed', ['file_id' => $file->id, 'exception' => $e::class]);
            return false;
        } finally {
            @unlink($temporary);
        }
        try {
            $file->pushMsg('update', $file);
        } catch (\Throwable $e) {
            // The version has committed. A failed notification must not trigger another save.
            \Log::warning('OnlyOffice document notification failed', ['file_id' => $file->id, 'exception' => $e::class]);
        }
        return true;
    }

    /**
     * Store a validated document. Return false for an already committed delivery.
     * Storage and database failures must propagate to the callback handler.
     */
    public static function storeVersion(File $file, int $userId, string $key, string $temporary): bool
    {
        // A session can be retried. Different bytes must never overwrite a saved version.
        $digest = hash_file('sha256', $temporary);
        $size = filesize($temporary);
        if ($digest === false || $size === false) {
            throw new ApiException('处理错误');
        }
        $month = $file->created_at?->format('Ym') ?? date('Ym');
        $path = 'uploads/file/' . $file->type . '/' . $month . '/' . $file->id . '/' . $key . '-' . $digest;
        $version = Base::array2json(['url' => $path]);
        if (self::alreadySaved($file->id, $version) && PersistentStorage::exists($path)) {
            return false;
        }
        PersistentStorage::putFile($path, $temporary);
        return AbstractModel::transaction(function () use ($file, $userId, $version, $size) {
            // Serialize only the metadata commit, never the remote download or upload.
            $locked = File::whereId($file->id)->lockForUpdate()->firstOrFail();
            if (self::alreadySaved($file->id, $version)) {
                return false;
            }
            $content = FileContent::createInstance([
                'fid' => $file->id,
                'content' => $version,
                'text' => '',
                'size' => $size,
                'userid' => $userId,
            ]);
            if (!$content->save()) {
                throw new ApiException('处理错误');
            }
            // The original model might predate a concurrent commit. Compare
            // the new size with the row just locked, not a stale snapshot.
            $locked->size = $content->size;
            $locked->updated_at = Carbon::now();
            if (!$locked->save()) {
                throw new ApiException('处理错误');
            }
            $file->setRawAttributes($locked->getAttributes(), true);
            return true;
        });
    }

    private static function alreadySaved(int $fileId, string $version): bool
    {
        // S3 keys are case sensitive even with MySQL's default collation.
        $query = FileContent::withTrashed()->where('fid', $fileId);
        if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $query->whereRaw('CAST(content AS BINARY) = ?', [$version])->exists();
        }
        return $query->where('content', $version)->exists();
    }
}
