<?php

namespace App\Support\Robots;

use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmField;
use App\Models\CrmPipeline;
use App\Models\CrmStage;
use App\Models\User;
use App\Support\CrmFields;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Сделка глазами робота: значения для условий (по машинным ключам) и для
 * подстановок в текст ({{Название}}, {{Компания}}, {{uf_crm_…}} или
 * {{Название своего поля}}). Всё грузится лениво и один раз на запуск.
 */
class DealContext
{
    /** Ключи условий: ключ => [название, тип]. Свои поля — их code. */
    public const KEYS = [
        'title' => ['Название', 'string'],
        'amount' => ['Сумма', 'number'],
        'stage_id' => ['Стадия', 'stage'],
        'responsible_id' => ['Ответственный', 'user'],
        'creator_id' => ['Создатель', 'user'],
        'company' => ['Компания', 'string'],
        'contact' => ['Контакт', 'string'],
        'products' => ['Товары (названия)', 'string'],
        'products_count' => ['Количество товаров', 'number'],
        'product' => ['Товар (в роботе «для каждого товара»)', 'string'],
        'company.uf_crm_1720165453661' => ['Компания: заказчик на SEO', 'string'],
        'close_date' => ['Дата завершения', 'date'],
        'comments' => ['Комментарий', 'text'],
    ];

    /** Подстановки: название в {{…}} => как получить. */
    public const PLACEHOLDERS = [
        'ID', 'Название', 'Сумма', 'Валюта', 'Воронка', 'Стадия', 'Ответственный', 'Почта ответственного', 'Создатель',
        'Компания', 'Телефон компании', 'Почта компании', 'Сайт компании', 'Контакт', 'Телефон контакта', 'Почта контакта',
        'Товары', 'Количество товаров', 'Дата завершения', 'Комментарий', 'Ссылка', 'Сегодня',
        'Номер документа', 'Дата документа', 'Ссылка документа', 'Номер договора', 'Дата договора', 'Ссылка договора',
        'Товар', 'Цена товара', 'Количество товара', 'Сумма товара',
    ];

    /**
     * Документы сделки в подстановках: {{Номер договора}}, {{Дата акта}},
     * {{Ссылка листа описи}}… — последний документ этого вида по сделке;
     * «документа» — последний любой. Вид — doc_templates.kind.
     */
    public const DOC_KINDS = [
        'документа' => null, 'договора' => 'contract', 'оферты' => 'offer', 'счёт-оферты' => 'offer', 'счета' => 'invoice', 'счёта' => 'invoice',
        'акта' => 'act', 'листа описи' => 'inventory', 'допсоглашения' => 'agreement', 'допника' => 'agreement', 'кп' => 'quote',
    ];

    /** Текущий товар сделки, когда робот работает «для каждого товара». */
    public ?object $productRow = null;

    private ?Collection $fields = null;

    private ?CrmCompany $companyRecord = null;

    private ?CrmContact $contactRecord = null;

    private ?array $productRows = null;

    private bool $loaded = false;

    public function __construct(public CrmDeal $deal) {}

    public function fields(): Collection
    {
        return $this->fields ??= CrmField::query()->where('entity', 'deal')->get()->keyBy('code');
    }

    public function field(string $code): ?CrmField
    {
        return $this->fields()->get($code);
    }

    /** Свежая сделка после правки роботом. */
    public function refresh(): void
    {
        $this->deal->refresh();
        $this->loaded = false;
        $this->productRows = null;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        $this->companyRecord = $this->deal->company_id ? CrmCompany::query()->find($this->deal->company_id) : null;
        $this->contactRecord = $this->deal->contact_id ? CrmContact::query()->find($this->deal->contact_id) : null;
    }

    private function products(): array
    {
        return $this->productRows ??= DB::table('crm_product_rows')->where('owner_type', 'deal')->where('owner_id', $this->deal->id)
            ->orderBy('sort')->orderBy('id')->pluck('name')->map(fn ($name) => (string) $name)->all();
    }

    private static function money(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** Строки товаров сделки целиком (для «каждого товара»). */
    public function productRows(): array
    {
        return DB::table('crm_product_rows')->where('owner_type', 'deal')->where('owner_id', $this->deal->id)->orderBy('sort')->orderBy('id')->get()->all();
    }

    /** Значение для условия: число, строка, id или массив id. */
    public function value(string $key): mixed
    {
        $deal = $this->deal;
        $this->load();

        return match ($key) {
            'title' => $deal->title,
            'amount' => (float) $deal->amount,
            'stage_id' => (int) $deal->stage_id,
            'pipeline_id' => (int) $deal->pipeline_id,
            'responsible_id' => $deal->responsible_id ? (int) $deal->responsible_id : null,
            'creator_id' => $deal->creator_id ? (int) $deal->creator_id : null,
            'company' => $this->companyRecord?->title ?? $deal->company,
            'contact' => $this->contactRecord?->name ?? $deal->contact,
            'products' => implode("\n", $this->products()),
            'products_count' => count($this->products()),
            'product' => $this->productRow?->name,
            'close_date' => $deal->close_date?->toDateString(),
            'comments' => $deal->comments,
            default => str_starts_with($key, 'company.') ? $this->companyField(substr($key, 8)) : (($deal->fields ?? [])[$key] ?? null),
        };
    }

    /** Поле компании сделки (UF_* из Битрикс24 лежат в fields как есть). */
    private function companyField(string $code): mixed
    {
        $fields = $this->companyRecord?->fields ?? [];

        return $fields[$code] ?? $fields[strtoupper($code)] ?? $fields[strtolower($code)] ?? null;
    }

    /** Последний документ сделки (вида $kind или любой). */
    public function document(?string $kind): ?object
    {
        $query = DB::table('crm_documents')->where('owner_type', 'deal')->where('owner_id', $this->deal->id);
        if ($kind) {
            $query->where('kind', $kind);
        }

        return $query->orderByDesc('id')->first();
    }

    private function documentText(string $key): ?string
    {
        if (! preg_match('/^(номер|дата|ссылка)\s+(.+)$/u', str_replace('ё', 'е', $key), $m)) {
            return null;
        }
        $kinds = [];
        foreach (self::DOC_KINDS as $name => $kind) {
            $kinds[str_replace('ё', 'е', $name)] = $kind;
        }
        if (! array_key_exists($m[2], $kinds)) {
            return null;
        }
        $doc = $this->document($kinds[$m[2]]);
        if (! $doc) {
            return '';
        }

        return match ($m[1]) {
            'номер' => (string) ($doc->number ?: $doc->id),
            'дата' => \Illuminate\Support\Carbon::parse($doc->created_at)->format('d.m.Y'),
            default => rtrim((string) config('app.url'), '/').'/index.php/api/crm/documents/'.$doc->id.'/file',
        };
    }

    /** Текст для {{ключ}}; null — ключ неизвестен. */
    public function text(string $key): ?string
    {
        $deal = $this->deal;
        $this->load();
        $key = trim($key);
        $first = fn ($list) => is_array($list) && $list ? (string) (is_array($list[0]) ? ($list[0]['value'] ?? $list[0]['VALUE'] ?? reset($list[0])) : $list[0]) : '';

        $core = match (mb_strtolower($key)) {
            'id' => (string) $deal->id,
            'название' => $deal->title,
            'сумма' => rtrim(rtrim(number_format((float) $deal->amount, 2, '.', ''), '0'), '.'),
            'валюта' => $deal->currency,
            'воронка' => (string) CrmPipeline::query()->whereKey($deal->pipeline_id)->value('title'),
            'стадия' => (string) CrmStage::query()->whereKey($deal->stage_id)->value('title'),
            'ответственный' => (string) User::query()->whereKey($deal->responsible_id)->value('name'),
            'почта ответственного' => (string) User::query()->whereKey($deal->responsible_id)->value('email'),
            'создатель' => (string) User::query()->whereKey($deal->creator_id)->value('name'),
            'компания' => (string) ($this->companyRecord?->title ?? $deal->company),
            'телефон компании' => $first($this->companyRecord?->phones),
            'почта компании' => $first($this->companyRecord?->emails),
            'сайт компании' => $first($this->companyRecord?->webs),
            'контакт' => (string) ($this->contactRecord?->name ?? $deal->contact),
            'телефон контакта' => $first($this->contactRecord?->phones),
            'почта контакта' => $first($this->contactRecord?->emails),
            'товары' => implode(', ', $this->products()),
            'количество товаров' => (string) count($this->products()),
            'дата завершения' => $deal->close_date?->format('d.m.Y') ?? '',
            'комментарий' => (string) $deal->comments,
            'ссылка' => rtrim((string) config('app.url'), '/').'/portal/#/deals?open='.$deal->id,
            'сегодня' => now()->format('d.m.Y'),
            'товар' => (string) ($this->productRow?->name ?? ''),
            'цена товара' => $this->productRow ? self::money((float) $this->productRow->price) : '',
            'количество товара' => $this->productRow ? self::money((float) $this->productRow->quantity) : '',
            'сумма товара' => $this->productRow ? self::money((float) $this->productRow->price * (float) $this->productRow->quantity - (float) $this->productRow->discount_sum) : '',
            default => $this->documentText(mb_strtolower($key)),
        };
        if ($core !== null) {
            return $core;
        }
        $field = $this->field(mb_strtolower($key)) ?? $this->fields()->first(fn (CrmField $one) => mb_strtolower($one->title) === mb_strtolower($key));

        return $field ? (string) CrmFields::text($field, ($deal->fields ?? [])[$field->code] ?? null) : null;
    }
}
