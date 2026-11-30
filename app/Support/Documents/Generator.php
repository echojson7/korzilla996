<?php

namespace App\Support\Documents;

use App\Models\CrmDeal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Документ по сделке из шаблона: номер из нумератора, подстановки
 * (App\Support\Documents\Values), DOCX → PDF через LibreOffice. Оба файла —
 * в storage/app/private/crm-documents, запись — в crm_documents. Запись в
 * базе — короткими транзакциями: файл собирается вне их.
 */
class Generator
{
    public static function create(CrmDeal $deal, object $template, ?object $myCompany, ?object $requisite, ?object $bank, User $me, bool $stamps): int
    {
        $disk = Storage::disk('local');
        abort_unless($template->path && $disk->exists($template->path), 422, 'У шаблона нет файла');
        $myRequisite = $myCompany ? Values::defaultRequisite('company', (int) $myCompany->id) : null;
        $myBank = $myRequisite ? DB::table('crm_bank_details')->where('requisite_id', $myRequisite->id)->orderBy('sort')->orderBy('id')->first() : null;
        $taken = $template->numerator_id ? Numerator::take((int) $template->numerator_id) : null;
        $number = $taken[0] ?? '';
        $title = trim(rtrim($template->name, ' №').($number !== '' ? ' № '.$number : ''));
        $now = now();

        $id = DB::table('crm_documents')->insertGetId([
            'title' => mb_substr($title, 0, 250), 'number' => $number !== '' ? mb_substr($number, 0, 100) : null, 'template' => $template->name,
            'template_id' => $template->id, 'kind' => $template->kind, 'owner_type' => 'deal', 'owner_id' => $deal->id,
            'my_company_id' => $myCompany?->id, 'requisite_id' => $requisite?->id, 'creator_id' => $me->id,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $values = new Values($deal, $myCompany, $myRequisite, $myBank, $requisite, $bank, $number, $now, $title, $stamps);
        $dir = 'crm-documents';
        $disk->makeDirectory($dir);
        $docx = $disk->path("{$dir}/{$id}.docx");
        try {
            Docx::render($disk->path($template->path), $docx, fn ($name, $mod) => $values->value($name, $mod), fn ($list) => $values->items($list), fn ($name) => $values->image($name));
            $pdf = self::pdf($docx);
        } catch (Throwable $error) {
            DB::table('crm_documents')->where('id', $id)->delete();
            @unlink($docx);
            $taken && Numerator::giveBack((int) $template->numerator_id, $taken[1]);
            report($error);
            abort(422, 'Документ не собрался: '.$error->getMessage());
        }
        $file = trim(preg_replace('~[\\\\/:*?"<>|]+~', ' ', $title));
        DB::table('crm_documents')->where('id', $id)->update([
            'path' => $pdf ? "{$dir}/{$id}.pdf" : "{$dir}/{$id}.docx",
            'docx_path' => "{$dir}/{$id}.docx",
            'file_name' => mb_substr($file, 0, 240).($pdf ? '.pdf' : '.docx'),
            'mime' => $pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'size' => filesize($pdf ?: $docx),
        ]);
        self::log($id, $me->id, 'created', $number !== '' ? 'Номер '.$number : null);

        return $id;
    }

    /** DOCX → PDF рядом с ним; null — LibreOffice не справился (останется DOCX). */
    public static function pdf(string $docx): ?string
    {
        $dir = dirname($docx);
        $profile = sys_get_temp_dir().'/k996-lo-'.getmypid().'-'.bin2hex(random_bytes(3));
        $result = Process::timeout(90)->env(['HOME' => sys_get_temp_dir()])->run([
            self::office(), '-env:UserInstallation=file://'.$profile, '--headless', '--norestore', '--convert-to', 'pdf', '--outdir', $dir, $docx,
        ]);
        Process::run(['rm', '-rf', $profile]);
        $pdf = preg_replace('~\.docx$~', '.pdf', $docx);
        if (! $result->successful() || ! is_file($pdf)) {
            report(new RuntimeException('LibreOffice: '.mb_substr($result->errorOutput().$result->output(), 0, 500)));

            return null;
        }

        return $pdf;
    }

    private static function office(): string
    {
        foreach (['/usr/bin/soffice', '/bin/soffice', '/usr/lib/libreoffice/program/soffice', '/opt/libreoffice/program/soffice'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        return 'soffice';
    }

    public static function log(int $document, ?int $user, string $action, ?string $text = null): void
    {
        DB::table('crm_document_log')->insert(['document_id' => $document, 'user_id' => $user, 'action' => $action, 'text' => $text !== null ? mb_substr($text, 0, 2000) : null, 'created_at' => now()]);
    }
}
