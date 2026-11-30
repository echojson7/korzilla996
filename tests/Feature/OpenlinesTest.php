<?php

namespace Tests\Feature;

use App\Models\CrmLead;
use App\Models\CrmPipeline;
use App\Models\Openline;
use App\Models\OpenlineSession;
use App\Models\User;
use App\Support\Bitrix\ImportOpenlines;
use App\Support\Openlines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OpenlinesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $role = 'staff'): User
    {
        return User::query()->create(['name' => $name, 'email' => mb_strtolower(str_replace(' ', '.', $name)).'@k.ru', 'password' => 'secret-pass-123', 'role' => $role, 'is_active' => true]);
    }

    private function line(array $operators, array $extra = []): Openline
    {
        $line = Openline::query()->create(['title' => 'Сайт', 'sites' => ['korzilla.ru']] + $extra);
        foreach ($operators as $i => $user) {
            DB::table('openline_operators')->insert(['openline_id' => $line->id, 'user_id' => $user->id, 'sort' => $i]);
        }

        return $line;
    }

    private function leadPipeline(): void
    {
        $pipeline = CrmPipeline::query()->create(['entity' => 'lead', 'title' => 'Лиды', 'external_id' => 'L']);
        DB::table('crm_stages')->insert(['pipeline_id' => $pipeline->id, 'title' => 'Не обработан', 'sort' => 10]);
    }

    public function test_visitor_chat_lead_and_operator_flow(): void
    {
        $this->leadPipeline();
        $anna = $this->user('Анна Иванова');
        $boris = $this->user('Борис Петров');
        $line = $this->line([$anna, $boris]);
        $origin = ['Origin' => 'https://www.korzilla.ru'];

        /* Чужой сайт — отказ, свой — CORS с его адресом. */
        $this->withHeaders(['Origin' => 'https://evil.example'])->getJson("/ol/lines/{$line->id}/config")->assertForbidden();
        $this->withHeaders($origin)->getJson("/ol/lines/{$line->id}/config")->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://www.korzilla.ru')
            ->assertJsonPath('data.title', 'Онлайн-консультант');

        $start = $this->withHeaders($origin)->postJson("/ol/lines/{$line->id}/start", ['page' => 'https://korzilla.ru/price', 'utm' => ['utm_source' => 'yandex']])->assertOk();
        $token = $start->json('data.token');
        $this->assertSame(48, strlen($token));
        $this->assertSame([], $start->json('data.messages'));

        $sent = $this->withHeaders($origin)->postJson("/ol/lines/{$line->id}/messages", ['token' => $token, 'body' => 'Сколько стоит сайт?'])->assertCreated();
        $this->assertSame('visitor', $sent->json('data.messages.0.from'));
        $this->assertSame('bot', $sent->json('data.messages.1.from'));
        $this->assertSame('queued', $sent->json('data.status'));

        $session = OpenlineSession::query()->firstOrFail();
        $this->assertNotNull($session->lead_id);
        $this->assertStringContainsString('utm_source=yandex', CrmLead::query()->find($session->lead_id)->comments);
        $this->assertDatabaseHas('chats', ['entity' => 'openline:'.$session->id]);

        /* Опрос с той же меткой — пусто. */
        $v = $sent->json('data.v');
        $this->withHeaders($origin)->getJson("/ol/lines/{$line->id}/poll?token={$token}&v={$v}")->assertOk()->assertExactJson(['data' => ['v' => $v]]);

        /* Операторы видят в «новых», чужой сотрудник — нет. */
        $carl = $this->user('Карл Сидоров');
        $this->actingAs($anna)->getJson('/api/openlines/sessions?tab=new')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.unread', true);
        $this->actingAs($carl)->getJson('/api/openlines/sessions?tab=new')->assertOk()->assertJsonPath('data.total', 0);
        $this->actingAs($carl)->getJson("/api/openlines/sessions/{$session->id}")->assertForbidden();

        $this->actingAs($anna)->postJson("/api/openlines/sessions/{$session->id}/accept")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.operatorId', $anna->id);
        $this->actingAs($boris)->postJson("/api/openlines/sessions/{$session->id}/messages", ['body' => 'Я тоже тут'])->assertForbidden();
        $this->actingAs($anna)->postJson("/api/openlines/sessions/{$session->id}/messages", ['body' => 'От 50 000 ₽'])->assertCreated();
        $this->assertNotNull($session->fresh()->first_answer_at);

        $poll = $this->withHeaders($origin)->getJson("/ol/lines/{$line->id}/poll?token={$token}&after=".$sent->json('data.last'))->assertOk();
        $froms = array_column($poll->json('data.messages'), 'from');
        $this->assertSame(['system', 'operator'], $froms);
        $this->assertSame('Анна', $poll->json('data.messages.1.name'));

        /* Контакты — в лид. */
        $this->withHeaders($origin)->postJson("/ol/lines/{$line->id}/contacts", ['token' => $token, 'name' => 'Иван', 'phone' => '+7 900 000-00-00'])->assertOk();
        $lead = CrmLead::query()->find($session->lead_id);
        $this->assertSame('Иван', $lead->name);
        $this->assertSame('+7 900 000-00-00', $lead->phones[0]['value']);

        /* Перевод и закрытие. */
        $this->actingAs($anna)->postJson("/api/openlines/sessions/{$session->id}/transfer", ['user_id' => $boris->id])->assertOk()->assertJsonPath('data.offeredTo', $boris->id);
        $this->actingAs($boris)->postJson("/api/openlines/sessions/{$session->id}/accept")->assertOk();
        $this->actingAs($boris)->postJson("/api/openlines/sessions/{$session->id}/close")->assertOk()->assertJsonPath('data.status', 'closed');

        /* После закрытия — новый диалог. */
        $this->withHeaders($origin)->postJson("/ol/lines/{$line->id}/messages", ['token' => $token, 'body' => 'Ещё вопрос'])->assertCreated();
        $this->assertSame(2, OpenlineSession::query()->count());
        /* Лид тот же — посетитель уже есть в CRM. */
        $this->assertSame(1, CrmLead::query()->count());
    }

    public function test_strict_queue_goes_to_next_operator(): void
    {
        $anna = $this->user('Анна Иванова');
        $boris = $this->user('Борис Петров');
        $line = $this->line([$anna, $boris], ['queue_type' => 'strictly', 'queue_time' => 30, 'crm_mode' => 'none']);
        $token = $this->postJson("/ol/lines/{$line->id}/start")->json('data.token');
        $this->postJson("/ol/lines/{$line->id}/messages", ['token' => $token, 'body' => 'Здравствуйте'])->assertCreated();
        $session = OpenlineSession::query()->firstOrFail();
        $this->assertSame($anna->id, $session->offered_to);

        $this->travel(31)->seconds();
        Openlines::sweep();
        $this->assertSame($boris->id, $session->fresh()->offered_to);
        $this->travel(31)->seconds();
        Openlines::sweep();
        /* Обошли всех — всем сразу. */
        $this->assertNull($session->fresh()->offered_to);
        $this->assertSame('queued', $session->fresh()->status);
    }

    public function test_settings_and_snippet(): void
    {
        $admin = $this->user('Админ Главный', 'admin');
        $anna = $this->user('Анна Иванова');
        $this->actingAs($anna)->getJson('/api/openlines/lines')->assertForbidden();
        $id = $this->actingAs($admin)->postJson('/api/openlines/lines', ['title' => 'Новая'])->assertCreated()->json('data.id');
        $this->patchJson("/api/openlines/lines/{$id}", [
            'sites' => ['https://www.Site.ru/page', 'shop.ru'],
            'operators' => [$anna->id],
            'widget' => ['color' => '#112233', 'title' => 'Чат'],
            'worktime' => ['enabled' => true, 'from' => '9:00', 'to' => '18:00', 'dayoff' => ['SU']],
        ])->assertOk()
            ->assertJsonPath('data.sites', ['site.ru', 'shop.ru'])
            ->assertJsonPath('data.operators', [$anna->id])
            ->assertJsonPath('data.widget.color', '#112233')
            ->assertJsonPath('data.widget.button', 'Напишите нам');
        $snippet = $this->getJson('/api/openlines/lines')->json('data.lines.0.snippet');
        $this->assertStringContainsString('openlines/widget.js" data-line="'.$id.'"', $snippet);
    }

    public function test_import_from_bitrix_config(): void
    {
        $anna = $this->user('Анна Иванова');
        $anna->forceFill(['bitrix_id' => 188])->save();
        $export = [
            'configs' => ['2' => [
                'ID' => '2', 'LINE_NAME' => 'Открытая линия KORZILLA', 'ACTIVE' => 'Y', 'QUEUE_TYPE' => 'all', 'QUEUE_TIME' => '180',
                'CRM' => 'Y', 'CRM_CREATE' => 'lead', 'WELCOME_MESSAGE' => 'Y', 'WELCOME_MESSAGE_TEXT' => 'Добро пожаловать в [b]KORZILLA![/b]',
                'VOTE_MESSAGE' => 'N', 'WORKTIME_ENABLE' => 'Y', 'WORKTIME_FROM' => '9', 'WORKTIME_TO' => '23.59', 'WORKTIME_DAYOFF' => [''],
                'WORKTIME_HOLIDAYS' => [''], 'WORKTIME_DAYOFF_TEXT' => 'Не можем ответить.[br]Напишите вопрос', 'AUTO_CLOSE_TIME' => '2678400',
                'OPERATOR_DATA' => 'hide', 'DEFAULT_OPERATOR_DATA' => ['NAME' => 'Корзилла'], 'QUEUE' => ['188', '6'],
            ]],
            'buttons' => [['ACTIVE' => 'Y', 'BACKGROUND_COLOR' => '#7ec132', 'LOCATION_DISPLAY' => 'Снизу справа', 'ITEMS' => ['openline' => ['ID' => '2']]]],
        ];
        $report = (new ImportOpenlines)->config($export);
        $this->assertSame(1, $report['created']);
        $this->assertSame([6], $report['missing']);
        $line = Openline::query()->where('bitrix_id', 2)->firstOrFail();
        $this->assertSame(180, $line->queue_time);
        $this->assertSame('Добро пожаловать в KORZILLA!', $line->text('welcome'));
        $this->assertSame("Не можем ответить.\nНапишите вопрос", $line->text('offline'));
        $this->assertSame('#7ec132', $line->widgetValue('color'));
        $this->assertSame('Корзилла', $line->widgetValue('operator_name'));
        $this->assertSame('23:59', $line->worktimeSettings()['to']);
        $this->assertSame([$anna->id], Openlines::queue($line));
        $this->assertSame(1, (new ImportOpenlines)->config($export)['skipped']);
    }
}
