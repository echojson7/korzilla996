<?php

namespace App\Http\Controllers;

use App\Models\DiskLink;
use App\Models\DiskObject;
use App\Models\DiskVersion;
use App\Support\Disk;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Внешняя ссылка Диска без входа в портал: /s/{token}. Файл — карточка
 * с кнопкой «Скачать» (картинка — с превью), папка — список с переходом
 * по вложенным папкам. Пароль спрашивается один раз за сессию.
 */
class DiskPublicController extends Controller
{
    public function show(Request $request, string $token, ?int $object = null)
    {
        $link = $this->link($token);
        $root = DiskObject::query()->findOrFail($link->object_id);
        if ($link->password !== null && ! $request->session()->get('disk-link-'.$link->id)) {
            return $this->page($root->name, $this->passwordForm($token, false));
        }
        $current = $this->inside($root, $object);
        if (! $current->isFolder()) {
            return $this->page($current->name, $this->fileCard($token, $current));
        }
        $items = DiskObject::query()->where('parent_id', $current->id)->whereNull('deleted_at')->orderByRaw("type = 'file'")->orderBy('search')->limit(3000)->get();
        $rows = '';
        foreach ($items as $one) {
            $href = e(url("s/{$token}/".$one->id));
            $icon = $one->isFolder() ? '📁' : '📄';
            $size = $one->isFolder() ? '' : $this->size((int) $one->size);
            $rows .= "<a class=\"row\" href=\"{$href}\"><span>{$icon}</span><span class=\"name\">".e($one->name)."</span><span class=\"muted\">{$size}</span></a>";
        }
        $up = $current->id !== $root->id ? '<a class="back" href="'.e(url("s/{$token}".((int) $current->parent_id !== $root->id ? '/'.$current->parent_id : ''))).'">← Назад</a>' : '';
        $zip = '<a class="button" href="'.e(url("s/{$token}/".$current->id.'/download')).'">Скачать папку (ZIP)</a>';
        $body = $up.'<h1>📁 '.e($current->name).'</h1>'.$zip.'<div class="list">'.($rows ?: '<p class="muted">Папка пуста</p>').'</div>';

        return $this->page($current->name, $body);
    }

    public function unlock(Request $request, string $token)
    {
        $link = $this->link($token);
        if ($link->password !== null && ! Hash::check((string) $request->input('password'), $link->password)) {
            return $this->page('Пароль', $this->passwordForm($token, true));
        }
        $request->session()->put('disk-link-'.$link->id, true);

        return redirect()->to(url('s/'.$token));
    }

    public function download(Request $request, string $token, ?int $object = null)
    {
        $link = $this->link($token);
        abort_if($link->password !== null && ! $request->session()->get('disk-link-'.$link->id), 403);
        $current = $this->inside(DiskObject::query()->findOrFail($link->object_id), $object);
        DiskLink::query()->whereKey($link->id)->increment('downloads');
        if ($current->isFolder()) {
            return app(DiskController::class)->zip($current);
        }
        $version = Disk::ensureContent(DiskVersion::query()->findOrFail($current->version_id));

        return DiskController::send($version->path, $current->name, (string) $version->mime, $request->boolean('view'));
    }

    private function link(string $token): DiskLink
    {
        $link = DiskLink::query()->where('token', $token)->first();
        abort_unless($link && (! $link->expires_at || $link->expires_at->isFuture()), 404, 'Ссылка не действует');
        $object = DiskObject::query()->find($link->object_id);
        abort_unless($object && ! $object->deleted_at, 404, 'Файл удалён');

        return $link;
    }

    /** Объект внутри открытой по ссылке папки (или она сама). */
    private function inside(DiskObject $root, ?int $id): DiskObject
    {
        if (! $id || $id === $root->id) {
            return $root;
        }
        $object = DiskObject::query()->whereNull('deleted_at')->findOrFail($id);
        abort_unless($root->isFolder() && in_array($root->id, $object->ancestorIds(), true), 404);

        return $object;
    }

    private function fileCard(string $token, DiskObject $file): string
    {
        $base = url("s/{$token}".($file->id ? '/'.$file->id : ''));
        $img = preg_match('~^image/(jpeg|png|gif|webp|avif)~', (string) $file->mime) ? '<img src="'.e($base.'/download?view=1').'" alt="">' : '';

        return '<h1>📄 '.e($file->name).'</h1><p class="muted">'.$this->size((int) $file->size).'</p>'.$img
            .'<p><a class="button" href="'.e($base.'/download').'">Скачать</a>'
            .(preg_match('~^(application/pdf|video/|audio/|image/)~', (string) $file->mime) ? ' <a class="button light" href="'.e($base.'/download?view=1').'" target="_blank" rel="noopener">Открыть</a>' : '').'</p>';
    }

    private function passwordForm(string $token, bool $wrong): string
    {
        return '<h1>🔒 Файл защищён паролем</h1>'.($wrong ? '<p class="error">Неверный пароль</p>' : '')
            .'<form method="post" action="'.e(url('s/'.$token)).'"><input type="hidden" name="_token" value="'.e(csrf_token()).'">'
            .'<input type="password" name="password" placeholder="Пароль" autofocus required> <button class="button">Открыть</button></form>';
    }

    private function size(int $bytes): string
    {
        $units = ['Б', 'КБ', 'МБ', 'ГБ'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < 3) {
            $value /= 1024;
            $i++;
        }

        return ($i ? number_format($value, 1, ',', ' ') : (string) $bytes).' '.$units[$i];
    }

    private function page(string $title, string $body)
    {
        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            .'<title>'.e($title).' — Диск</title><style>'
            .'body{margin:0;font:15px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#eef1f5;color:#1f2430}'
            .'main{max-width:760px;margin:40px auto;background:#fff;border-radius:18px;padding:28px;box-shadow:0 6px 30px rgba(20,30,60,.08)}'
            .'h1{font-size:20px;margin:0 0 6px;word-break:break-word}.muted{color:#7a8190}.error{color:#c0392b}'
            .'.button{display:inline-block;background:#2f6fed;color:#fff;border:0;border-radius:12px;padding:9px 16px;text-decoration:none;font:inherit;cursor:pointer;margin:8px 0}'
            .'.button.light{background:#e8eefc;color:#2f6fed}.list{margin-top:10px;border-top:1px solid #eceef2}'
            .'.row{display:flex;gap:10px;padding:9px 4px;border-bottom:1px solid #eceef2;color:inherit;text-decoration:none}.row:hover{background:#f6f8fb}.name{flex:1;word-break:break-word}'
            .'.back{display:inline-block;margin-bottom:10px;color:#2f6fed;text-decoration:none}img{max-width:100%;border-radius:12px;margin:10px 0;display:block}'
            .'input{font:inherit;padding:8px 12px;border:1px solid #d5d9e0;border-radius:10px}'
            .'</style></head><body><main>'.$body.'</main></body></html>';

        return response($html)->header('Content-Type', 'text/html; charset=utf-8')->header('X-Robots-Tag', 'noindex')->header('Referrer-Policy', 'no-referrer');
    }
}
