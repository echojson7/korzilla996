<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Access;
use App\Support\Documents\Docx;
use App\Support\Documents\Numerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Настройки документов (право documents.templates): шаблоны DOCX, нумераторы
 * и свои компании — от чьего имени выходят документы (ООО, ИП), с печатью
 * и подписью директора.
 */
class DocSettingsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->me($request);
        $used = DB::table('crm_documents')->whereNotNull('template_id')->selectRaw('template_id, count(*) as c')->groupBy('template_id')->pluck('c', 'template_id');

        return response()->json(['data' => [
            'templates' => DB::table('doc_templates')->orderByDesc('active')->orderBy('sort')->orderBy('name')->get()->map(fn ($one) => [
                'id' => (int) $one->id, 'name' => $one->name, 'kind' => $one->kind, 'numeratorId' => $one->numerator_id ? (int) $one->numerator_id : null,
                'myCompanyId' => $one->my_company_id ? (int) $one->my_company_id : null, 'active' => (bool) $one->active, 'withStamps' => (bool) $one->with_stamps,
                'file' => $one->path ? ['name' => $one->file_name, 'size' => (int) $one->size] : null, 'fromBitrix' => (bool) $one->external_id,
                'used' => (int) ($used[$one->id] ?? 0), 'sort' => (int) $one->sort,
            ])->values(),
            'numerators' => DB::table('doc_numerators')->orderBy('name')->get()->map(fn ($one) => [
                'id' => (int) $one->id, 'name' => $one->name, 'template' => $one->template, 'prefix' => $one->prefix, 'start' => (int) $one->start,
                'step' => (int) $one->step, 'length' => (int) $one->length, 'periodic' => $one->periodic, 'next' => (int) $one->next, 'preview' => Numerator::peek((int) $one->id),
            ])->values(),
            'myCompanies' => DB::table('crm_companies')->where('is_mine', true)->orderBy('title')->get()->map(fn ($one) => [
                'id' => (int) $one->id, 'title' => $one->title, 'paymentLabel' => $one->payment_label, 'stamp' => (bool) $one->stamp_path, 'sign' => (bool) $one->sign_path,
                'requisites' => RequisiteController::listOf('company', (int) $one->id),
            ])->values(),
            'kinds' => Numerator::KINDS,
        ]]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $me = $this->me($request);
        $data = $this->templateData($request, true);
        $id = DB::table('doc_templates')->insertGetId($data + ['creator_id' => $me->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->file($request, $id);

        return $this->index($request);
    }

    /** Правка шаблона; новый файл — в поле file (запрос multipart, POST). */
    public function updateTemplate(Request $request, int $template): JsonResponse
    {
        $this->me($request);
        abort_unless(DB::table('doc_templates')->where('id', $template)->exists(), 404, 'Шаблона нет');
        DB::table('doc_templates')->where('id', $template)->update($this->templateData($request, false) + ['updated_at' => now()]);
        $this->file($request, $template);

        return $this->index($request);
    }

    public function destroyTemplate(Request $request, int $template): JsonResponse
    {
        $this->me($request);
        $one = DB::table('doc_templates')->find($template);
        abort_unless($one, 404, 'Шаблона нет');
        if (DB::table('crm_documents')->where('template_id', $template)->exists()) {
            /* По шаблону уже есть документы — только выключаем. */
            DB::table('doc_templates')->where('id', $template)->update(['active' => false, 'updated_at' => now()]);
        } else {
            $one->path && Storage::disk('local')->delete($one->path);
            DB::table('doc_templates')->where('id', $template)->delete();
        }

        return $this->index($request);
    }

    public function templateFile(Request $request, int $template): Response
    {
        $this->me($request);
        $one = DB::table('doc_templates')->find($template);
        abort_unless($one && $one->path && Storage::disk('local')->exists($one->path), 404, 'Файла нет');

        return Storage::disk('local')->download($one->path, $one->file_name ?: 'Шаблон.docx');
    }

    /** Подстановки шаблона — чтобы видеть, что в нём заполнится. */
    public function placeholders(Request $request, int $template): JsonResponse
    {
        $this->me($request);
        $one = DB::table('doc_templates')->find($template);
        abort_unless($one && $one->path && Storage::disk('local')->exists($one->path), 404, 'Файла нет');

        return response()->json(['data' => Docx::placeholders(Storage::disk('local')->path($one->path))]);
    }

    public function storeNumerator(Request $request): JsonResponse
    {
        $this->me($request);
        $data = $this->numeratorData($request);
        DB::table('doc_numerators')->insert($data + ['next' => $data['start'] ?? 1, 'period' => Numerator::periodKey($data['periodic'] ?? null), 'created_at' => now(), 'updated_at' => now()]);

        return $this->index($request);
    }

    public function updateNumerator(Request $request, int $numerator): JsonResponse
    {
        $this->me($request);
        abort_unless(DB::table('doc_numerators')->where('id', $numerator)->exists(), 404, 'Нумератора нет');
        $data = $this->numeratorData($request);
        if ($request->has('next')) {
            $data['next'] = max(0, (int) $request->input('next'));
            $data['period'] = Numerator::periodKey($data['periodic'] ?? DB::table('doc_numerators')->where('id', $numerator)->value('periodic'));
        }
        DB::table('doc_numerators')->where('id', $numerator)->update($data + ['updated_at' => now()]);

        return $this->index($request);
    }

    public function destroyNumerator(Request $request, int $numerator): JsonResponse
    {
        $this->me($request);
        DB::table('doc_numerators')->where('id', $numerator)->delete();

        return $this->index($request);
    }

    /** Своя компания: отметить/снять, подпись «Способа оплаты», печать и подпись (картинки). */
    public function updateMine(Request $request, int $company): JsonResponse
    {
        $this->me($request);
        $one = DB::table('crm_companies')->find($company);
        abort_unless($one, 404, 'Компании нет');
        $request->validate([
            'is_mine' => ['sometimes', 'boolean'], 'payment_label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'stamp' => ['sometimes', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'], 'sign' => ['sometimes', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'remove' => ['sometimes', 'in:stamp,sign'],
        ]);
        $values = [];
        if ($request->has('is_mine')) {
            $values['is_mine'] = $request->boolean('is_mine');
        }
        if ($request->has('payment_label')) {
            $values['payment_label'] = trim((string) $request->input('payment_label')) ?: null;
        }
        $disk = Storage::disk('local');
        foreach (['stamp', 'sign'] as $kind) {
            if ($request->hasFile($kind)) {
                $path = $request->file($kind)->storeAs('doc-stamps', $company.'-'.$kind.'-'.time().'.'.$request->file($kind)->extension(), 'local');
                $one->{$kind.'_path'} && $disk->delete($one->{$kind.'_path'});
                $values[$kind.'_path'] = $path;
            }
        }
        if ($request->input('remove')) {
            $column = $request->input('remove').'_path';
            $one->{$column} && $disk->delete($one->{$column});
            $values[$column] = null;
        }
        if ($values) {
            DB::table('crm_companies')->where('id', $company)->update($values);
        }

        return $this->index($request);
    }

    public function stamp(Request $request, int $company, string $kind): Response
    {
        $this->me($request);
        abort_unless(in_array($kind, ['stamp', 'sign'], true), 404);
        $path = DB::table('crm_companies')->where('id', $company)->value($kind.'_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404, 'Картинки нет');

        return Storage::disk('local')->response($path);
    }

    /* ---------- Внутреннее ---------- */

    private function templateData(Request $request, bool $new): array
    {
        $data = $request->validate([
            'name' => [$new ? 'required' : 'sometimes', 'string', 'max:250'],
            'kind' => ['sometimes', 'in:'.implode(',', array_keys(Numerator::KINDS))],
            'numerator_id' => ['sometimes', 'nullable', 'integer', 'exists:doc_numerators,id'],
            'my_company_id' => ['sometimes', 'nullable', 'integer'],
            'active' => ['sometimes', 'boolean'], 'with_stamps' => ['sometimes', 'boolean'], 'sort' => ['sometimes', 'integer'],
            'file' => [$new ? 'required' : 'sometimes', 'file', 'max:20480'],
        ]);
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            abort_unless(strtolower($file->getClientOriginalExtension()) === 'docx' && str_starts_with((string) file_get_contents($file->getRealPath(), false, null, 0, 2), 'PK'), 422, 'Нужен файл Word (.docx)');
        }
        $out = [];
        foreach (['name', 'kind', 'numerator_id', 'my_company_id', 'sort'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }
        foreach (['active', 'with_stamps'] as $key) {
            if ($request->has($key)) {
                $out[$key] = $request->boolean($key);
            }
        }
        if (! empty($out['my_company_id'])) {
            abort_unless(DB::table('crm_companies')->where('id', $out['my_company_id'])->where('is_mine', true)->exists(), 422, 'Это не своя компания');
        }
        if ($new) {
            $out['kind'] ??= Numerator::kindOf($out['name']);
        }

        return $out;
    }

    private function file(Request $request, int $id): void
    {
        if (! $request->hasFile('file')) {
            return;
        }
        $file = $request->file('file');
        $path = "doc-templates/{$id}.docx";
        Storage::disk('local')->put($path, (string) file_get_contents($file->getRealPath()));
        DB::table('doc_templates')->where('id', $id)->update(['path' => $path, 'file_name' => mb_substr($file->getClientOriginalName(), 0, 250), 'size' => $file->getSize(), 'updated_at' => now()]);
    }

    private function numeratorData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'template' => ['sometimes', 'required', 'string', 'max:200', 'regex:/\{NUMBER\}/'],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:40'],
            'start' => ['sometimes', 'integer', 'min:0'], 'step' => ['sometimes', 'integer', 'min:1'], 'length' => ['sometimes', 'integer', 'min:0', 'max:12'],
            'periodic' => ['sometimes', 'nullable', 'in:day,month,year'],
        ], ['template.regex' => 'В шаблоне номера нужен {NUMBER}']);

        return $data;
    }

    private function me(Request $request): User
    {
        /** @var User|null $me */
        $me = $request->user();
        abort_unless($me && $me->is_active, 401);
        abort_unless(Access::allows($me, 'documents', 'templates'), 403, 'Нет права настраивать документы');

        return $me;
    }
}
