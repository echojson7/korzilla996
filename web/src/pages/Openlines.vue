<!-- Открытые линии, как в Битрикс24: слева диалоги (новые — очередь,
     мои, все открытые, история), в середине переписка с посетителем,
     справа карточка посетителя и привязка к CRM. Принять, пропустить,
     перевести оператору или в другую линию, закрыть. Real-time — событие
     openline (журнал + Mercure), см. lib/realtime.
     В адресе: ?tab, ?line, ?q, ?open. Настройки линий — ?settings=1. -->
<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from "vue";
import { Paperclip, Send, Check, X, ArrowRightLeft, SkipForward, Settings2, Globe, Send as Tg, Link2, Plus, ThumbsUp, ThumbsDown, Bot, ExternalLink } from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import SearchBox from "../components/SearchBox.vue";
import UiSelect from "../components/UiSelect.vue";
import SidePanel from "../components/SidePanel.vue";
import ChatFace from "../components/messenger/ChatFace.vue";
import LineSettings from "../components/openlines/LineSettings.vue";
import { api, apiUrl, upload, ApiError } from "../lib/api";
import { auth } from "../lib/session";
import { can } from "../lib/access";
import { on } from "../lib/realtime";
import { people, loadPeople } from "../lib/messenger";
import { pageRoute, setQuery } from "../lib/router";
import { toast } from "../lib/toast";
import { refreshOpenlines, since, duration, STATUS_LABEL, type LineBrief, type SessionBrief, type SessionFull, type OlMessage, type CrmRef } from "../lib/openlines";

const route = pageRoute();
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");
const me = computed(() => auth.me?.id ?? 0);
if (!people.size) loadPeople().catch(() => undefined);
const nameOf = (id: number | null) => (id ? people.get(id)?.name ?? `Сотрудник №${id}` : "");

/* ---------- Линии, счётчики, права ---------- */
const lines = ref<LineBrief[]>([]);
const counts = ref({ new: 0, mine: 0, offered: 0 });
const rights = ref({ answer: false, settings: false, all: false });
function loadIndex() {
  api<{ lines: LineBrief[]; counts: typeof counts.value; can: typeof rights.value }>("GET", "openlines")
    .then((out) => {
      lines.value = out.lines;
      counts.value = out.counts;
      rights.value = out.can;
    })
    .catch(fail);
}
loadIndex();


const tab = computed(() => (route.value.query.get("tab") as "new" | "mine" | "all" | "closed") || "new");
const lineFilter = computed({ get: () => Number(route.value.query.get("line")) || 0, set: (line) => setQuery({ line: line || null }) });
const text = computed({ get: () => route.value.query.get("q") ?? "", set: (q) => setQuery({ q }) });
const TABS = computed(() => [
  { key: "new", label: "Новые", count: counts.value.new },
  { key: "mine", label: "Мои", count: counts.value.mine },
  { key: "all", label: "Все" },
  { key: "closed", label: "История" },
]);

/* ---------- Список ---------- */
const rows = ref<SessionBrief[]>([]);
const total = ref(0);
const page = ref(1);
const loading = ref(false);
let asked = 0;
async function load(reset = true) {
  const ticket = ++asked;
  if (reset) page.value = 1;
  loading.value = true;
  try {
    const q = new URLSearchParams({ tab: tab.value, page: String(page.value) });
    if (lineFilter.value) q.set("line", String(lineFilter.value));
    if (text.value.trim()) q.set("q", text.value.trim());
    const out = await api<{ rows: SessionBrief[]; total: number }>("GET", `openlines/sessions?${q}`);
    if (ticket !== asked) return;
    rows.value = reset ? out.rows : [...rows.value, ...out.rows];
    total.value = out.total;
  } catch (error) {
    fail(error);
  } finally {
    if (ticket === asked) loading.value = false;
  }
}
let searchTimer: ReturnType<typeof setTimeout> | undefined;
watch([tab, lineFilter, text], (_, prev) => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => load(true), prev && prev[2] !== text.value ? 250 : 0);
}, { immediate: true });

/* Строка подходит текущей вкладке и фильтру. */
function fits(row: SessionBrief) {
  if (lineFilter.value && row.lineId !== lineFilter.value) return false;
  if (tab.value === "new") return row.status === "queued";
  if (tab.value === "mine") return row.status === "active" && row.operatorId === me.value;
  if (tab.value === "all") return row.status === "queued" || row.status === "active";
  return row.status === "closed";
}

/* ---------- Real-time ---------- */
async function refreshRows(ids: number[]) {
  if (!ids.length) return;
  try {
    const out = await api<{ rows: SessionBrief[] }>("GET", `openlines/sessions?ids=${ids.join(",")}`);
    const fresh = new Map(out.rows.map((one) => [one.id, one]));
    const list = rows.value.filter((one) => !ids.includes(one.id) || (fresh.has(one.id) && fits(fresh.get(one.id)!)));
    for (const [i, one] of list.entries()) if (fresh.has(one.id)) list[i] = fresh.get(one.id)!;
    for (const one of out.rows) if (fits(one) && !list.some((row) => row.id === one.id)) list.unshift(one);
    list.sort((a, b) => (b.lastAt ?? "").localeCompare(a.lastAt ?? "") || b.id - a.id);
    rows.value = list;
    if (opened.value && fresh.has(opened.value.session.id)) opened.value.session = fresh.get(opened.value.session.id)!;
  } catch {
    /* следующее событие или опрос догонят */
  }
}
const offs = [
  on("openline", (event) => {
    const ids = (event.ids ?? []) as number[];
    refreshRows(ids);
    loadIndex();
    if (openId.value && ids.includes(openId.value)) pullMessages();
  }),
  on("reset", () => {
    load(true);
    loadIndex();
    if (openId.value) openSession(openId.value);
  }),
];
onBeforeUnmount(() => offs.forEach((off) => off()));

/* ---------- Открытый диалог ---------- */
const openId = computed(() => Number(route.value.query.get("open")) || 0);
const opened = ref<SessionFull | null>(null);
const messages = ref<OlMessage[]>([]);
const feed = ref<HTMLElement | null>(null);
const lastId = computed(() => messages.value.reduce((max, one) => Math.max(max, one.id), 0));

async function openSession(id: number) {
  try {
    const out = await api<SessionFull>("GET", `openlines/sessions/${id}`);
    if (id !== openId.value) return;
    opened.value = out;
    messages.value = out.messages;
    scrollDown();
    markRead();
  } catch (error) {
    fail(error);
    setQuery({ open: null });
  }
}
watch(openId, (id) => {
  opened.value = null;
  messages.value = [];
  draft.value = "";
  if (id) openSession(id);
}, { immediate: true });

let pulling = false;
async function pullMessages() {
  if (!openId.value || pulling) return;
  pulling = true;
  const id = openId.value;
  try {
    const out = await api<{ messages: OlMessage[] }>("GET", `openlines/sessions/${id}/messages?after=${lastId.value}`);
    if (id !== openId.value || !out.messages.length) return;
    const known = new Set(messages.value.map((one) => one.id));
    messages.value = [...messages.value, ...out.messages.filter((one) => !known.has(one.id))];
    scrollDown();
    markRead();
    /* В ленте появилась привязка к CRM — обновить карточку. */
    if (out.messages.some((one) => one.from === "system")) refreshCard();
  } catch {
    /* догонит следующее событие */
  } finally {
    pulling = false;
  }
}
async function refreshCard() {
  if (!openId.value) return;
  const out = await api<SessionFull>("GET", `openlines/sessions/${openId.value}`).catch(() => null);
  if (out && opened.value && out.session.id === opened.value.session.id) {
    opened.value.crm = out.crm;
    opened.value.visitor = out.visitor;
    opened.value.session = out.session;
    opened.value.canAnswer = out.canAnswer;
  }
}
function markRead() {
  const one = opened.value?.session;
  if (one?.unread) api("POST", `openlines/sessions/${one.id}/read`).then(() => {
    const row = rows.value.find((r) => r.id === one.id);
    if (row) row.unread = false;
  }).catch(() => undefined);
}
async function loadOlder() {
  if (!openId.value || !messages.value.length) return;
  const out = await api<{ messages: OlMessage[]; hasMore: boolean }>("GET", `openlines/sessions/${openId.value}/messages?before=${messages.value[0].id}`).catch(fail);
  if (!out || !opened.value) return;
  messages.value = [...out.messages, ...messages.value];
  opened.value.hasMore = out.hasMore;
}
function scrollDown() {
  nextTick(() => feed.value && (feed.value.scrollTop = feed.value.scrollHeight));
}

/* ---------- Ответ ---------- */
const draft = ref("");
const files = ref<File[]>([]);
const fileInput = ref<HTMLInputElement | null>(null);
const sending = ref(false);
const session = computed(() => opened.value?.session ?? null);
const canWrite = computed(() => !!opened.value?.canAnswer && session.value?.status !== "closed");

async function send() {
  const one = session.value;
  if (!one || sending.value || (!draft.value.trim() && !files.value.length)) return;
  sending.value = true;
  const form = new FormData();
  if (draft.value.trim()) form.append("body", draft.value.trim());
  for (const file of files.value) form.append("files[]", file);
  try {
    const message = await upload<OlMessage>(`openlines/sessions/${one.id}/messages`, form);
    if (!messages.value.some((m) => m.id === message.id)) messages.value.push(message);
    draft.value = "";
    files.value = [];
    scrollDown();
  } catch (error) {
    fail(error);
  } finally {
    sending.value = false;
  }
}
function onKey(event: KeyboardEvent) {
  if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
    event.preventDefault();
    send();
  }
}
function pickFiles(event: Event) {
  files.value = [...((event.target as HTMLInputElement).files ?? [])].slice(0, 5);
  (event.target as HTMLInputElement).value = "";
}

/* ---------- Действия ---------- */
const busy = ref(false);
async function act(path: string, body?: unknown, done?: string) {
  const one = session.value;
  if (!one) return;
  busy.value = true;
  try {
    const fresh = await api<SessionBrief>("POST", `openlines/sessions/${one.id}/${path}`, body);
    if (opened.value) opened.value.session = fresh;
    await refreshRows([one.id]);
    await refreshCard();
    loadIndex();
    refreshOpenlines();
    if (done) toast(done);
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}
const transferOpen = ref(false);
const transferUser = ref<number | null>(null);
const transferLine = ref<number | null>(null);
const operatorsOptions = computed(() => [...people.values()].filter((one) => one.active && one.id !== me.value).sort((a, b) => a.name.localeCompare(b.name, "ru")).map((one) => ({ value: one.id, label: one.name })));
const lineOptions = computed(() => lines.value.filter((one) => one.active && one.id !== session.value?.lineId).map((one) => ({ value: one.id, label: one.title })));
async function transfer() {
  await act("transfer", transferUser.value ? { user_id: transferUser.value } : { line_id: transferLine.value }, "Диалог передан");
  transferOpen.value = false;
  transferUser.value = transferLine.value = null;
}

/* ---------- CRM ---------- */
const crmKinds = [
  { key: "lead", label: "Лид", field: "lead_id", path: "/leads" },
  { key: "contact", label: "Контакт", field: "contact_id", path: "/clients" },
  { key: "deal", label: "Сделка", field: "deal_id", path: "/deals" },
] as const;
const linking = ref<"lead" | "contact" | "deal" | null>(null);
const linkQuery = ref("");
const linkFound = ref<CrmRef[]>([]);
let linkTimer: ReturnType<typeof setTimeout> | undefined;
watch([linking, linkQuery], () => {
  clearTimeout(linkTimer);
  if (!linking.value) return;
  linkTimer = setTimeout(async () => {
    linkFound.value = (await api<CrmRef[]>("GET", `openlines/crm-search?type=${linking.value}&q=${encodeURIComponent(linkQuery.value)}`).catch(() => [])) ?? [];
  }, 250);
});
async function link(field: string, id: number | null) {
  if (!opened.value) return;
  try {
    opened.value.crm = await api<SessionFull["crm"]>("PATCH", `openlines/sessions/${opened.value.session.id}/crm`, { [field]: id });
    linking.value = null;
    linkQuery.value = "";
  } catch (error) {
    fail(error);
  }
}
async function createLead() {
  if (!opened.value) return;
  try {
    opened.value.crm = await api<SessionFull["crm"]>("POST", `openlines/sessions/${opened.value.session.id}/lead`);
    toast("Лид создан");
  } catch (error) {
    fail(error);
  }
}
const crmHref = (path: string, id: number) => `#${path}?open=${id}`;

/* ---------- Вид ---------- */
const who = (one: OlMessage) => (one.from === "visitor" ? opened.value?.session.visitor ?? "Посетитель" : one.from === "bot" ? "Автоответ" : one.name || nameOf(one.userId) || "Оператор");
const time = (iso: string | null) => (iso ? new Date(iso).toLocaleString("ru-RU", { hour: "2-digit", minute: "2-digit", day: "numeric", month: "short" }) : "");
const size = (bytes: number) => (bytes > 1048576 ? `${(bytes / 1048576).toFixed(1)} МБ` : `${Math.max(1, Math.round(bytes / 1024))} КБ`);
const statusTone = (status: string) => (status === "queued" ? "chip--warning" : status === "active" ? "chip--success" : "chip--default");
const offeredToMe = computed(() => session.value?.status === "queued" && session.value.offeredTo === me.value);
const settingsOpen = computed(() => route.value.query.get("settings") === "1");
const sub = computed(() => (counts.value.offered ? `Вам предложено диалогов: ${counts.value.offered}` : lines.value.length ? `Линий: ${lines.value.filter((l) => l.active).length}` : ""));
</script>

<template>
  <div class="flex h-full min-h-0 flex-col">
    <PageHead title="Открытые линии" :sub="sub">
      <template #actions>
        <button v-if="rights.settings || can('openlines', 'settings', 'all')" type="button" class="button button--secondary button--sm gap-1.5" @click="setQuery({ settings: 1 })">
          <Settings2 class="size-4" />Настройки линий
        </button>
      </template>
      <template #toolbar>
        <div class="toggle-button-group toggle-button-group--horizontal max-w-full overflow-x-auto [scrollbar-width:none]" role="radiogroup" aria-label="Диалоги">
          <button
            v-for="one in TABS"
            :key="one.key"
            type="button"
            role="radio"
            class="toggle-button toggle-button--sm gap-1.5 whitespace-nowrap"
            :aria-checked="tab === one.key"
            :data-selected="tab === one.key ? 'true' : undefined"
            @click="setQuery({ tab: one.key === 'new' ? null : one.key })"
          >
            {{ one.label }}<span v-if="one.count" class="text-xs tabular-nums opacity-60">{{ one.count }}</span>
          </button>
        </div>
        <UiSelect v-model="lineFilter" size="sm" class="w-56" aria-label="Линия" :options="[{ value: 0, label: 'Все линии' }, ...lines.map((l) => ({ value: l.id, label: l.title }))]" />
        <SearchBox v-model="text" placeholder="Имя, телефон, почта" class="w-full min-w-0 sm:w-auto sm:flex-1" />
      </template>
    </PageHead>

    <div class="flex min-h-0 flex-1 gap-3 px-3 pb-4 md:px-5">
      <!-- Диалоги -->
      <section class="sheet flex min-h-0 w-full flex-col overflow-hidden rounded-2xl shadow-surface md:w-80 md:shrink-0" :class="openId ? 'hidden md:flex' : 'flex'">
        <div class="min-h-0 flex-1 overflow-y-auto">
          <button
            v-for="one in rows"
            :key="one.id"
            type="button"
            class="flex w-full gap-3 border-b border-separator px-3 py-2.5 text-left transition last:border-b-0 hover:bg-default/60"
            :class="one.id === openId ? 'bg-accent-soft' : ''"
            @click="setQuery({ open: one.id })"
          >
            <span class="relative mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-full bg-default text-muted">
              <Tg v-if="one.source === 'telegram'" class="size-4" />
              <Globe v-else class="size-4" />
              <span v-if="one.unread" class="absolute -top-0.5 -right-0.5 size-2.5 rounded-full bg-danger ring-2 ring-surface" />
            </span>
            <span class="min-w-0 flex-1">
              <span class="flex items-baseline gap-2">
                <span class="truncate text-sm" :class="one.unread ? 'font-semibold' : 'font-medium'">{{ one.visitor }}</span>
                <span class="ml-auto shrink-0 text-xs text-muted tabular-nums">{{ since(one.lastAt) }}</span>
              </span>
              <span class="block truncate text-xs text-muted">{{ one.last ? (one.last.from === 'operator' ? 'Вы: ' : '') + one.last.text : '—' }}</span>
              <span class="mt-1 flex items-center gap-1.5 text-[11px] text-muted">
                <span class="truncate">{{ one.lineTitle }}</span>
                <span v-if="one.status === 'queued' && one.offeredTo === me" class="chip chip--sm chip--accent">вам</span>
                <span v-else-if="one.operatorId && tab !== 'mine'" class="truncate">· {{ nameOf(one.operatorId) }}</span>
              </span>
            </span>
          </button>
          <p v-if="!rows.length && !loading" class="px-4 py-10 text-center text-sm text-muted">{{ tab === 'new' ? 'Очередь пуста' : 'Диалогов нет' }}</p>
          <p v-if="loading && !rows.length" class="px-4 py-10 text-center text-sm text-muted">Загружаю…</p>
          <div v-if="rows.length < total" class="flex justify-center p-3">
            <button type="button" class="button button--secondary button--sm" :disabled="loading" @click="page++; load(false)">Показать ещё</button>
          </div>
        </div>
      </section>

      <!-- Переписка -->
      <section class="sheet min-h-0 flex-1 flex-col overflow-hidden rounded-2xl shadow-surface" :class="openId ? 'flex' : 'hidden md:flex'">
        <template v-if="opened && session">
          <header class="flex flex-wrap items-center gap-2 border-b border-separator px-4 py-2.5">
            <button type="button" class="button button--ghost button--sm button--icon-only md:hidden" aria-label="Назад" @click="setQuery({ open: null })"><X class="size-4" /></button>
            <div class="min-w-0 flex-1">
              <div class="flex items-center gap-2">
                <span class="truncate font-semibold">{{ session.visitor }}</span>
                <span class="chip chip--sm" :class="statusTone(session.status)">{{ STATUS_LABEL[session.status] }}</span>
              </div>
              <div class="truncate text-xs text-muted">
                {{ session.lineTitle }} · диалог №{{ session.id }}<template v-if="session.operatorId"> · ведёт {{ nameOf(session.operatorId) }}</template><template v-else-if="session.offeredTo"> · предложен {{ session.offeredTo === me ? 'вам' : nameOf(session.offeredTo) }}</template>
              </div>
            </div>
            <template v-if="opened.canAnswer && session.status !== 'closed'">
              <button v-if="session.status === 'queued'" type="button" class="button button--primary button--sm gap-1.5" :disabled="busy" @click="act('accept', undefined, 'Диалог ваш')"><Check class="size-4" />Принять</button>
              <button v-if="offeredToMe" type="button" class="button button--secondary button--sm gap-1.5" :disabled="busy" @click="act('skip')"><SkipForward class="size-4" />Пропустить</button>
              <button type="button" class="button button--secondary button--sm gap-1.5" :disabled="busy" @click="transferOpen = !transferOpen"><ArrowRightLeft class="size-4" />Перевести</button>
              <button type="button" class="button button--secondary button--sm gap-1.5" :disabled="busy" @click="act('close', undefined, 'Диалог закрыт')"><X class="size-4" />Закрыть</button>
            </template>
          </header>
          <div v-if="transferOpen" class="flex flex-wrap items-center gap-2 border-b border-separator bg-default/40 px-4 py-2.5">
            <UiSelect v-model="transferUser" size="sm" class="w-60" placeholder="Оператору…" :options="operatorsOptions" @change="transferLine = null" />
            <span class="text-xs text-muted">или</span>
            <UiSelect v-model="transferLine" size="sm" class="w-60" placeholder="В линию…" :options="lineOptions" @change="transferUser = null" />
            <button type="button" class="button button--primary button--sm" :disabled="busy || (!transferUser && !transferLine)" @click="transfer">Перевести</button>
            <button type="button" class="button button--ghost button--sm" @click="transferOpen = false">Отмена</button>
          </div>

          <div ref="feed" class="min-h-0 flex-1 space-y-2 overflow-y-auto bg-default/30 px-4 py-3">
            <div v-if="opened.hasMore" class="flex justify-center"><button type="button" class="button button--ghost button--sm" @click="loadOlder">Раньше</button></div>
            <template v-for="one in messages" :key="one.id">
              <div v-if="one.from === 'system'" class="mx-auto w-fit max-w-[90%] rounded-lg bg-default px-2.5 py-1 text-center text-xs text-muted">{{ one.body }} · {{ time(one.at) }}</div>
              <div v-else class="flex" :class="one.from === 'visitor' ? 'justify-start' : 'justify-end'">
                <div
                  class="max-w-[78%] rounded-2xl px-3 py-2 text-sm"
                  :class="one.from === 'visitor' ? 'rounded-bl-md bg-surface shadow-sm' : one.from === 'bot' ? 'rounded-br-md bg-default text-muted' : 'rounded-br-md bg-accent text-accent-foreground'"
                >
                  <div class="mb-0.5 flex items-center gap-1 text-xs font-medium opacity-75"><Bot v-if="one.from === 'bot'" class="size-3" />{{ who(one) }}</div>
                  <div v-if="one.body" class="break-words whitespace-pre-wrap">{{ one.body }}</div>
                  <div v-for="file in one.files" :key="file.id" class="mt-1">
                    <a v-if="file.image" :href="apiUrl(file.url)" target="_blank" rel="noopener"><img :src="apiUrl(file.url)" :alt="file.name" class="max-h-56 rounded-lg" loading="lazy" /></a>
                    <a v-else :href="apiUrl(file.url) + '?download=1'" class="flex items-center gap-1.5 underline-offset-2 hover:underline"><Paperclip class="size-3.5" />{{ file.name }} <span class="opacity-60">{{ size(file.size) }}</span></a>
                  </div>
                  <div class="mt-0.5 text-right text-[11px] opacity-60">{{ time(one.at) }}<template v-if="one.vote"> · просьба оценить</template></div>
                </div>
              </div>
            </template>
            <p v-if="!messages.length" class="py-10 text-center text-sm text-muted">Сообщений пока нет</p>
          </div>

          <footer v-if="canWrite" class="border-t border-separator p-3">
            <div v-if="files.length" class="mb-2 flex flex-wrap gap-1.5">
              <span v-for="(file, i) in files" :key="i" class="chip chip--sm">{{ file.name }}<button type="button" class="ml-1" aria-label="Убрать" @click="files.splice(i, 1)"><X class="size-3" /></button></span>
            </div>
            <div class="flex items-end gap-2">
              <button type="button" class="button button--ghost button--icon-only" aria-label="Прикрепить файл" @click="fileInput?.click()"><Paperclip class="size-4" /></button>
              <input ref="fileInput" type="file" multiple class="hidden" @change="pickFiles" />
              <textarea v-model="draft" rows="2" class="textarea textarea--full-width min-h-10 flex-1 resize-none text-sm" :placeholder="session.status === 'queued' ? 'Ответ — и диалог станет вашим' : 'Сообщение посетителю…'" @keydown="onKey" />
              <button type="button" class="button button--primary button--icon-only" :disabled="sending || (!draft.trim() && !files.length)" aria-label="Отправить" @click="send"><Send class="size-4" /></button>
            </div>
          </footer>
          <footer v-else-if="session.status === 'closed'" class="border-t border-separator px-4 py-3 text-center text-sm text-muted">
            Диалог закрыт<template v-if="session.rating"> · оценка: <ThumbsUp v-if="session.rating === 'like'" class="inline size-4 text-success" /><ThumbsDown v-else class="inline size-4 text-danger" /></template>
          </footer>
        </template>
        <div v-else class="flex flex-1 items-center justify-center p-6 text-center text-sm text-muted">
          {{ openId ? 'Загружаю…' : 'Выберите диалог слева' }}
        </div>
      </section>

      <!-- Посетитель и CRM -->
      <aside v-if="opened && session" class="sheet hidden min-h-0 w-80 shrink-0 flex-col overflow-y-auto rounded-2xl p-4 text-sm shadow-surface xl:flex">
        <div class="flex items-center gap-3">
          <span class="flex size-11 items-center justify-center rounded-full bg-default text-muted"><Globe class="size-5" /></span>
          <div class="min-w-0">
            <div class="truncate font-semibold">{{ session.visitor }}</div>
            <div class="text-xs text-muted">Диалогов: {{ opened.visitor.sessions }}</div>
          </div>
        </div>
        <dl class="mt-4 grid grid-cols-[96px_1fr] gap-x-2 gap-y-1.5">
          <dt class="text-muted">Телефон</dt><dd class="min-w-0 truncate">{{ opened.visitor.phone || '—' }}</dd>
          <dt class="text-muted">Почта</dt><dd class="min-w-0 truncate">{{ opened.visitor.email || '—' }}</dd>
          <dt class="text-muted">Страница</dt>
          <dd class="min-w-0 truncate"><a v-if="opened.visitor.page" :href="opened.visitor.page" target="_blank" rel="noopener noreferrer" class="text-accent hover:underline">{{ opened.visitor.page.replace(/^https?:\/\//, '') }}</a><template v-else>—</template></dd>
          <template v-if="opened.visitor.referrer"><dt class="text-muted">Откуда</dt><dd class="min-w-0 truncate">{{ opened.visitor.referrer.replace(/^https?:\/\//, '') }}</dd></template>
          <template v-for="(value, key) in opened.visitor.utm ?? {}" :key="key"><dt class="text-muted">{{ key }}</dt><dd class="min-w-0 truncate">{{ value }}</dd></template>
          <dt class="text-muted">Первый ответ</dt><dd>{{ duration(session.answerSeconds) }}</dd>
          <dt class="text-muted">Начат</dt><dd>{{ time(session.createdAt) }}</dd>
        </dl>

        <h3 class="mt-5 mb-2 text-xs font-semibold tracking-wide text-muted uppercase">CRM</h3>
        <div class="space-y-2">
          <div v-for="kind in crmKinds" :key="kind.key" class="rounded-xl border border-separator p-2.5">
            <div class="flex items-center gap-2">
              <span class="text-xs text-muted">{{ kind.label }}</span>
              <template v-if="opened.crm[kind.key]">
                <a :href="crmHref(kind.path, opened.crm[kind.key]!.id)" class="ml-auto inline-flex items-center gap-1 text-xs text-accent hover:underline">№{{ opened.crm[kind.key]!.id }}<ExternalLink class="size-3" /></a>
                <button v-if="opened.canAnswer" type="button" class="text-muted hover:text-danger" aria-label="Отвязать" @click="link(kind.field, null)"><X class="size-3.5" /></button>
              </template>
              <template v-else-if="opened.canAnswer">
                <button v-if="kind.key === 'lead' && can('crm', 'create', 'all')" type="button" class="ml-auto inline-flex items-center gap-1 text-xs text-accent hover:underline" @click="createLead"><Plus class="size-3" />Создать</button>
                <button type="button" class="inline-flex items-center gap-1 text-xs text-accent hover:underline" :class="kind.key === 'lead' && can('crm', 'create', 'all') ? '' : 'ml-auto'" @click="linking = linking === kind.key ? null : kind.key; linkQuery = ''"><Link2 class="size-3" />Привязать</button>
              </template>
            </div>
            <div v-if="opened.crm[kind.key]" class="mt-1 truncate font-medium">{{ opened.crm[kind.key]!.title }}<span v-if="opened.crm[kind.key]!.stage" class="font-normal text-muted"> · {{ opened.crm[kind.key]!.stage }}</span></div>
            <div v-if="linking === kind.key" class="mt-2">
              <input v-model="linkQuery" class="input input--sm w-full" :placeholder="`Номер или название`" autofocus />
              <button v-for="found in linkFound" :key="found.id" type="button" class="mt-1 block w-full truncate rounded-lg px-2 py-1 text-left hover:bg-default" @click="link(kind.field, found.id)">№{{ found.id }} · {{ found.title }}</button>
            </div>
          </div>
        </div>
        <p v-if="session.operatorId" class="mt-4 flex items-center gap-2 text-xs text-muted"><ChatFace :user="people.get(session.operatorId) ?? null" size="xs" />Оператор: {{ nameOf(session.operatorId) }}</p>
      </aside>
    </div>

    <SidePanel :open="settingsOpen" wide title="Настройки открытых линий" sub="Очередь, распределение, тексты, рабочее время, виджет для сайта" @close="setQuery({ settings: null })">
      <LineSettings v-if="settingsOpen" @changed="loadIndex" />
    </SidePanel>
  </div>
</template>
