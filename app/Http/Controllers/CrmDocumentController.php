<?php

namespace App\Http\Controllers;

use App\Models\CrmDeal;
use App\Models\User;
use App\Support\Access;
use App\Support\DealAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Документы CRM (из шаблонов Битрикс24): список для карточки и файл. */
class CrmDocumentController extends Controller
{
    public static function of(string $type, int $id): array
    {
        return DB::table('crm_documents')->where('owner_type', $type)->where('owner_id', $id)->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()
            ->map(fn ($one) => DocumentController::rowOf($one))->all();
    }

    public function file(Request $request, int $document): Response
    {
        /** @var User|null $me */
        $me = $request->user();
        abort_unless($me && $me->is_active, 401);
        abort_unless(Access::allows($me, 'crm', 'view'), 403, 'Нет доступа к CRM');
        $one = DB::table('crm_documents')->where('id', $document)->first();
        abort_unless($one, 404, 'Документа нет');
        if ($one->template_id && $one->path && str_ends_with($one->path, '.docx') && $request->input('format') !== 'docx') {
            /* PDF не собрался при создании (не было LibreOffice Writer) — пробуем сейчас. */
            $pdf = \App\Support\Documents\Generator::pdf(Storage::disk('local')->path($one->path));
            if ($pdf) {
                $path = preg_replace('~\.docx$~', '.pdf', $one->path);
                DB::table('crm_documents')->where('id', $one->id)->update(['path' => $path, 'docx_path' => $one->path, 'file_name' => preg_replace('~\.docx$~', '.pdf', (string) $one->file_name), 'mime' => 'application/pdf', 'size' => filesize($pdf)]);
                $one = DB::table('crm_documents')->where('id', $document)->first();
            }
        }
        $path = $request->input('format') === 'docx' && $one->docx_path ? $one->docx_path : $one->path;
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'Файла нет');
        if ($one->owner_type === 'deal') {
            $deal = CrmDeal::query()->find($one->owner_id);
            abort_unless($deal && (DealAccess::can($me, 'view', $deal) || Access::allows($me, 'documents', 'approve')), 403, 'Нет доступа к сделке');
        } else {
            abort_unless(Access::level($me, 'crm', 'view') === 'all', 403, 'Нет доступа');
        }
        $docx = $path !== $one->path;
        $mime = $docx ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : ($one->mime ?: 'application/octet-stream');
        $name = $docx ? preg_replace('~\.pdf$~', '', (string) $one->file_name).'.docx' : $one->file_name;
        $inline = $mime === 'application/pdf' && ! $request->boolean('download');

        return Storage::disk('local')->response($path, $name, ['Content-Type' => $mime], $inline ? 'inline' : 'attachment');
    }
}
