<!-- Карточка заявки: статус и этап, поля, маршрут согласования (кто, что
     решил, с каким комментарием), действие для того, чья сейчас очередь
     (Согласовать / Отклонить / Выполнено / заполнить поля), история и
     комментарии. Черновик автор правит здесь же и отправляет. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { Check, X, CircleCheck, CircleX, Clock, CircleDashed, Undo2, Send, Trash2, FileText, MessageSquare, CornerDownLeft } from "@lucide/vue";
import ChatFace from "../messenger/ChatFace.vue";
import RequestForm from "./RequestForm.vue";
import {
  getRequest, saveDraft, submitRequest, deleteRequest, decide, withdraw, comment as sendComment, addFiles, deleteFile,
  STATUS, type RequestFull, type RequestField, type RequestFileItem, type RequestStepItem,
} from "../../lib/requests";
import { person, nameOf, taskStore } from "../../lib/tasks";
import { apiUrl, ApiError } from "../../lib/api";
import { on } from "../../lib/realtime";
import { toast } from "../../lib/toast";

const props = defineProps<{ requestId: number }>();
const emit = defineEmits<{ loaded: [one: RequestFull]; close: []; changed: [] }>();

const item = ref<RequestFull | null>(null);
const failed = ref("");
const busy = ref(false);
const errors = ref<Record<string, string>>({});
const me = computed(() => taskStore.me);

async function load() {
  try {
    const one = await getRequest(props.requestId);
    item.value = one;
    if (!dirty.value) draft.value = { ...one.values };
    emit("loaded", one);
  } catch (error) {
    failed.value = error instanceof ApiError ? error.first : "Не получилось открыть заявку";
  }
}
load();
const off = on("request", (event) => {
  if (!event.ids || event.ids.includes(props.requestId)) load();
});
onBeforeUnmount(off);

/* ---------- Черновик ---------- */
const draft = ref<Record<string, any>>({});
const dirty = ref(false);
const formFields = computed<RequestField[]>(() => (item.value?.type.fields ?? []).filter((one) => !one.step));
watch(draft, () => item.value && (dirty.value = true), { deep: true, flush: "sync" });

function errorsOf(error: unknown) {
  const out: Record<string, string> = {};
  if (error instanceof ApiError) for (const [key, list] of Object.entries(error.errors)) out[key.replace(/^values\./, "")] = list[0];
  return out;
}
function plainValues(values: Record<string, any>) {
  const out: Record<string, unknown> = {};
  for (const field of item.value?.type.fields ?? []) if (field.type !== "file" && field.key in values) out[field.key] = values[field.key];
  return out;
}
async function run<T>(job: () => Promise<T>, ok?: string): Promise<T | undefined> {
  busy.value = true;
  errors.value = {};
  try {
    const out = await job();
    if (ok) toast(ok, "success");
    emit("changed");
    return out;
  } catch (error) {
    errors.value = errorsOf(error);
    toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
  } finally {
    busy.value = false;
  }
}
async function save() {
  const out = await run(() => saveDraft(props.requestId, plainValues(draft.value)), "Черновик сохранён");
  if (out) {
    dirty.value = false;
    item.value = out;
  }
}
async function submit() {
  const out = await run(() => submitRequest(props.requestId, plainValues(draft.value)), "Заявка отправлена на согласование");
  if (out) {
    dirty.value = false;
    item.value = out;
  }
}
async function remove() {
  if (!confirm("Удалить черновик?")) return;
  const out = await run(() => deleteRequest(props.requestId), "Черновик удалён");
  if (out !== undefined) emit("close");
}
async function upload(field: string, files: File[]) {
  const out = await run(() => addFiles(props.requestId, field, files));
  if (out) await load();
}
async function unload(file: RequestFileItem) {
  const out = await run(() => deleteFile(file.id));
  if (out !== undefined) await load();
}

/* ---------- Решение ---------- */
const note = ref("");
const stepValues = ref<Record<string, any>>({});
const active = computed(() => item.value?.steps.find((one) => one.status === "active") ?? null);
const stepFields = computed(() => (item.value?.type.fields ?? []).filter((one) => item.value?.can.stepFields.includes(one.key)));
watch(() => item.value?.id, () => (stepValues.value = { ...(item.value?.values ?? {}) }));
watch(() => active.value?.id, () => (stepValues.value = { ...(item.value?.values ?? {}) }));
async function act(decision: string) {
  if (decision === "rejected" && !note.value.trim()) {
    errors.value = { comment: "Напишите, почему отклоняете" };
    return;
  }
  const values: Record<string, unknown> = {};
  for (const field of stepFields.value) if (field.type !== "file") values[field.key] = stepValues.value[field.key] ?? null;
  const out = await run(() => decide(props.requestId, decision, note.value, values), decision === "rejected" ? "Заявка отклонена" : "Готово");
  if (out) {
    item.value = out;
    note.value = "";
  }
}
/* Файлы шага грузятся сразу; введённые, но не отправленные поля шага не теряются. */
function keepTyped() {
  const typed = Object.fromEntries(Object.entries(stepValues.value).filter(([key]) => item.value?.type.fields.find((f) => f.key === key)?.type !== "file"));
  stepValues.value = { ...(item.value?.values ?? {}), ...typed };
}
async function stepUpload(field: string, files: File[]) {
  const out = await run(() => addFiles(props.requestId, field, files));
  if (out) {
    await load();
    keepTyped();
  }
}
async function stepUnload(file: RequestFileItem) {
  const out = await run(() => deleteFile(file.id));
  if (out !== undefined) {
    await load();
    keepTyped();
  }
}
const decideLabel = computed(() => (active.value?.kind === "info" ? "Готово" : active.value?.kind === "review" ? "Выполнено" : "Согласовать"));
async function pullBack() {
  const why = prompt("Отозвать заявку с согласования? Можно написать причину.", "");
  if (why === null) return;
  const out = await run(() => withdraw(props.requestId, why), "Заявка отозвана");
  if (out) item.value = out;
}

/* ---------- Комментарии ---------- */
const text = ref("");
async function post() {
  if (!text.value.trim()) return;
  const out = await run(() => sendComment(props.requestId, text.value.trim()));
  if (out) {
    item.value = out;
    text.value = "";
  }
}

/* ---------- Показ ---------- */
const shown = computed(() => {
  const one = item.value;
  if (!one) return [];
  return one.type.fields.filter((field) => {
    const value = one.values[field.key];
    return value !== null && value !== undefined && value !== "" && !(Array.isArray(value) && !value.length);
  });
});
const dateFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "long", year: "numeric" });
const stampFmt = new Intl.DateTimeFormat("ru-RU", { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" });
const stamp = (iso: string | null) => (iso ? stampFmt.format(new Date(iso)).replace(".", "") : "");
function show(field: RequestField, value: any): string {
  if (field.type === "date") return dateFmt.format(new Date(`${value}T00:00:00`)).replace(/\s?г\.$/, "");
  if (field.type === "datetime") return stampFmt.format(new Date(value));
  if (field.type === "money") return `${Number(value).toLocaleString("ru-RU")} ₽`;
  if (field.type === "number") return Number(value).toLocaleString("ru-RU");
  if (field.type === "select") return field.options?.find((o) => o.value === value)?.label ?? String(value);
  if (field.type === "user") return nameOf(Number(value));
  if (field.type === "bool") return value ? "Да" : "Нет";
  return String(value);
}
const files = (value: unknown): RequestFileItem[] => (Array.isArray(value) ? (value as RequestFileItem[]) : []);
const stepIcon = (step: RequestStepItem) => ({ done: CircleCheck, rejected: CircleX, active: Clock, waiting: CircleDashed, cancelled: CircleDashed })[step.status];
const stepTone = (step: RequestStepItem) => ({ done: "text-success", rejected: "text-danger", active: "text-warning", waiting: "text-muted", cancelled: "text-muted" })[step.status];
const kindLabel = { approve: "согласование", review: "выполнение", info: "заполнить данные" };
const decisionLabel = (d: string | null, kind: string) => (d === "approved" ? "согласовал(а)" : d === "rejected" ? "отклонил(а)" : d === "done" ? (kind === "info" ? "заполнил(а)" : "выполнил(а)") : "");
const ACTIONS: Record<string, string> = {
  created: "создаёт заявку", submitted: "отправляет на согласование", approved: "согласует", rejected: "отклоняет", done: "выполняет",
  returned: "возвращает на шаг", withdrawn: "отзывает заявку", approved_all: "Заявка утверждена", comment: "пишет", file_add: "прикладывает файлы", imported: "",
};
const fieldLabel = (key: string) => item.value?.type.fields.find((f) => f.key === key);
const chip = computed(() => (item.value ? STATUS[item.value.status] : null));
</script>

<template>
  <div v-if="failed" class="py-10 text-center text-muted">{{ failed }}</div>
  <div v-else-if="!item" class="py-10 text-center text-muted">Загружаю…</div>
  <div v-else class="flex flex-col gap-6">
    <!-- Статус -->
    <div class="flex flex-wrap items-center gap-2">
      <span class="chip chip--sm chip--soft" :class="`chip--${chip!.tone}`"><span class="chip__label">{{ chip!.label }}</span></span>
      <span v-if="item.stage" class="text-sm text-muted">Сейчас: <span class="text-foreground">{{ item.stage }}</span></span>
      <span class="ml-auto text-xs text-muted">{{ item.type.title }}<template v-if="item.authorId"> · {{ nameOf(item.authorId) }}</template></span>
    </div>

    <!-- Черновик: правка -->
    <section v-if="item.can.edit" class="flex flex-col gap-4">
      <RequestForm v-model="draft" :fields="formFields" :errors="errors" :me="me" @add="upload" @remove="unload" />
      <div class="flex flex-wrap gap-2">
        <button type="button" class="button button--primary" :disabled="busy" @click="submit"><Send class="size-4" /> Отправить на согласование</button>
        <button type="button" class="button button--secondary" :disabled="busy || !dirty" @click="save">Сохранить черновик</button>
        <button v-if="item.can.delete" type="button" class="button button--ghost ml-auto text-danger" :disabled="busy" @click="remove"><Trash2 class="size-4" /> Удалить</button>
      </div>
    </section>

    <!-- Поля -->
    <section v-else class="rounded-2xl border border-separator">
      <dl class="divide-y divide-separator">
        <div v-for="field in shown" :key="field.key" class="grid grid-cols-1 gap-1 px-4 py-2.5 text-sm sm:grid-cols-[200px_1fr] sm:gap-3">
          <dt class="text-muted">{{ field.label }}</dt>
          <dd class="min-w-0 break-words whitespace-pre-line">
            <template v-if="field.type === 'file'">
              <a v-for="file in files(item.values[field.key])" :key="file.id" :href="apiUrl(file.url)" target="_blank" rel="noopener" class="flex items-center gap-1.5 hover:underline">
                <FileText class="size-4 shrink-0 text-muted" /><span class="truncate">{{ file.name }}</span>
              </a>
            </template>
            <template v-else>{{ show(field, item.values[field.key]) }}</template>
          </dd>
        </div>
        <p v-if="!shown.length" class="px-4 py-3 text-sm text-muted">Поля не заполнены</p>
      </dl>
    </section>

    <!-- Моя очередь -->
    <section v-if="item.can.decide.length && active" class="rounded-2xl bg-warning/10 p-4 ring-1 ring-warning/30">
      <p class="font-semibold">Ваша очередь: {{ active.title }}</p>
      <p class="mt-0.5 text-sm text-muted">
        <template v-if="active.kind === 'approve'">Согласуйте или отклоните заявку{{ active.onReject === "back" ? " (отклонение вернёт её на прошлый шаг)" : "" }}.</template>
        <template v-else-if="active.kind === 'info'">Заполните данные и нажмите «Готово».</template>
        <template v-else>Когда сделаете, отметьте «Выполнено».</template>
      </p>
      <RequestForm v-if="stepFields.length" v-model="stepValues" class="mt-3" :fields="stepFields" :errors="errors" :me="me" @add="stepUpload" @remove="stepUnload" />
      <textarea v-model="note" class="textarea textarea--full-width mt-3 min-h-16 text-sm" rows="2" :placeholder="active.kind === 'approve' ? 'Комментарий (при отклонении — обязательно)' : 'Комментарий'" maxlength="5000" />
      <p v-if="errors.comment" class="mt-1 text-xs text-danger">{{ errors.comment }}</p>
      <div class="mt-3 flex flex-wrap gap-2">
        <button type="button" class="button button--primary" :disabled="busy" @click="act(item.can.decide[0])"><Check class="size-4" /> {{ decideLabel }}</button>
        <button v-if="item.can.decide.includes('rejected')" type="button" class="button button--danger-soft" :disabled="busy" @click="act('rejected')">
          <component :is="active.onReject === 'back' ? CornerDownLeft : X" class="size-4" /> {{ active.onReject === "back" ? "Вернуть на доработку" : "Отклонить" }}
        </button>
      </div>
    </section>

    <!-- Маршрут -->
    <section>
      <h3 class="mb-2 font-semibold">Маршрут согласования</h3>
      <ol v-if="item.steps.length" class="flex flex-col">
        <li v-for="(step, i) in item.steps" :key="step.id" class="relative flex gap-3 pb-4 last:pb-0">
          <span v-if="i < item.steps.length - 1" class="absolute top-6 bottom-0 left-[9px] w-px bg-separator" />
          <component :is="stepIcon(step)" class="relative size-5 shrink-0 bg-background" :class="stepTone(step)" />
          <div class="min-w-0 flex-1">
            <p class="text-sm"><span class="font-medium">{{ step.title }}</span> <span class="text-xs text-muted">· {{ kindLabel[step.kind] }}{{ step.mode === "all" ? ", нужны все" : "" }}</span></p>
            <ul class="mt-1 flex flex-col gap-1">
              <li v-for="one in step.people" :key="one.userId" class="flex items-start gap-2 text-sm">
                <ChatFace :user="person(one.userId)" size="xs" />
                <div class="min-w-0 flex-1">
                  <span>{{ nameOf(one.userId) }}</span>
                  <span v-if="one.decision" class="text-muted" :class="one.decision === 'rejected' ? 'text-danger' : ''"> — {{ decisionLabel(one.decision, step.kind) }}, {{ stamp(one.at) }}</span>
                  <span v-else-if="step.status === 'active'" class="text-warning"> — ждём</span>
                  <p v-if="one.comment" class="mt-0.5 rounded-lg bg-default/60 px-2 py-1 text-xs whitespace-pre-line">{{ one.comment }}</p>
                </div>
              </li>
            </ul>
          </div>
        </li>
      </ol>
      <ol v-else class="flex flex-col gap-2 text-sm">
        <li v-for="(step, i) in item.type.route" :key="i" class="flex gap-3">
          <CircleDashed class="size-5 shrink-0 text-muted" />
          <span><span class="font-medium">{{ step.title }}</span> <span class="text-xs text-muted">· {{ step.who }}</span></span>
        </li>
        <li v-if="item.external" class="text-muted">Заявка перенесена из Битрикс24: маршрут проходили там.</li>
      </ol>
      <button v-if="item.can.withdraw" type="button" class="button button--ghost button--sm mt-3" :disabled="busy" @click="pullBack"><Undo2 class="size-4" /> Отозвать заявку</button>
    </section>

    <!-- История и комментарии -->
    <section>
      <h3 class="mb-2 font-semibold">История</h3>
      <ul class="flex flex-col gap-2.5">
        <li v-for="event in item.events" :key="event.id" class="flex gap-2.5 text-sm">
          <ChatFace v-if="event.userId" :user="person(event.userId)" size="xs" />
          <MessageSquare v-else class="size-5 text-muted" />
          <div class="min-w-0 flex-1">
            <p>
              <span v-if="event.action !== 'approved_all' && event.userId" class="font-medium">{{ nameOf(event.userId) }} </span>
              <span>{{ ACTIONS[event.action] ?? event.action }}</span>
              <span v-if="event.data?.step"> «{{ event.data.step }}»</span>
              <span v-if="event.data?.names"> {{ event.data.names.join(", ") }}</span>
              <span class="text-xs text-muted"> · {{ stamp(event.at) }}</span>
            </p>
            <p v-for="(value, key) in event.data?.values ?? {}" :key="key" class="text-xs text-muted">{{ fieldLabel(String(key))?.label ?? key }}: {{ fieldLabel(String(key)) ? show(fieldLabel(String(key))!, value) : value }}</p>
            <p v-if="event.comment" class="mt-0.5 rounded-lg bg-default/60 px-2 py-1 whitespace-pre-line">{{ event.comment }}</p>
          </div>
        </li>
      </ul>
      <form class="mt-3 flex items-end gap-2" @submit.prevent="post">
        <textarea v-model="text" class="textarea textarea--full-width min-h-10 flex-1 text-sm" rows="1" placeholder="Комментарий к заявке" maxlength="5000" @keydown.enter.ctrl.prevent="post" />
        <button type="submit" class="button button--secondary" :disabled="busy || !text.trim()" aria-label="Отправить комментарий"><Send class="size-4" /></button>
      </form>
    </section>
  </div>
</template>
