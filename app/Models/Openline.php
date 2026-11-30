<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Открытая линия: настройки как в Битрикс24 (см. миграцию create_openlines_tables). */
class Openline extends Model
{
    public const QUEUE_TYPES = ['all', 'evenly', 'strictly'];

    public const CRM_MODES = ['none', 'lead'];

    /** Тексты по умолчанию — как у линий Битрикс24. */
    public const TEXTS = [
        'welcome' => 'Здравствуйте! Чем можем помочь?',
        'offline' => 'К сожалению, в данный момент мы не можем вам ответить. Напишите свой вопрос, и мы обязательно вам ответим.',
        'no_answer' => 'К сожалению, в данный момент мы не можем вам ответить, мы обязательно с вами свяжемся.',
        'close' => '',
        'auto_close' => 'Ушли помогать другим клиентам, но остаёмся на связи :)',
        'vote' => 'Пожалуйста, оцените качество обслуживания.',
        'vote_like' => 'Спасибо за оценку!',
        'vote_dislike' => 'Очень жаль, что мы не смогли помочь вам, мы постараемся стать лучше.',
    ];

    public const WIDGET = [
        'color' => '#2fc6f6',
        'title' => 'Онлайн-консультант',
        'subtitle' => 'Ответим в течение нескольких минут',
        'button' => 'Напишите нам',
        'position' => 'right',
        'operator_name' => '',
        'ask_contacts' => true,
    ];

    public const OPTIONS = [
        'welcome' => true,
        'vote' => false,
        'auto_close_time' => 2678400,
        'no_answer_time' => 600,
    ];

    public const WORKTIME = [
        'enabled' => false,
        'from' => '09:00',
        'to' => '18:00',
        'timezone' => 'Europe/Moscow',
        'dayoff' => ['SA', 'SU'],
        'holidays' => [],
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sites' => 'array',
            'texts' => 'array',
            'worktime' => 'array',
            'widget' => 'array',
            'options' => 'array',
            'telegram' => 'encrypted:array',
        ];
    }

    public function operators(): HasMany
    {
        return $this->hasMany(OpenlineOperator::class)->orderBy('sort')->orderBy('id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'openline_operators')->withPivot('sort')->orderByPivot('sort');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(OpenlineSession::class);
    }

    public function text(string $key): string
    {
        return (string) (($this->texts ?? [])[$key] ?? self::TEXTS[$key] ?? '');
    }

    public function widgetValue(string $key): mixed
    {
        return ($this->widget ?? [])[$key] ?? self::WIDGET[$key] ?? null;
    }

    public function option(string $key): mixed
    {
        return ($this->options ?? [])[$key] ?? self::OPTIONS[$key] ?? null;
    }

    public function worktimeSettings(): array
    {
        return array_merge(self::WORKTIME, $this->worktime ?? []);
    }

    /** Сейчас рабочее время линии (или оно не настроено). */
    public function isOnline(?\DateTimeInterface $at = null): bool
    {
        $wt = $this->worktimeSettings();
        if (! $wt['enabled']) {
            return true;
        }
        try {
            $now = \Carbon\Carbon::instance($at ?? now())->setTimezone($wt['timezone'] ?: 'Europe/Moscow');
        } catch (\Throwable) {
            $now = \Carbon\Carbon::instance($at ?? now());
        }
        $day = strtoupper(substr($now->englishDayOfWeek, 0, 2));
        if (in_array($day, (array) $wt['dayoff'], true) || in_array($now->format('d.m'), (array) $wt['holidays'], true)) {
            return false;
        }
        $time = $now->format('H:i');

        return $time >= self::hm($wt['from']) && $time <= self::hm($wt['to']);
    }

    /** «9», «9.30», «23.59», «09:00» → «HH:MM». */
    public static function hm(mixed $value): string
    {
        $value = str_replace('.', ':', trim((string) $value));
        [$h, $m] = array_pad(explode(':', $value, 2), 2, '0');

        return sprintf('%02d:%02d', min(23, max(0, (int) $h)), min(59, max(0, (int) $m)));
    }

    /** Домен из адреса страницы или Origin: «https://www.site.ru:443/x» → «site.ru». */
    public static function host(?string $url): string
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));

        return preg_replace('/^www\./', '', $host);
    }

    /** Можно ли открывать виджет с этого сайта (пустой список — с любого). */
    public function allowsOrigin(?string $origin): bool
    {
        $sites = array_values(array_filter(array_map(fn ($one) => self::host(str_contains((string) $one, '://') ? $one : 'http://'.$one), (array) $this->sites)));
        if (! $sites) {
            return true;
        }
        $host = self::host($origin);
        if ($host === '') {
            return false;
        }
        foreach ($sites as $site) {
            if ($host === $site || str_ends_with($host, '.'.$site)) {
                return true;
            }
        }

        return false;
    }
}
