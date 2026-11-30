<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\CrmCompany;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\Task;
use App\Models\TelephonyLine;
use App\Models\User;
use App\Support\BitrixImport;
use App\Support\Telephony\Phone;
use App\Support\Telephony\PhoneIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelephonyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-hook-secret-123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['telephony.webhook_secret' => self::SECRET]);
    }

    private function user(string $name, string $role = 'staff', ?string $ext = null): User
    {
        $user = User::query()->create(['name' => $name, 'email' => mb_strtolower(str_replace(' ', '.', $name)).'@k.ru', 'password' => 'secret-pass-123', 'role' => $role, 'is_active' => true]);
        if ($ext) {
            $user->forceFill(['phone_ext' => $ext])->save();
        }

        return $user;
    }

    private function hook(array $body, string $secret = self::SECRET)
    {
        return $this->postJson('/api/telephony/hook/generic', $body, ['X-Telephony-Secret' => $secret]);
    }

    private function leadPipeline(): void
    {
        (new BitrixImport)->lead([
            ['ENTITY_ID' => 'STATUS', 'STATUS_ID' => 'NEW', 'NAME' => 'Не обработан', 'SORT' => 10, 'EXTRA' => ['SEMANTICS' => 'process']],
            ['ENTITY_ID' => 'STATUS', 'STATUS_ID' => 'JUNK', 'NAME' => 'Некачественный', 'SORT' => 20, 'EXTRA' => ['SEMANTICS' => 'failure']],
        ], []);
    }

    public function test_phone_normalization(): void
    {
        foreach (['+7 (917) 123-45-67', '8-917-123-45-67', '79171234567', '9171234567', 'sip 8 917 1234567'] as $one) {
            $this->assertSame('9171234567', Phone::normalize($one), $one);
        }
        $this->assertSame('253200', Phone::normalize('253-200'));
        $this->assertNull(Phone::normalize('—'));
        $this->assertSame('+7 (917) 123-45-67', Phone::pretty('89171234567'));
        $this->assertSame('+79171234567', Phone::dial('8 917 123 45 67'));
    }

    public function test_phone_index_follows_cards_and_rebuilds(): void
    {
        $contact = CrmContact::query()->create(['name' => 'Иван', 'phones' => [['value' => '+7 917 123-45-67', 'type' => 'MOBILE'], ['value' => '8 (347) 253-20-00', 'type' => 'WORK']]]);
        $this->assertSame(['contact' => [$contact->id]], PhoneIndex::find('89171234567'));
        $this->assertSame(['contact' => [$contact->id]], PhoneIndex::find('73472532000'));
        $contact->update(['phones' => [['value' => '89990001122', 'type' => 'WORK']]]);
        $this->assertSame([], PhoneIndex::find('89171234567'));
        $this->assertSame(1, PhoneIndex::rebuild());
        $contact->delete();
        $this->assertSame([], PhoneIndex::find('89990001122'));
    }

    public function test_hook_requires_secret(): void
    {
        $this->hook(['event' => 'start', 'call_id' => 'x1', 'direction' => 'in', 'phone' => '+79171234567'], 'wrong')->assertStatus(403);
        config(['telephony.webhook_secret' => null]);
        $this->hook(['event' => 'start', 'call_id' => 'x1', 'direction' => 'in', 'phone' => '+79171234567'], '')->assertStatus(403);
        $this->assertSame(0, Call::query()->count());
        $this->postJson('/api/telephony/hook/nope', [])->assertStatus(404);
    }

    public function test_incoming_call_from_known_contact_full_cycle(): void
    {
        $manager = $this->user('Анна Менеджер', 'staff', '44');
        $company = CrmCompany::query()->create(['title' => 'ООО Ромашка', 'responsible_id' => $manager->id]);
        $contact = CrmContact::query()->create(['name' => 'Пётр Иванов', 'company_id' => $company->id, 'phones' => [['value' => '8 917 123-45-67', 'type' => 'MOBILE']], 'responsible_id' => $manager->id]);
        $deal = $this->deal('Сайт для Ромашки', $company->id, $manager->id);
        $line = TelephonyLine::query()->create(['number' => '78007003135', 'title' => '8 800']);

        $this->hook(['event' => 'start', 'call_id' => 'c-1', 'direction' => 'in', 'phone' => '+79171234567', 'line' => '+7 800 700-31-35', 'at' => '2026-11-30T12:00:00+03:00'])
            ->assertOk()->assertJsonPath('events.0.responsible_ext', '44');
        $call = Call::query()->first();
        $this->assertSame(['9171234567', $contact->id, $company->id, $deal->id, $line->id, 'ringing', null],
            [$call->phone, $call->contact_id, $call->company_id, $call->deal_id, $call->line_id, $call->status, $call->user_id]);
        $this->assertSame([$manager->id], \App\Support\Telephony\Calls::audience($call));

        $this->hook(['event' => 'answer', 'call_id' => 'c-1', 'ext' => '44', 'at' => '2026-11-30T12:00:10+03:00'])->assertOk();
        $this->hook(['event' => 'end', 'call_id' => 'c-1', 'at' => '2026-11-30T12:01:00+03:00'])->assertOk();
        $this->hook(['event' => 'record', 'call_id' => 'c-1', 'record_url' => 'https://rec.example/1.mp3'])->assertOk();
        $call->refresh();
        $this->assertSame(['answered', 50, 'https://rec.example/1.mp3'], [$call->status, $call->duration, $call->record_url]);
        $this->assertSame(1, Call::query()->count());

        $this->actingAs($manager)->getJson('/api/telephony/calls')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.client.title', 'Пётр Иванов')->assertJsonPath('data.rows.0.deal.id', $deal->id);
        foreach (['company' => $company->id, 'contact' => $contact->id, 'deal' => $deal->id] as $type => $id) {
            $this->actingAs($manager)->getJson("/api/telephony/entity/{$type}/{$id}")->assertOk()->assertJsonPath('data.total', 1);
        }
        $this->actingAs($manager)->get("/api/telephony/calls/{$call->id}/record")->assertRedirect('https://rec.example/1.mp3');

        /* Чужой звонок сотрудник с уровнем «свои» не видит. */
        $other = $this->user('Борис Другой');
        $this->actingAs($other)->getJson('/api/telephony/calls')->assertOk()->assertJsonPath('data.total', 0);
        $this->actingAs($other)->getJson("/api/telephony/calls/{$call->id}")->assertStatus(403);
    }

    public function test_unknown_number_creates_lead_and_missed_task_when_enabled(): void
    {
        $this->leadPipeline();
        $manager = $this->user('Анна Менеджер', 'staff', '44');
        TelephonyLine::query()->create(['number' => '79600611816', 'title' => 'Билайн', 'user_id' => $manager->id]);
        config(['telephony.auto_lead' => true, 'telephony.missed_task' => true]);

        $this->hook(['event' => 'start', 'call_id' => 'c-2', 'direction' => 'in', 'phone' => '89275550011', 'line' => '89600611816'])->assertOk();
        $this->hook(['event' => 'end', 'call_id' => 'c-2'])->assertOk();

        $call = Call::query()->first();
        $lead = CrmLead::query()->first();
        $this->assertTrue($call->lead_created);
        $this->assertSame([$lead->id, 'missed', $manager->id], [$call->lead_id, $call->status, $call->user_id]);
        $this->assertSame('Входящий звонок +7 (927) 555-00-11', $lead->title);
        $this->assertSame('Не обработан', $lead->stage->title);
        $this->assertSame(['lead' => [$lead->id]], PhoneIndex::find('9275550011'));
        $task = Task::query()->find($call->task_id);
        $this->assertSame($manager->id, $task->responsible_id);
        $this->assertStringStartsWith('Перезвонить: ', $task->title);

        /* Повторный звонок с того же номера — к тому же лиду, нового не заводим. */
        $this->hook(['event' => 'start', 'call_id' => 'c-3', 'direction' => 'in', 'phone' => '+7 927 555 00 11'])->assertOk();
        $this->assertSame(1, CrmLead::query()->count());
        $this->assertSame($lead->id, Call::query()->where('external_id', 'c-3')->value('lead_id'));
    }

    public function test_auto_lead_is_off_by_default(): void
    {
        $this->leadPipeline();
        $this->hook(['event' => 'start', 'call_id' => 'c-4', 'direction' => 'in', 'phone' => '89275550011'])->assertOk();
        $this->assertSame(0, CrmLead::query()->count());
    }

    public function test_dial_without_provider_says_not_connected(): void
    {
        $me = $this->user('Анна', 'staff', '44');
        $this->actingAs($me)->postJson('/api/telephony/dial', ['phone' => '+79171234567'])->assertStatus(409)
            ->assertJsonFragment(['message' => 'Телефония не подключена: провайдер не выбран. Администратор подключает её в «Настройках», вкладка «Телефония».']);
        config(['telephony.driver' => 'rostelecom']);
        $this->actingAs($me)->postJson('/api/telephony/dial', ['phone' => '+79171234567'])->assertStatus(409);
    }

    public function test_rostelecom_signed_events_and_click_to_call(): void
    {
        config(['telephony.rostelecom.client_id' => 'cid', 'telephony.rostelecom.sign_key' => 'key', 'telephony.driver' => 'rostelecom']);
        $manager = $this->user('Анна', 'staff', '201');
        $contact = CrmContact::query()->create(['name' => 'Пётр', 'phones' => [['value' => '89171234567']], 'responsible_id' => $manager->id]);
        $send = function (array $body, ?string $sign = null, string $method = 'call_events') {
            $json = json_encode($body, JSON_UNESCAPED_UNICODE);

            return $this->call('POST', '/api/telephony/hook/rostelecom/'.$method, [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_X_CLIENT_ID' => 'cid',
                'HTTP_X_CLIENT_SIGN' => $sign ?? hash('sha256', 'cid'.$json.'key'),
            ], $json);
        };
        $send(['session_id' => 's1', 'type' => 'incoming', 'state' => 'new', 'from_number' => 'sip:79171234567@10.0.0.1'], 'bad')->assertStatus(403);
        $send(['from_number' => 'sip:79171234567@10.0.0.1', 'request_number' => 'sip:73472532000@10.0.0.1'], null, 'get_number_info')
            ->assertOk()->assertJsonPath('PIN', '201')->assertJsonPath('displayName', 'Пётр');
        $send(['session_id' => 's1', 'timestamp' => '2026-11-30 15:00:00.000', 'type' => 'incoming', 'state' => 'new', 'from_number' => 'sip:79171234567@10.0.0.1', 'request_number' => 'sip:73472532000@10.0.0.1'])->assertOk()->assertJsonPath('result', 0);
        $send(['session_id' => 's1', 'timestamp' => '2026-11-30 15:00:05.000', 'type' => 'incoming', 'state' => 'connected', 'from_number' => 'sip:79171234567@10.0.0.1', 'request_pin' => '201'])->assertOk();
        $send(['session_id' => 's1', 'timestamp' => '2026-11-30 15:02:05.000', 'type' => 'incoming', 'state' => 'end', 'is_record' => 'true'])->assertOk();
        $send(['session_id' => 's2', 'type' => 'internal', 'state' => 'new'])->assertOk();
        $call = Call::query()->sole();
        $this->assertSame(['in', 'answered', 120, $contact->id, $manager->id, 's1', '2026-11-30 12:00:00'],
            [$call->direction, $call->status, $call->duration, $call->contact_id, $call->user_id, $call->record_id, $call->started_at->utc()->format('Y-m-d H:i:s')]);

        Http::fake(['api.cloudpbx.rt.ru/call_back' => Http::response(['result' => 0, 'resultMessage' => '', 'session_id' => 's9']),
            'api.cloudpbx.rt.ru/get_record' => Http::response(['result' => 0, 'url' => 'https://api.cloudpbx.rt.ru/records/x'])]);
        $this->actingAs($manager)->postJson('/api/telephony/dial', ['phone' => '8 917 123-45-67'])->assertOk()->assertJsonPath('data.id', 's9');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/call_back')
            && $request->header('X-Client-Sign')[0] === hash('sha256', 'cid'.$request->body().'key')
            && $request->data() === ['request_number' => '+79171234567', 'from_pin' => '201']);
        $this->actingAs($manager)->get("/api/telephony/calls/{$call->id}/record")->assertRedirect('https://api.cloudpbx.rt.ru/records/x');
    }

    public function test_settings_lines_and_exts_for_managers_only(): void
    {
        $admin = $this->user('Админ', 'admin');
        $staff = $this->user('Сотрудник');
        $this->actingAs($staff)->getJson('/api/telephony/settings')->assertStatus(403);
        $this->actingAs($admin)->postJson('/api/telephony/lines', ['number' => '78007003135', 'title' => '8 800', 'provider' => 'rostelecom', 'userId' => $staff->id])->assertOk()
            ->assertJsonPath('data.lines.0.number', '78007003135');
        $this->actingAs($admin)->patchJson('/api/telephony/settings', ['driver' => 'rostelecom', 'auto_lead' => true, 'exts' => [$staff->id => '55']])->assertOk()
            ->assertJsonPath('data.driver', 'rostelecom')->assertJsonPath('data.autoLead', true);
        $this->assertSame('55', $staff->fresh()->phone_ext);
        $this->actingAs($admin)->patchJson('/api/telephony/settings', ['exts' => [$staff->id => '55', $admin->id => '55']])->assertStatus(422);
    }

    private function deal(string $title, int $companyId, int $responsible): CrmDeal
    {
        (new BitrixImport)->run(json_decode(file_get_contents(database_path('bitrix24/deal-stages.json')), true), []);
        $pipeline = \App\Models\CrmPipeline::query()->where('entity', 'deal')->first() ?? \App\Models\CrmPipeline::query()->first();

        return CrmDeal::query()->create(['title' => $title, 'pipeline_id' => $pipeline->id, 'stage_id' => $pipeline->stages()->first()->id, 'company_id' => $companyId, 'responsible_id' => $responsible]);
    }
}
