<?php

namespace App\Support\Bitrix;

use App\Models\MessageFile;
use App\Support\Disk;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Файл из Битрикс24, перенесённый ссылкой (path пустой): скачать при первом
 * открытии и дальше отдавать свой. Для вложений сообщений и файлов задач.
 */
class RemoteFile
{
    /** @param  Model  $file  MessageFile или TaskFile с remote_source/remote_id */
    public static function ensure(Model $file, string $dir): void
    {
        if ($file->path !== '' && $file->path !== null) {
            return;
        }
        abort_unless($file->remote_id, 404, 'Файла нет');
        abort_unless(Disk::enoughSpace(max(1, (int) $file->size) * 2), 507, 'На сервере кончается место — файл из Битрикс24 не скачать');
        $bitrix = Client::fromConfig();
        $info = [];
        foreach ($file->remote_source === 'disk' ? ['disk.file.get', 'disk.attachedObject.get'] : ['disk.attachedObject.get', 'disk.file.get'] as $method) {
            try {
                $info = $bitrix->call($method, ['id' => $file->remote_id])['result'] ?? [];
            } catch (\Throwable) {
                $info = [];
            }
            if (! empty($info['DOWNLOAD_URL'])) {
                break;
            }
        }
        $url = (string) ($info['DOWNLOAD_URL'] ?? '');
        abort_if($url === '', 404, 'Файла больше нет в Битрикс24');
        $ext = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', pathinfo((string) $file->name, PATHINFO_EXTENSION)) ?: 'bin');
        $path = $dir.'/'.Str::random(40).'.'.$ext;
        $local = Storage::disk('local');
        $local->makeDirectory($dir);
        $response = Http::timeout(600)->connectTimeout(20)->sink($local->path($path))->get($url);
        $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if (! $response->successful() || ! $local->exists($path) || ($type === 'text/html' && $ext !== 'html' && $ext !== 'htm')) {
            $local->delete($path);
            abort(502, 'Битрикс24 не отдал файл');
        }
        $full = $local->path($path);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($full) ?: 'application/octet-stream';
        $update = ['path' => $path, 'mime' => Str::limit($mime, 128, ''), 'size' => (int) $local->size($path)];
        if ($file instanceof MessageFile && in_array($mime, MessageFile::IMAGES, true) && ($dims = @getimagesize($full))) {
            $update += ['width' => $dims[0], 'height' => $dims[1]];
        }
        $file->forceFill($update)->save();
    }

    /** Тип файла по расширению — пока сам файл не скачан. */
    public static function guessMime(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $ext !== '' ? (\Symfony\Component\Mime\MimeTypes::getDefault()->getMimeTypes($ext)[0] ?? 'application/octet-stream') : 'application/octet-stream';
    }
}
