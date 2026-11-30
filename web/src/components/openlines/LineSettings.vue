<!-- Настройки открытых линий: очередь операторов и распределение, CRM,
     тексты автоответов, рабочее время, оценка, вид виджета, сайты и код
     вставки, Telegram-бот. Сервер — PATCH openlines/lines/{id}. -->
<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { Plus, ArrowUp, ArrowDown, X, Copy, Trash2 } from "@lucide/vue";
import UiSelect from "../UiSelect.vue";
import Checkbox from "../Checkbox.vue";
import { api, ApiError } from "../../lib/api";
import { people, loadPeople } from "../../lib/messenger";
import { toast } from "../../lib/toast";
import { QUEUE_LABEL, type LineFull } from "../../lib/openlines";

const emit = defineEmits<{ changed: [] }>();
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
if (!people.size) loadPeople().catch(() => undefined);

const lines = ref<LineFull[]>([]);
const current = ref(0);
const form = ref<LineFull | null>(null);
const sitesText = ref("");
const tgToken = ref("");
const saving = ref(false);

async function load(select?: number) {
  try {
    const out = await api<{ lines: LineFull[] }>("GET", "openlines/lines");
    lines.value = out.lines;
    current.value = select ?? (lines.value.some((l) => l.id === current.value) ? current.value : lines.value[0]?.id ?? 0);
  } catch (error) {
    fail(error);
  }
}
load();
watch([current, lines], () => {
  const line = lines.value.find((l) => l.id === current.value);
  form.value = line ? JSON.parse(JSON.stringify(line)) : null;
  sitesText.value = line?.sites.join("\n") ?? "";
  tgToken.value = "";
});

async function add() {
  const title = prompt("Название линии");
  if (!title?.trim()) return;
  try {
    const line = await api<LineFull>("POST", "openlines/lines", { title: title.trim() });
    await load(line.id);
    emit("changed");
  } catch (error) {
    fail(error);
  }
}

async function save() {
  const f = form.value;
  if (!f) return;
  saving.value = true;
  try {
    const body: Record<string, unknown> = {
      title: f.title, active: f.active, queue_type: f.queue_type, queue_time: Number(f.queue_time) || 60, crm_mode: f.crm_mode,
      sites: sitesText.value.split(/[\s,]+/).map((s) => s.trim()).filter(Boolean),
      operators: f.operators, texts: f.texts, widget: f.widget,
      options: { welcome: f.options.welcome, vote: f.options.vote, auto_close_time: Math.round(Number(autoCloseHours.value) * 3600) || 0 },
      worktime: f.worktime,
    };
    if (tgToken.value.trim()) body.telegram_token = tgToken.value.trim();
    await api<LineFull>("PATCH", `openlines/lines/${f.id}`, body);
    await load(f.id);
    emit("changed");
    toast("Сохранено");
  } catch (error) {
    fail(error);
  } finally {
    saving.value = false;
  }
}
async function disconnectTelegram() {
  if (!form.value || !confirm("Отключить Telegram-бота от линии?")) return;
  await api("PATCH", `openlines/lines/${form.value.id}`, { telegram_token: null }).catch(fail);
  await load(form.value.id);
}
async function remove() {
  const f = form.value;
  if (!f || !confirm(`Удалить линию «${f.title}»?`)) return;
  try {
    await api("DELETE", `openlines/lines/${f.id}`);
    await load();
    emit("changed");
  } catch (error) {
    fail(error);
  }
}

/* Очередь операторов. */
const addOperator = ref<number | null>(null);
const staffOptions = computed(() => [...people.values()].filter((p) => p.active && !form.value?.operators.includes(p.id)).sort((a, b) => a.name.localeCompare(b.name, "ru")).map((p) => ({ value: p.id, label: p.name })));
watch(addOperator, (id) => {
  if (id && form.value) form.value.operators.push(id);
  addOperator.value = null;
});
function move(i: number, by: number) {
  const list = form.value!.operators;
  const j = i + by;
  if (j < 0 || j >= list.length) return;
  [list[i], list[j]] = [list[j], list[i]];
}

const autoCloseHours = ref(0);
watch(form, (f) => (autoCloseHours.value = f ? Math.round((f.options.auto_close_time || 0) / 360) / 10 : 0));

const DAYS = [["MO", "Пн"], ["TU", "Вт"], ["WE", "Ср"], ["TH", "Чт"], ["FR", "Пт"], ["SA", "Сб"], ["SU", "Вс"]];
function toggleDay(day: string) {
  const list = form.value!.worktime.dayoff;
  const i = list.indexOf(day);
  if (i >= 0) list.splice(i, 1);
  else list.push(day);
}
const holidaysText = computed({
  get: () => form.value?.worktime.holidays.join(", ") ?? "",
  set: (value) => form.value && (form.value.worktime.holidays = value.split(/[\s,]+/).filter((d) => /^\d{2}\.\d{2}$/.test(d))),
});

const TEXTS: [string, string][] = [
  ["welcome", "Приветствие на первое сообщение"],
  ["offline", "Ответ в нерабочее время"],
  ["close", "Сообщение при закрытии диалога"],
  ["auto_close", "Сообщение при автозакрытии"],
  ["vote", "Просьба оценить"],
  ["vote_like", "Ответ на хорошую оценку"],
  ["vote_dislike", "Ответ на плохую оценку"],
];
const copy = (text: string) => navigator.clipboard?.writeText(text).then(() => toast("Код скопирован"));
</script>

<template>
  <div class="flex min-h-0 flex-col gap-4 p-4 md:flex-row">
    <nav class="flex shrink-0 flex-col gap-1 md:w-56">
      <button
        v-for="line in lines"
        :key="line.id"
        type="button"
        class="flex items-center gap-2 rounded-xl px-3 py-2 text-left text-sm transition hover:bg-default"
        :class="line.id === current ? 'bg-default font-medium' : ''"
        @click="current = line.id"
      >
        <span class="size-2.5 shrink-0 rounded-full" :style="{ background: line.widget.color }" />
        <span class="min-w-0 flex-1 truncate" :class="line.active ? '' : 'text-muted line-through'">{{ line.title }}</span>
      </button>
      <button type="button" class="button button--ghost button--sm mt-1 justify-start gap-1.5" @click="add"><Plus class="size-4" />Новая линия</button>
    </nav>

    <form v-if="form" class="min-w-0 flex-1 space-y-6" @submit.prevent="save">
      <section class="space-y-3">
        <div class="flex flex-wrap items-center gap-3">
          <input v-model="form.title" class="input min-w-0 flex-1 text-base font-medium" maxlength="250" aria-label="Название линии" />
          <Checkbox v-model="form.active" label="Линия работает" />
        </div>
        <p v-if="form.bitrixId" class="text-xs text-muted">Перенесена из Битрикс24 (линия №{{ form.bitrixId }}). Диалогов: {{ form.sessions }}.</p>
      </section>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">Очередь и распределение</h3>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="space-y-1 text-sm"><span class="text-muted">Как распределять</span>
            <UiSelect v-model="form.queue_type" :options="Object.entries(QUEUE_LABEL).map(([value, label]) => ({ value, label }))" />
          </label>
          <label class="space-y-1 text-sm"><span class="text-muted">Не принял за, секунд — следующему</span>
            <input v-model.number="form.queue_time" type="number" min="10" max="3600" class="input w-full" />
          </label>
        </div>
        <ol class="space-y-1">
          <li v-for="(id, i) in form.operators" :key="id" class="flex items-center gap-2 rounded-lg bg-default/50 px-3 py-1.5 text-sm">
            <span class="w-5 text-xs text-muted tabular-nums">{{ i + 1 }}</span>
            <span class="min-w-0 flex-1 truncate">{{ people.get(id)?.name ?? `Сотрудник №${id}` }}</span>
            <button type="button" class="text-muted hover:text-foreground" aria-label="Выше" @click="move(i, -1)"><ArrowUp class="size-4" /></button>
            <button type="button" class="text-muted hover:text-foreground" aria-label="Ниже" @click="move(i, 1)"><ArrowDown class="size-4" /></button>
            <button type="button" class="text-muted hover:text-danger" aria-label="Убрать из очереди" @click="form.operators.splice(i, 1)"><X class="size-4" /></button>
          </li>
          <li v-if="!form.operators.length" class="text-sm text-muted">В очереди никого — диалоги увидят только те, кому видны все линии.</li>
        </ol>
        <UiSelect v-model="addOperator" :options="staffOptions" placeholder="Добавить оператора…" class="w-full sm:w-80" />
      </section>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">CRM и закрытие</h3>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="space-y-1 text-sm"><span class="text-muted">По первому сообщению</span>
            <UiSelect v-model="form.crm_mode" :options="[{ value: 'lead', label: 'Создавать лид' }, { value: 'none', label: 'Ничего не создавать' }]" />
          </label>
          <label class="space-y-1 text-sm"><span class="text-muted">Закрывать молчащий диалог через, часов (0 — нет)</span>
            <input v-model.number="autoCloseHours" type="number" min="0" step="0.5" class="input w-full" />
          </label>
        </div>
        <div class="flex flex-wrap gap-4">
          <Checkbox v-model="form.options.welcome" label="Отправлять приветствие" />
          <Checkbox v-model="form.options.vote" label="Просить оценку после закрытия" />
        </div>
      </section>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">Рабочее время</h3>
        <Checkbox v-model="form.worktime.enabled" label="Учитывать рабочее время (вне его — ответ «нерабочее время»)" />
        <div v-if="form.worktime.enabled" class="flex flex-wrap items-end gap-3 text-sm">
          <label class="space-y-1"><span class="text-muted">С</span><input v-model="form.worktime.from" class="input w-24" placeholder="09:00" /></label>
          <label class="space-y-1"><span class="text-muted">До</span><input v-model="form.worktime.to" class="input w-24" placeholder="18:00" /></label>
          <label class="space-y-1"><span class="text-muted">Пояс</span><input v-model="form.worktime.timezone" class="input w-44" placeholder="Europe/Moscow" /></label>
          <div class="space-y-1"><span class="block text-muted">Выходные</span>
            <div class="toggle-button-group toggle-button-group--horizontal">
              <button v-for="[key, label] in DAYS" :key="key" type="button" class="toggle-button toggle-button--sm" :data-selected="form.worktime.dayoff.includes(key) ? 'true' : undefined" @click="toggleDay(key)">{{ label }}</button>
            </div>
          </div>
          <label class="space-y-1"><span class="text-muted">Праздники (ДД.ММ через запятую)</span><input v-model="holidaysText" class="input w-64" placeholder="01.01, 08.03" /></label>
        </div>
      </section>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">Тексты</h3>
        <label v-for="[key, label] in TEXTS" :key="key" class="block space-y-1 text-sm">
          <span class="text-muted">{{ label }}</span>
          <textarea v-model="form.texts[key]" rows="2" class="textarea textarea--full-width text-sm" maxlength="2000" />
        </label>
      </section>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">Виджет на сайте</h3>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="space-y-1 text-sm"><span class="text-muted">Заголовок окна</span><input v-model="form.widget.title" class="input w-full" maxlength="100" /></label>
          <label class="space-y-1 text-sm"><span class="text-muted">Подзаголовок</span><input v-model="form.widget.subtitle" class="input w-full" maxlength="200" /></label>
          <label class="space-y-1 text-sm"><span class="text-muted">Надпись на кнопке</span><input v-model="form.widget.button" class="input w-full" maxlength="60" /></label>
          <label class="space-y-1 text-sm"><span class="text-muted">Имя оператора для посетителя (пусто — настоящее имя)</span><input v-model="form.widget.operator_name" class="input w-full" maxlength="60" /></label>
          <label class="space-y-1 text-sm"><span class="text-muted">Цвет</span>
            <span class="flex items-center gap-2"><input v-model="form.widget.color" type="color" class="h-9 w-12 cursor-pointer rounded-lg border border-separator bg-transparent" /><input v-model="form.widget.color" class="input w-28 font-mono" maxlength="7" /></span>
          </label>
          <label class="space-y-1 text-sm"><span class="text-muted">Угол</span>
            <UiSelect v-model="form.widget.position" :options="[{ value: 'right', label: 'Справа внизу' }, { value: 'left', label: 'Слева внизу' }]" />
          </label>
        </div>
        <Checkbox v-model="form.widget.ask_contacts" label="После первого сообщения предлагать оставить имя и телефон" />
        <label class="block space-y-1 text-sm">
          <span class="text-muted">Сайты, где можно открыть виджет (домен в строке; пусто — на любом)</span>
          <textarea v-model="sitesText" rows="3" class="textarea textarea--full-width font-mono text-sm" placeholder="korzilla.ru&#10;shop.korzilla.ru" />
        </label>
        <div class="space-y-1 text-sm">
          <span class="text-muted">Код для сайта — вставить перед &lt;/body&gt;</span>
          <div class="flex items-start gap-2">
            <code class="block min-w-0 flex-1 rounded-lg bg-default px-3 py-2 font-mono text-xs break-all select-all">{{ form.snippet }}</code>
            <button type="button" class="button button--secondary button--sm button--icon-only" aria-label="Скопировать код" @click="copy(form.snippet)"><Copy class="size-4" /></button>
          </div>
        </div>
      </section>

      <section class="space-y-3">
        <h3 class="text-sm font-semibold">Telegram-бот</h3>
        <p v-if="form.telegram.connected" class="text-sm">
          Подключён<template v-if="form.telegram.bot"> — @{{ form.telegram.bot }}</template>.
          <button type="button" class="ml-2 text-danger hover:underline" @click="disconnectTelegram">Отключить</button>
        </p>
        <p v-if="form.telegram.error" class="text-sm text-danger">{{ form.telegram.error }}</p>
        <label class="block space-y-1 text-sm">
          <span class="text-muted">{{ form.telegram.connected ? 'Заменить токен бота' : 'Токен бота от @BotFather' }}</span>
          <input v-model="tgToken" class="input w-full font-mono" autocomplete="off" placeholder="123456789:AA…" />
        </label>
      </section>

      <div class="sticky bottom-0 flex items-center gap-2 border-t border-separator bg-surface py-3">
        <button type="submit" class="button button--primary" :disabled="saving">Сохранить</button>
        <button v-if="!form.sessions" type="button" class="button button--ghost ml-auto gap-1.5 text-danger" @click="remove"><Trash2 class="size-4" />Удалить линию</button>
      </div>
    </form>
    <p v-else class="flex-1 py-10 text-center text-sm text-muted">Линий пока нет</p>
  </div>
</template>
