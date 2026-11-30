<!-- Настройки → «Телефония»: провайдер для звонков из портала, адреса
     вебхука для АТС, автосоздание лидов и задач, линии компании и
     внутренние номера сотрудников. Ключи провайдера живут только в .env
     сервера: здесь видно лишь, заданы ли они. Сервер — TelephonyController. -->
<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { Copy, Plus, Save, Trash2, Check, TriangleAlert } from "@lucide/vue";
import UiSelect from "../UiSelect.vue";
import Checkbox from "../Checkbox.vue";
import { api, ApiError } from "../../lib/api";
import { toast } from "../../lib/toast";
import { copy } from "../crm/links";

interface Line { id: number; number: string; title: string | null; provider: string | null; userId: number | null; active: boolean; externalId: string | null }
interface State {
  driver: string; autoLead: boolean; missedTask: boolean; secret: boolean; calls: number;
  drivers: { key: string; title: string; ready: boolean; hook: string }[];
  lines: Line[]; users: { id: number; name: string; ext: string | null }[];
}

const state = ref<State | null>(null);
const failed = ref("");
const busy = ref(false);
const exts = reactive<Record<number, string>>({});
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Нет связи с сервером", "danger");

function fill(next: State) {
  state.value = next;
  for (const one of next.users) exts[one.id] = one.ext ?? "";
}
onMounted(async () => {
  try {
    fill(await api<State>("GET", "telephony/settings"));
  } catch (error) {
    failed.value = error instanceof ApiError && error.status === 403 ? "Только для владельца и администраторов" : "Не получилось загрузить настройки";
  }
});

async function send(method: string, path: string, body?: unknown, done = "Сохранено") {
  busy.value = true;
  try {
    fill(await api<State>(method, path, body));
    toast(done, "success");
    return true;
  } catch (error) {
    fail(error);
    return false;
  } finally {
    busy.value = false;
  }
}

const driverOptions = computed(() => [{ value: "none", label: "Не подключена" }, ...(state.value?.drivers ?? []).map((one) => ({ value: one.key, label: one.title }))]);
const providerOptions = computed(() => [{ value: null, label: "Как в общих настройках" }, ...(state.value?.drivers ?? []).map((one) => ({ value: one.key, label: one.title }))]);
const userOptions = computed(() => [{ value: null, label: "Никто (по ответственному)" }, ...(state.value?.users ?? []).map((one) => ({ value: one.id, label: one.name }))]);
const current = computed(() => state.value?.drivers.find((one) => one.key === state.value?.driver) ?? null);

const fresh = reactive({ number: "", title: "" });
async function addLine() {
  if (!fresh.number.trim()) return toast("Укажите номер линии", "danger");
  if (await send("POST", "telephony/lines", { number: fresh.number, title: fresh.title || null }, "Линия добавлена")) Object.assign(fresh, { number: "", title: "" });
}
const saveLine = (one: Line, patch: Partial<Line>) => send("PATCH", `telephony/lines/${one.id}`, { ...one, ...patch });
function dropLine(one: Line) {
  if (confirm(`Удалить линию ${one.title || one.number}? Звонки в журнале останутся.`)) send("DELETE", `telephony/lines/${one.id}`, undefined, "Линия удалена");
}
const extsChanged = computed(() => (state.value?.users ?? []).some((one) => (one.ext ?? "") !== exts[one.id]));
const copied = (text: string) => copy(text, () => toast("Скопировано", "success"));
</script>

<template>
  <p v-if="failed" class="on-photo py-16 text-center">{{ failed }}</p>
  <p v-else-if="!state" class="on-photo py-16 text-center">Загрузка…</p>
  <div v-else class="flex max-w-4xl flex-col gap-3">
    <section class="sheet flex flex-col gap-4 rounded-2xl p-5 shadow-surface">
      <div>
        <h2 class="text-base font-semibold">Провайдер</h2>
        <p class="text-sm text-muted">Через него портал звонит клиенту по щелчку на номере. Ключи доступа задаются в .env сервера, в базе портала их нет.</p>
      </div>
      <label class="flex max-w-md flex-col gap-1 text-sm">Звонки из портала
        <UiSelect :model-value="state.driver" :options="driverOptions" :disabled="busy" aria-label="Провайдер" @update:model-value="(value) => send('PATCH', 'telephony/settings', { driver: value })" />
      </label>
      <p v-if="current && !current.ready" class="flex items-start gap-2 rounded-xl bg-warning/10 px-3 py-2 text-sm"><TriangleAlert class="mt-0.5 size-4 shrink-0 text-warning" />Ключи провайдера в .env не заданы — звонок из портала ответит «телефония не подключена».</p>
      <div class="flex flex-col gap-2">
        <p class="text-sm font-medium">Адрес для событий АТС (вебхук)</p>
        <p v-if="!state.secret" class="flex items-start gap-2 rounded-xl bg-warning/10 px-3 py-2 text-sm"><TriangleAlert class="mt-0.5 size-4 shrink-0 text-warning" />Не задан TELEPHONY_WEBHOOK_SECRET в .env — своя АТС (общий формат) не сможет присылать события.</p>
        <div v-for="one in state.drivers" :key="one.key" class="flex flex-wrap items-center gap-2 rounded-xl border border-separator px-3 py-2 text-sm">
          <span class="w-56 shrink-0 font-medium">{{ one.title }}</span>
          <code class="min-w-0 flex-1 truncate text-xs">{{ one.hook }}</code>
          <span class="chip chip--sm chip--soft" :class="one.ready ? 'chip--success' : 'chip--default'"><Check v-if="one.ready" class="size-3" /><span class="chip__label">{{ one.ready ? "ключи заданы" : "нет ключей" }}</span></span>
          <button type="button" class="button button--ghost button--sm button--icon-only" aria-label="Скопировать адрес" @click="copied(one.hook)"><Copy class="size-4" /></button>
        </div>
        <p class="text-xs text-muted">Ростелеком: адрес — в «Адрес внешней системы» услуги «Интеграционный API» в кабинете ВАТС. Своя АТС: формат событий — в docs/telephony.md репозитория.</p>
      </div>
      <div class="flex flex-col gap-2 text-sm">
        <label class="flex items-center gap-2"><Checkbox :model-value="state.autoLead" :disabled="busy" label="Создавать лид" @update:model-value="(value) => send('PATCH', 'telephony/settings', { auto_lead: value })" />Создавать лид, если входящий номер не найден в CRM</label>
        <label class="flex items-center gap-2"><Checkbox :model-value="state.missedTask" :disabled="busy" label="Задача на пропущенный" @update:model-value="(value) => send('PATCH', 'telephony/settings', { missed_task: value })" />Ставить задачу «Перезвонить» на пропущенный входящий</label>
      </div>
    </section>

    <section class="sheet overflow-hidden rounded-2xl shadow-surface">
      <div class="px-5 pt-4 pb-2">
        <h2 class="text-base font-semibold">Линии</h2>
        <p class="text-sm text-muted">Номера компании. Если АТС не сообщила внутренний номер, звонок на линию показывается выбранному сотруднику.</p>
      </div>
      <div v-for="one in state.lines" :key="one.id" class="grid grid-cols-1 items-center gap-2 border-t border-separator px-5 py-2.5 md:grid-cols-[150px_minmax(0,1fr)_200px_200px_auto]" :class="one.active ? '' : 'opacity-60'">
        <input :value="one.number" class="input input--sm tabular-nums" aria-label="Номер" @change="(e) => saveLine(one, { number: (e.target as HTMLInputElement).value })" />
        <input :value="one.title ?? ''" class="input input--sm" placeholder="Подпись" aria-label="Подпись" @change="(e) => saveLine(one, { title: (e.target as HTMLInputElement).value || null })" />
        <UiSelect :model-value="one.provider" :options="providerOptions" size="sm" aria-label="Провайдер линии" @update:model-value="(value) => saveLine(one, { provider: value })" />
        <UiSelect :model-value="one.userId" :options="userOptions" size="sm" aria-label="Кто принимает" @update:model-value="(value) => saveLine(one, { userId: value })" />
        <div class="flex items-center gap-1">
          <Checkbox :model-value="one.active" label="Включена" @update:model-value="(value) => saveLine(one, { active: value })" />
          <button type="button" class="button button--ghost button--sm button--icon-only text-danger" aria-label="Удалить линию" @click="dropLine(one)"><Trash2 class="size-4" /></button>
        </div>
      </div>
      <form class="flex flex-wrap items-center gap-2 border-t border-separator px-5 py-3" @submit.prevent="addLine">
        <input v-model="fresh.number" class="input input--sm w-44 tabular-nums" placeholder="Номер, например 78007003135" aria-label="Новая линия: номер" />
        <input v-model="fresh.title" class="input input--sm min-w-0 flex-1" placeholder="Подпись: «8 800», «Билайн, отдел продаж»" aria-label="Новая линия: подпись" />
        <button type="submit" class="button button--secondary button--sm" :disabled="busy"><Plus class="size-4" />Линия</button>
      </form>
    </section>

    <section class="sheet overflow-hidden rounded-2xl shadow-surface">
      <div class="flex items-start gap-3 px-5 pt-4 pb-2">
        <div class="min-w-0 flex-1">
          <h2 class="text-base font-semibold">Внутренние номера</h2>
          <p class="text-sm text-muted">Как в АТС: по нему портал узнаёт, кому звонят, и с какого телефона звонить по щелчку.</p>
        </div>
        <button type="button" class="button button--primary button--sm" :disabled="busy || !extsChanged" @click="send('PATCH', 'telephony/settings', { exts })"><Save class="size-4" />Сохранить</button>
      </div>
      <div class="grid grid-cols-1 gap-x-6 border-t border-separator px-5 py-2 sm:grid-cols-2">
        <label v-for="one in state.users" :key="one.id" class="flex items-center gap-3 py-1.5 text-sm">
          <span class="min-w-0 flex-1 truncate">{{ one.name }}</span>
          <input v-model="exts[one.id]" class="input input--sm w-24 tabular-nums" inputmode="numeric" maxlength="20" placeholder="—" :aria-label="`Внутренний номер: ${one.name}`" />
        </label>
      </div>
    </section>
    <p class="px-1 text-xs on-photo">В журнале звонков портала: {{ state.calls }}.</p>
  </div>
</template>
