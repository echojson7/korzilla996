<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\Department;
use App\Models\RequestItem;
use App\Models\RequestType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RequestTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, string $role = 'staff', ?string $department = null): User
    {
        return User::query()->create(['name' => $name, 'email' => mb_strtolower(str_replace(' ', '.', $name)).'@k.ru', 'password' => 'secret-pass-123', 'role' => $role, 'department' => $department, 'is_active' => true]);
    }

    private function type(string $key): RequestType
    {
        return RequestType::query()->where('key', $key)->firstOrFail();
    }

    private function roles(string $key, array $roles): void
    {
        $type = $this->type($key);
        $all = $type->roles;
        foreach ($roles as $role => $ids) {
            $all[$role]['users'] = $ids;
        }
        $type->update(['roles' => $all]);
    }

    public function test_vacation_goes_through_boss_director_and_bookkeeper(): void
    {
        $owner = $this->user('Владелец Портала', 'owner', 'Дирекция');
        $boss = $this->user('Борис Начальник', 'staff', 'Продажи');
        $anna = $this->user('Анна Иванова', 'staff', 'Продажи');
        $book = $this->user('Вера Бухгалтер', 'staff', 'Бухгалтерия');
        $sales = Department::query()->where('name', 'Продажи')->first();
        $top = Department::query()->where('name', 'Дирекция')->first();
        $sales->forceFill(['head_id' => $boss->id, 'parent_id' => $top->id])->save();
        $top->forceFill(['head_id' => $owner->id])->save();
        $this->roles('vacation', ['manager' => [$owner->id], 'bookkeeper' => [$book->id]]);

        $type = $this->type('vacation');
        $this->actingAs($anna)->postJson('/api/requests', ['type' => $type->id, 'values' => ['date_from' => '2026-12-10'], 'submit' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['values.date_to']);
        $this->postJson('/api/requests', ['type' => $type->id, 'values' => ['date_from' => '2026-12-10', 'date_to' => '2026-12-01']])
            ->assertStatus(422);

        $made = $this->postJson('/api/requests', ['type' => $type->id, 'values' => ['date_from' => '2026-12-10', 'date_to' => '2026-12-24', 'comment' => 'На море'], 'submit' => true])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
        $this->assertSame('Анна Иванова — отпуск с 10.12.2026 по 24.12.2026', $made['title']);
        $this->assertSame(['Руководитель: Продажи', 'Утверждение руководством', 'Оформить отпуск: приказ и отпускные'], array_column($made['steps'], 'title'));
        $id = $made['id'];

        /* Не своя очередь — нельзя. */
        $this->actingAs($owner)->postJson("/api/requests/{$id}/decide", ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($boss)->getJson('/api/requests?box=approve')->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.myTurn', true);
        $this->getJson('/api/requests/counter')->assertJsonPath('data.approve', 1);
        $this->postJson("/api/requests/{$id}/decide", ['decision' => 'rejected'])->assertStatus(422)->assertJsonValidationErrors('comment');
        $this->postJson("/api/requests/{$id}/decide", ['decision' => 'approved', 'comment' => 'Хорошего отдыха'])->assertOk()
            ->assertJsonPath('data.stage', 'Утверждение руководством');
        $this->actingAs($owner)->postJson("/api/requests/{$id}/decide", ['decision' => 'approved'])->assertOk();
        $this->actingAs($book)->postJson("/api/requests/{$id}/decide", ['decision' => 'approved'])->assertStatus(422);
        $this->postJson("/api/requests/{$id}/decide", ['decision' => 'done'])->assertOk()->assertJsonPath('data.status', 'approved');

        /* Уведомления — в чат «Заявки» автора. */
        $chat = Chat::query()->where('entity', 'process:requests-'.$anna->id)->first();
        $this->assertNotNull($chat);
        $this->assertStringContainsString('утверждена', $chat->messages()->latest('id')->value('body'));

        /* Чужую заявку сотрудник без права «все» не видит. */
        $other = $this->user('Олег Посторонний', 'staff', 'Склад');
        $this->actingAs($other)->getJson("/api/requests/{$id}")->assertForbidden();
        $this->getJson('/api/requests?box=all')->assertForbidden();
        $this->actingAs($owner)->getJson('/api/requests?box=all')->assertJsonPath('data.total', 1);
    }

    public function test_director_author_skips_chain_and_reject_back_returns_step(): void
    {
        Storage::fake('local');
        $owner = $this->user('Владелец Портала', 'owner');
        $book = $this->user('Вера Бухгалтер');
        $this->roles('trip', ['manager' => [$owner->id], 'bookkeeper' => [$book->id]]);
        $type = $this->type('trip');

        $made = $this->actingAs($owner)->postJson('/api/requests', ['type' => $type->id, 'values' => [
            'place' => 'Казань', 'date_from' => '2026-12-01', 'date_to' => '2026-12-03', 'purpose' => 'Выставка',
        ], 'submit' => true])->assertCreated()->json('data');
        $this->assertSame('Бухгалтерия: ознакомиться с командировкой', $made['steps'][0]['title']);
        $id = $made['id'];

        $this->actingAs($book)->postJson("/api/requests/{$id}/decide", ['decision' => 'done'])->assertOk();
        /* Шаг автора: без документов не закрыть. */
        $this->actingAs($owner)->postJson("/api/requests/{$id}/decide", ['decision' => 'done'])->assertStatus(422);
        $this->postJson("/api/requests/{$id}/files", ['field' => 'documents', 'files' => [UploadedFile::fake()->create('чек.pdf', 10, 'application/pdf')]])->assertCreated();
        $this->postJson("/api/requests/{$id}/decide", ['decision' => 'done'])->assertOk()->assertJsonPath('data.stage', 'Проверка отчётных документов');
        $this->actingAs($book)->postJson("/api/requests/{$id}/decide", ['decision' => 'rejected', 'comment' => 'Нет билетов'])->assertOk()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.stage', 'Предоставить отчётные документы');
        $this->actingAs($owner)->postJson("/api/requests/{$id}/decide", ['decision' => 'done'])->assertOk();
        $this->actingAs($book)->postJson("/api/requests/{$id}/decide", ['decision' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_outgoing_number_and_withdraw_and_draft(): void
    {
        $owner = $this->user('Владелец Портала', 'owner');
        $reg = $this->user('Рита Реестр');
        $anna = $this->user('Анна Иванова');
        $this->roles('outgoing', ['registrar' => [$reg->id]]);
        $type = $this->type('outgoing');

        $made = $this->actingAs($anna)->postJson('/api/requests', ['type' => $type->id, 'values' => ['doc_date' => '2026-11-30', 'about' => 'Письмо в банк'], 'submit' => true])
            ->assertCreated()->json('data');
        $this->assertSame('Исходящий документ от 30.11.2026', $made['title']);
        $this->actingAs($reg)->postJson("/api/requests/{$made['id']}/decide", ['decision' => 'done'])->assertStatus(422);
        $this->postJson("/api/requests/{$made['id']}/decide", ['decision' => 'done', 'values' => ['number' => '45/11']])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.title', 'Исходящий документ №45/11 от 30.11.2026');

        /* Черновик: правка, удаление; отзыв с согласования. */
        $draft = $this->actingAs($anna)->postJson('/api/requests', ['type' => $type->id, 'values' => []])->assertCreated()->json('data');
        $this->assertSame('draft', $draft['status']);
        $this->patchJson("/api/requests/{$draft['id']}", ['values' => ['doc_date' => '2026-12-01']])->assertOk();
        $this->postJson("/api/requests/{$draft['id']}/submit")->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson("/api/requests/{$draft['id']}/withdraw", ['comment' => 'Передумала'])->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->assertSame(0, $this->actingAs($reg)->getJson('/api/requests/counter')->json('data.approve'));

        $empty = $this->actingAs($anna)->postJson('/api/requests', ['type' => $type->id])->json('data');
        $this->deleteJson("/api/requests/{$empty['id']}")->assertNoContent();
        $this->assertSame(2, RequestItem::query()->count());

        /* Права: роль без «подавать» — нельзя. */
        \App\Models\Role::query()->where('key', 'staff')->first()->update(['permissions' => ['requests' => ['view' => 'own', 'create' => 'none']]]);
        $this->actingAs($anna->fresh())->postJson('/api/requests', ['type' => $type->id])->assertForbidden();
    }
}
