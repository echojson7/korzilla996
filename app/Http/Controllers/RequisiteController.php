<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Реквизиты компании или контакта, как в Битрикс24: несколько наборов
 * (Организация, ИП, Физ. лицо), у каждого — банковские счета. Основной
 * набор подставляется в документы по умолчанию. Видеть — как саму
 * компанию; менять — кто может менять сделки клиента (crm.edit по его
 * ответственному), реквизиты своих компаний — право documents.templates.
 */
class RequisiteController extends Controller
{
    public const PRESETS = ['company' => 'Организация', 'ip' => 'ИП', 'person' => 'Физ. лицо'];

    private const TEXT = [
        'name' => 250, 'company_name' => 250, 'company_full_name' => 500, 'inn' => 20, 'kpp' => 20, 'ogrn' => 20, 'ogrnip' => 20, 'okpo' => 20,
        'director' => 250, 'director_post' => 250, 'basis' => 250, 'accountant' => 250, 'last_name' => 100, 'first_name' => 100, 'second_name' => 100,
        'address_legal' => 500, 'address_actual' => 500,
    ];

    private const BANK = ['name' => 250, 'bank_name' => 250, 'bank_address' => 500, 'bik' => 20, 'account' => 40, 'cor_account' => 40, 'swift' => 20, 'comments' => 500];

    public function index(Request $request): JsonResponse
    {
        $me = $this->me($request);
        [$type, $id, $owner] = $this->owner($request->input('entity'), (int) $request->input('id'));
        $this->see($me, $owner);

        return response()->json(['data' => [
            'rows' => self::listOf($type, $id),
            'fields' => DB::table('crm_fields')->where('entity', 'requisite')->where('active', true)->orderBy('sort')->orderBy('id')->get(['code', 'title', 'type'])
                ->map(fn ($f) => ['code' => $f->code, 'title' => $f->title, 'type' => $f->type])->values(),
            'presets' => self::PRESETS,
            'canEdit' => $this->editable($me, $type, $owner),
        ]]);
    }

    public static function listOf(string $type, int $id): array
    {
        $rows = DB::table('crm_requisites')->where('entity_type', $type)->where('entity_id', $id)->orderByDesc('is_default')->orderBy('sort')->orderBy('id')->get();
        $banks = DB::table('crm_bank_details')->whereIn('requisite_id', $rows->pluck('id'))->orderBy('sort')->orderBy('id')->get()->groupBy('requisite_id');

        return $rows->map(fn ($one) => [
            'id' => (int) $one->id, 'preset' => $one->preset, 'isDefault' => (bool) $one->is_default,
            ...collect(self::TEXT)->mapWithKeys(fn ($max, $key) => [lcfirst(str_replace('_', '', ucwords($key, '_'))) => $one->{$key}])->all(),
            'fields' => json_decode((string) $one->fields, true) ?: (object) [],
            'banks' => ($banks[$one->id] ?? collect())->map(fn ($b) => ['id' => (int) $b->id, ...collect(self::BANK)->mapWithKeys(fn ($max, $key) => [lcfirst(str_replace('_', '', ucwords($key, '_'))) => $b->{$key}])->all()])->values()->all(),
        ])->values()->all();
    }

    public function store(Request $request): JsonResponse
    {
        $me = $this->me($request);
        [$type, $id, $owner] = $this->owner($request->input('entity'), (int) $request->input('id'));
        abort_unless($this->editable($me, $type, $owner), 403, 'Нет права менять реквизиты');
        $values = $this->values($request);
        $first = ! DB::table('crm_requisites')->where('entity_type', $type)->where('entity_id', $id)->exists();
        DB::table('crm_requisites')->insert($values + ['entity_type' => $type, 'entity_id' => $id, 'is_default' => $first, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => self::listOf($type, $id)], 201);
    }

    public function update(Request $request, int $requisite): JsonResponse
    {
        $me = $this->me($request);
        $one = $this->requisite($me, $requisite);
        $values = $this->values($request, true);
        DB::transaction(function () use ($one, $values, $request) {
            if ($request->boolean('is_default')) {
                DB::table('crm_requisites')->where('entity_type', $one->entity_type)->where('entity_id', $one->entity_id)->update(['is_default' => false]);
                $values['is_default'] = true;
            }
            DB::table('crm_requisites')->where('id', $one->id)->update($values + ['updated_at' => now()]);
        });

        return response()->json(['data' => self::listOf($one->entity_type, (int) $one->entity_id)]);
    }

    public function destroy(Request $request, int $requisite): JsonResponse
    {
        $me = $this->me($request);
        $one = $this->requisite($me, $requisite);
        DB::transaction(function () use ($one) {
            DB::table('crm_requisites')->where('id', $one->id)->delete();
            if ($one->is_default) {
                $next = DB::table('crm_requisites')->where('entity_type', $one->entity_type)->where('entity_id', $one->entity_id)->orderBy('sort')->orderBy('id')->value('id');
                $next && DB::table('crm_requisites')->where('id', $next)->update(['is_default' => true]);
            }
        });

        return response()->json(['data' => self::listOf($one->entity_type, (int) $one->entity_id)]);
    }

    public function storeBank(Request $request, int $requisite): JsonResponse
    {
        $me = $this->me($request);
        $one = $this->requisite($me, $requisite);
        DB::table('crm_bank_details')->insert($this->bankValues($request) + ['requisite_id' => $one->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => self::listOf($one->entity_type, (int) $one->entity_id)], 201);
    }

    public function updateBank(Request $request, int $bank): JsonResponse
    {
        $me = $this->me($request);
        $row = DB::table('crm_bank_details')->find($bank);
        abort_unless($row, 404, 'Счёта нет');
        $one = $this->requisite($me, (int) $row->requisite_id);
        DB::table('crm_bank_details')->where('id', $bank)->update($this->bankValues($request, true) + ['updated_at' => now()]);

        return response()->json(['data' => self::listOf($one->entity_type, (int) $one->entity_id)]);
    }

    public function destroyBank(Request $request, int $bank): JsonResponse
    {
        $me = $this->me($request);
        $row = DB::table('crm_bank_details')->find($bank);
        abort_unless($row, 404, 'Счёта нет');
        $one = $this->requisite($me, (int) $row->requisite_id);
        DB::table('crm_bank_details')->where('id', $bank)->delete();

        return response()->json(['data' => self::listOf($one->entity_type, (int) $one->entity_id)]);
    }

    /* ---------- Внутреннее ---------- */

    private function values(Request $request, bool $partial = false): array
    {
        $rules = ['preset' => [$partial ? 'sometimes' : 'nullable', 'in:company,ip,person'], 'fields' => ['sometimes', 'array'], 'inn' => ['sometimes', 'nullable', 'regex:/^\d{10}(\d{2})?$/']];
        foreach (self::TEXT as $key => $max) {
            $rules[$key] ??= ['sometimes', 'nullable', 'string', 'max:'.$max];
        }
        $data = $request->validate($rules, ['inn.regex' => 'ИНН — 10 цифр у организации или 12 у ИП и физ. лица']);
        $out = [];
        foreach (self::TEXT as $key => $max) {
            if (array_key_exists($key, $data)) {
                $value = trim((string) $data[$key]);
                $out[$key] = $value === '' ? null : $value;
            }
        }
        if (isset($data['preset'])) {
            $out['preset'] = $data['preset'];
        } elseif (! $partial) {
            $out['preset'] = 'company';
        }
        if (array_key_exists('fields', $data)) {
            $codes = DB::table('crm_fields')->where('entity', 'requisite')->pluck('code')->all();
            $fields = [];
            foreach ($data['fields'] as $code => $value) {
                if (in_array($code, $codes, true) || str_starts_with((string) $code, 'rq_')) {
                    if ($value !== null && $value !== '') {
                        $fields[$code] = is_scalar($value) ? (string) $value : $value;
                    }
                }
            }
            $out['fields'] = $fields ? json_encode($fields, JSON_UNESCAPED_UNICODE) : null;
        }
        if (! $partial) {
            $out['name'] ??= $out['company_name'] ?? self::PRESETS[$out['preset']];
        }

        return $out;
    }

    private function bankValues(Request $request, bool $partial = false): array
    {
        $rules = ['bik' => ['sometimes', 'nullable', 'regex:/^\d{9}$/'], 'account' => ['sometimes', 'nullable', 'regex:/^\d{20}$/'], 'cor_account' => ['sometimes', 'nullable', 'regex:/^\d{20}$/']];
        foreach (self::BANK as $key => $max) {
            $rules[$key] ??= ['sometimes', 'nullable', 'string', 'max:'.$max];
        }
        $data = $request->validate($rules, ['bik.regex' => 'БИК — 9 цифр', 'account.regex' => 'Расчётный счёт — 20 цифр', 'cor_account.regex' => 'Корр. счёт — 20 цифр']);
        $out = [];
        foreach (self::BANK as $key => $max) {
            if (array_key_exists($key, $data)) {
                $value = trim((string) $data[$key]);
                $out[$key] = $value === '' ? null : $value;
            }
        }
        if (! $partial) {
            $out['name'] ??= $out['bank_name'] ?? 'Банковские реквизиты';
        }

        return $out;
    }

    private function requisite(User $me, int $id): object
    {
        $one = DB::table('crm_requisites')->find($id);
        abort_unless($one, 404, 'Реквизитов нет');
        [, , $owner] = $this->owner($one->entity_type, (int) $one->entity_id);
        abort_unless($this->editable($me, $one->entity_type, $owner), 403, 'Нет права менять реквизиты');

        return $one;
    }

    /** @return array{0: string, 1: int, 2: object} */
    private function owner(mixed $type, int $id): array
    {
        abort_unless(in_array($type, ['company', 'contact'], true), 422, 'Чьи реквизиты: company или contact');
        $owner = DB::table($type === 'company' ? 'crm_companies' : 'crm_contacts')->find($id);
        abort_unless($owner, 404, $type === 'company' ? 'Компании нет' : 'Контакта нет');

        return [$type, $id, $owner];
    }

    private function see(User $me, object $owner): void
    {
        if (! empty($owner->is_mine)) {
            return;
        }
        abort_unless($this->level($me, 'view', $owner), 403, 'Нет доступа');
    }

    private function editable(User $me, string $type, object $owner): bool
    {
        if ($type === 'company' && ! empty($owner->is_mine)) {
            return Access::allows($me, 'documents', 'templates');
        }

        return $this->level($me, 'edit', $owner);
    }

    private function level(User $me, string $action, object $owner): bool
    {
        $owners = array_values(array_filter([(int) $owner->responsible_id, (int) $owner->creator_id]));

        return match (Access::level($me, 'crm', $action)) {
            'all' => true,
            'dept' => (bool) array_intersect($owners, Access::colleagues($me)),
            'own' => in_array($me->id, $owners, true),
            default => false,
        };
    }

    private function me(Request $request): User
    {
        /** @var User|null $me */
        $me = $request->user();
        abort_unless($me && $me->is_active, 401);
        abort_unless(Access::allows($me, 'crm', 'view'), 403, 'Нет доступа к CRM');

        return $me;
    }
}
