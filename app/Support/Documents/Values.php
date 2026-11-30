<?php

namespace App\Support\Documents;

use App\Models\CrmDeal;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Значения подстановок для документа по сделке — имена как в генераторе
 * документов Битрикс24, чтобы его шаблоны работали без переделки:
 *
 *  - {DocumentNumber}, {DocumentCreateTime~d.m.Y}, {DocumentTitle};
 *  - поля сделки: {Id}, {Title}, {Opportunity}, {Closedate}, {UfCrm1554844096228}…;
 *  - {MyCompany…} — своя компания (ООО или ИП), от которой документ:
 *    {MyCompanyRequisiteRqInn}, {MyCompanyBankDetailRqAccNum}, {MyCompanyUfStamp}…;
 *  - {Company…}, {Contact…}, {Client…} — клиент сделки, {Requisite…} и
 *    {BankDetail…} — выбранные реквизиты клиента;
 *  - {Assigned…} — ответственный;
 *  - {Products…}, {Taxes…}, {Total…} — товары сделки и итоги.
 *
 * Модификаторы: дата — {…~d.m.Y}, ФИО — {…~Format=#LAST_NAME# #NAME_SHORT#}.
 */
class Values
{
    private array $cache = [];

    private array $products;

    private array $fieldDefs;

    public function __construct(
        private CrmDeal $deal,
        private ?object $myCompany,
        private ?object $myRequisite,
        private ?object $myBank,
        private ?object $requisite,
        private ?object $bank,
        private string $number,
        private Carbon $createdAt,
        private string $title,
        private bool $stamps,
    ) {
        $this->fieldDefs = DB::table('crm_fields')->whereIn('entity', ['deal', 'requisite'])->get(['entity', 'code', 'type', 'options'])
            ->mapWithKeys(fn ($one) => [$one->entity.':'.$one->code => $one])->all();
        $this->products = $this->productRows();
    }

    public function value(string $name, string $modifier = ''): ?string
    {
        $raw = $this->raw($name);
        if ($raw instanceof Carbon) {
            $format = preg_match('~^[dmYyHis.:/\- ]+$~', $modifier) ? $modifier : 'd.m.Y';

            return $raw->format($format);
        }
        if ($raw === null) {
            return '';
        }
        $raw = (string) $raw;
        if (preg_match('~Format=([^,]+)~', $modifier, $m)) {
            return self::person($raw, $m[1]);
        }

        return $raw;
    }

    /** Строки списка: товары или налоги. */
    public function items(string $list): array
    {
        $rows = $list === 'Products' ? $this->products : $this->taxes();
        $out = [];
        foreach ($rows as $i => $row) {
            $out[] = function (string $name, string $modifier) use ($row, $i, $list) {
                $key = substr($name, strlen($list));
                if ($key === 'Index') {
                    return (string) ($i + 1);
                }
                $key = preg_replace('~^(Product|Tax)~', '', $key);

                return (string) ($row[$key] ?? '');
            };
        }

        return $out;
    }

    /** Картинка-подстановка: печать или подпись своей компании. */
    public function image(string $name): ?string
    {
        if (! $this->stamps || ! $this->myCompany) {
            return null;
        }
        $path = match ($name) {
            'MyCompanyUfStamp', 'MyCompanyRequisiteRqStamp' => $this->myCompany->stamp_path,
            'MyCompanyUfDirectorSign', 'MyCompanyRequisiteRqSignature', 'MyCompanyUfSign' => $this->myCompany->sign_path,
            default => null,
        };

        return $path && Storage::disk('local')->exists($path) ? Storage::disk('local')->path($path) : null;
    }

    private function raw(string $name): mixed
    {
        if (array_key_exists($name, $this->cache)) {
            return $this->cache[$name];
        }

        return $this->cache[$name] = $this->resolve($name);
    }

    private function resolve(string $name): mixed
    {
        $deal = $this->deal;
        switch ($name) {
            case 'DocumentNumber': return $this->number;
            case 'DocumentCreateTime': return $this->createdAt;
            case 'DocumentTitle': return $this->title;
            case 'Id': return $deal->id;
            case 'Title': return $deal->title;
            case 'Opportunity': return self::money((float) $deal->amount);
            case 'CurrencyId': case 'Currency': return $deal->currency;
            case 'Closedate': return $deal->close_date ? Carbon::parse($deal->close_date) : null;
            case 'Begindate': return isset($deal->fields['begin_date']) ? Carbon::parse($deal->fields['begin_date']) : null;
            case 'DateCreate': return $deal->created_at;
            case 'Comments': return trim(strip_tags((string) $deal->comments));
            case 'TotalRaw': case 'TotalSum': case 'TotalSumWithoutTax': return self::money($this->total()).' руб.';
            case 'TotalSumWords': return Words::rub($this->total());
            case 'TotalQuantity': return count($this->products);
            case 'TotalRows': return count($this->products);
            case 'TotalTax': case 'TotalTaxSum': return $this->tax() > 0 ? self::money($this->tax()).' руб.' : 'Без НДС';
        }
        foreach ([
            'MyCompanyRequisite' => fn ($rest) => $this->requisite($this->myRequisite, $rest),
            'MyCompanyBankDetail' => fn ($rest) => $this->bank($this->myBank, $rest),
            'MyCompanyAssigned' => fn ($rest) => $this->user($this->myCompany?->responsible_id, $rest),
            'MyCompany' => fn ($rest) => $this->company($this->myCompany, $rest),
            'CompanyRequisite' => fn ($rest) => $this->requisite($this->companyRequisite(), $rest),
            'CompanyBankDetail' => fn ($rest) => $this->bank($this->companyRequisite() === $this->requisite ? $this->bank : $this->defaultBank($this->companyRequisite()), $rest),
            'ContactRequisite' => fn ($rest) => $this->requisite($this->contactRequisite(), $rest),
            'Requisite' => fn ($rest) => $this->requisite($this->requisite, $rest),
            'BankDetail' => fn ($rest) => $this->bank($this->bank, $rest),
            'Company' => fn ($rest) => $this->company($this->clientCompany(), $rest),
            'Contact' => fn ($rest) => $this->contact($rest),
            'Client' => fn ($rest) => $this->client($rest),
            'Assigned' => fn ($rest) => $this->user($deal->responsible_id, $rest),
            'Responsible' => fn ($rest) => $this->user($deal->responsible_id, $rest),
        ] as $prefix => $fn) {
            if (str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                return $fn(substr($name, strlen($prefix)));
            }
        }
        if (str_starts_with($name, 'Uf')) {
            return $this->field('deal', $deal->fields ?? [], self::snake($name));
        }

        return null;
    }

    /* ---------- Части ---------- */

    private function requisite(?object $one, string $rest): mixed
    {
        if (! $one) {
            return null;
        }
        $key = strtoupper(self::snake($rest));
        $columns = array_flip(\App\Support\Bitrix\ImportRequisites::COLUMNS);
        if (isset($columns[$key])) {
            return $one->{$columns[$key]};
        }

        return match ($key) {
            'REGISTERED_ADDRESS_TEXT', 'REGISTERED_ADDRESS', 'ADDRESS_LEGAL' => $one->address_legal,
            'PRIMARY_ADDRESS_TEXT', 'PRIMARY_ADDRESS', 'ADDRESS_TEXT' => $one->address_actual ?: $one->address_legal,
            'NAME' => $one->name,
            'RQ_NAME' => trim(implode(' ', array_filter([$one->last_name, $one->first_name, $one->second_name]))) ?: $one->company_name,
            'RQ_DIRECTOR_POST', 'DIRECTOR_POST' => $one->director_post,
            'RQ_BASIS', 'BASIS' => $one->basis,
            default => $this->field('requisite', is_string($one->fields) ? (json_decode($one->fields, true) ?: []) : (array) ($one->fields ?? []), strtolower($key)),
        };
    }

    private function bank(?object $one, string $rest): mixed
    {
        if (! $one) {
            return null;
        }
        $key = strtoupper(self::snake($rest));
        $columns = array_flip(\App\Support\Bitrix\ImportRequisites::BANK);

        return isset($columns[$key]) ? $one->{$columns[$key]} : null;
    }

    private function company(?object $one, string $rest): mixed
    {
        if (! $one) {
            return null;
        }
        $phones = self::list($one->phones ?? null);
        $emails = self::list($one->emails ?? null);
        $webs = self::list($one->webs ?? null);

        return match ($rest) {
            'Title', 'Name' => $one->title,
            'Phone', 'PhoneWork' => $phones[0] ?? null,
            'Email', 'EmailWork' => $emails[0] ?? null,
            'Web', 'WebWork' => $webs[0] ?? null,
            'Address', 'AddressLegal', 'AddressText' => $one->address ?: ($one === $this->myCompany ? $this->myRequisite?->address_legal : $this->companyRequisite()?->address_legal),
            'Id' => $one->id,
            default => null,
        };
    }

    private function contact(string $rest): mixed
    {
        $one = $this->deal->contact_id ? DB::table('crm_contacts')->find($this->deal->contact_id) : null;
        if (! $one) {
            return null;
        }
        $phones = self::list($one->phones);
        $emails = self::list($one->emails);

        return match ($rest) {
            'Name', 'FormattedName', 'FullName', 'Title' => $one->name,
            'FirstName' => $one->first_name,
            'LastName' => $one->last_name,
            'SecondName' => $one->second_name,
            'Post' => $one->post,
            'Phone', 'PhoneMobile', 'PhoneWork' => $phones[0] ?? null,
            'Email', 'EmailWork' => $emails[0] ?? null,
            default => null,
        };
    }

    private function client(string $rest): mixed
    {
        $company = $this->clientCompany();
        if ($company) {
            $value = $this->company($company, $rest);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return $this->contact($rest === 'Title' ? 'Name' : $rest);
    }

    private function user(?int $id, string $rest): mixed
    {
        $one = $id ? User::query()->find($id) : null;
        if (! $one) {
            return null;
        }

        return match ($rest) {
            'Name', 'FormattedName', 'FullName', 'Printable', 'ByPrintable' => $one->name,
            'LastName' => explode(' ', trim($one->name))[0] ?? null,
            'Position', 'WorkPosition' => $one->position,
            'Email' => $one->email,
            'Phone', 'PersonalMobile', 'WorkPhone', 'UfPhoneInner' => $one->phone,
            default => null,
        };
    }

    /** Значение своего поля: список — подписью, да/нет, дата, деньги. */
    private function field(string $entity, array $fields, string $code): mixed
    {
        $value = $fields[$code] ?? null;
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        $def = $this->fieldDefs[$entity.':'.$code] ?? null;
        $type = $def->type ?? 'string';
        $one = function ($v) use ($type, $def) {
            return match ($type) {
                'list' => collect(json_decode((string) ($def->options ?? '[]'), true) ?: [])->firstWhere('id', (string) $v)['label'] ?? $v,
                'boolean' => in_array($v, [true, 1, '1', 'Y'], true) ? 'Да' : 'Нет',
                'date', 'datetime' => rescue(fn () => Carbon::parse((string) $v)->format($type === 'date' ? 'd.m.Y' : 'd.m.Y H:i'), (string) $v, false),
                'user' => User::query()->whereKey((int) $v)->value('name') ?? '',
                'file' => is_array($v) ? ($v['name'] ?? '') : '',
                'money' => is_array($v) ? self::money((float) ($v['amount'] ?? 0)) : (string) $v,
                default => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v,
            };
        };
        if (is_array($value) && array_is_list($value)) {
            return implode(', ', array_filter(array_map($one, $value), fn ($v) => $v !== ''));
        }

        return $one($value);
    }

    /* ---------- Клиент и его реквизиты ---------- */

    private function clientCompany(): ?object
    {
        return $this->cache['@company'] ??= ($this->deal->company_id ? DB::table('crm_companies')->find($this->deal->company_id) : null);
    }

    private function companyRequisite(): ?object
    {
        if ($this->requisite && $this->requisite->entity_type === 'company') {
            return $this->requisite;
        }

        return $this->cache['@crq'] ??= ($this->deal->company_id ? self::defaultRequisite('company', $this->deal->company_id) : null);
    }

    private function contactRequisite(): ?object
    {
        if ($this->requisite && $this->requisite->entity_type === 'contact') {
            return $this->requisite;
        }

        return $this->cache['@ctq'] ??= ($this->deal->contact_id ? self::defaultRequisite('contact', $this->deal->contact_id) : null);
    }

    public static function defaultRequisite(string $type, int $id): ?object
    {
        return DB::table('crm_requisites')->where('entity_type', $type)->where('entity_id', $id)->orderByDesc('is_default')->orderBy('sort')->orderBy('id')->first();
    }

    public function defaultBank(?object $requisite): ?object
    {
        return $requisite ? DB::table('crm_bank_details')->where('requisite_id', $requisite->id)->orderBy('sort')->orderBy('id')->first() : null;
    }

    /* ---------- Товары ---------- */

    private function productRows(): array
    {
        $rows = DB::table('crm_product_rows')->where('owner_type', 'deal')->where('owner_id', $this->deal->id)->orderBy('sort')->orderBy('id')->get();
        $out = [];
        foreach ($rows as $row) {
            $price = (float) $row->price;
            $qty = (float) $row->quantity;
            $out[] = $this->product((string) $row->name, $price, $qty, (string) ($row->measure ?: 'шт'), (float) $row->tax_rate, (float) $row->discount_sum);
        }
        if (! $out && (float) $this->deal->amount > 0) {
            /* Товаров нет — одна строка: сама сделка на её сумму. */
            $out[] = $this->product((string) $this->deal->title, (float) $this->deal->amount, 1, 'шт', 0, 0);
        }

        return $out;
    }

    private function product(string $name, float $price, float $qty, string $measure, float $taxRate, float $discount): array
    {
        $sum = round($price * $qty, 2);

        return [
            'Name' => $name, 'Description' => '', 'Quantity' => self::qty($qty), 'MeasureName' => $measure, 'Measure' => $measure,
            'PriceRaw' => self::price($price), 'Price' => self::money($price).' руб.', 'PriceRawSum' => self::price($sum), 'PriceSum' => self::money($sum).' руб.',
            'PriceExclusive' => self::price($price), 'PriceExclusiveSum' => self::price($sum), 'Discount' => $discount > 0 ? self::price($discount) : '',
            'TaxRate' => $taxRate > 0 ? self::qty($taxRate).'%' : 'Без НДС', '_sum' => $sum, '_tax' => $taxRate > 0 ? round($sum * $taxRate / (100 + $taxRate), 2) : 0.0, '_rate' => $taxRate,
        ];
    }

    private function total(): float
    {
        return round(array_sum(array_column($this->products, '_sum')), 2);
    }

    private function tax(): float
    {
        return round(array_sum(array_column($this->products, '_tax')), 2);
    }

    private function taxes(): array
    {
        $byRate = [];
        foreach ($this->products as $row) {
            if ($row['_rate'] > 0) {
                $byRate[(string) $row['_rate']] = ($byRate[(string) $row['_rate']] ?? 0) + $row['_tax'];
            }
        }
        if (! $byRate) {
            return [['Title' => 'НДС', 'Value' => 'Без НДС', 'Rate' => '', 'Sum' => '']];
        }

        return array_map(fn ($rate, $sum) => ['Title' => 'НДС '.self::qty((float) $rate).'%', 'Value' => self::money($sum).' руб.', 'Rate' => self::qty((float) $rate).'%', 'Sum' => self::money($sum)], array_keys($byRate), $byRate);
    }

    /* ---------- Форматы ---------- */

    public static function money(float $value): string
    {
        return number_format($value, 2, '.', ' ');
    }

    /** Цена в строке товара: «3 560» или «3 560.50». */
    public static function price(float $value): string
    {
        return number_format($value, fmod($value, 1.0) == 0.0 ? 0 : 2, '.', ' ');
    }

    public static function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    /** CamelCase из имени подстановки → snake_case: UfCrm1554844096228 → uf_crm_1554844096228. */
    public static function snake(string $name): string
    {
        return strtolower(preg_replace(['~([a-z])([A-Z])~', '~([A-Za-z])(\d)~'], '$1_$2', $name));
    }

    /** ФИО по формату Битрикса: #LAST_NAME# #NAME_SHORT# #SECOND_NAME_SHORT#. */
    public static function person(string $full, string $format): string
    {
        $parts = preg_split('~\s+~u', trim($full));
        [$last, $first, $second] = [$parts[0] ?? '', $parts[1] ?? '', implode(' ', array_slice($parts, 2))];
        $short = fn ($word) => $word !== '' ? mb_substr($word, 0, 1).'.' : '';
        $out = strtr($format, [
            '#LAST_NAME#' => $last, '#NAME#' => $first, '#SECOND_NAME#' => $second,
            '#NAME_SHORT#' => $short($first), '#SECOND_NAME_SHORT#' => $short($second), '#LAST_NAME_SHORT#' => $short($last), '#TITLE#' => '',
        ]);

        return trim(preg_replace('~\s+~u', ' ', $out));
    }

    /** Телефоны и почты [{value, type}] → список значений. */
    private static function list(mixed $value): array
    {
        $value = is_string($value) ? (json_decode($value, true) ?: []) : (array) ($value ?? []);

        return array_values(array_filter(array_map(fn ($one) => is_array($one) ? ($one['value'] ?? '') : (string) $one, $value)));
    }
}
