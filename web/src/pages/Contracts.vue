<!-- Реестр договоров, как процесс «Регистрация договора» в Битрикс24:
     менеджер отправляет договор из карточки сделки, юрист видит его здесь
     во вкладке «На регистрации» и регистрирует (договор попадает в
     смарт-процесс «Договоры») или возвращает с причиной; менеджеру
     приходит уведомление. Вкладка «Шаблоны» (?tab=settings) — шаблоны DOCX,
     нумераторы и свои компании. В адресе: ?status, ?q, ?open, ?tab. -->
<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { FileText, Download, FileType, ExternalLink, Settings2, Clock } from "@lucide/vue";
import PageHead from "../components/PageHead.vue";
import SearchBox from "../components/SearchBox.vue";
import Segmented from "../components/Segmented.vue";
import HueChip from "../components/HueChip.vue";
import Modal from "../components/messenger/Modal.vue";
import ChatFace from "../components/messenger/ChatFace.vue";
import DocSettings from "../components/crm/DocSettings.vue";
import { api, apiUrl, ApiError } from "../lib/api";
import { can } from "../lib/access";
import { person, nameOf } from "../lib/tasks";
import { money, plural } from "../lib/format";
import { pageRoute, setQuery, href } from "../lib/router";
import { toast } from "../lib/toast";
import { LOG_TITLES, STATUS_HUES, STATUS_TITLES, decideDocument, getDocument, type DocRow, type DocStatus } from "../lib/documents";

/* Свой адрес: фоновый раздел не реагирует на чужие ?open и фильтры. */
const route = pageRoute();
const fail = (error: unknown) => toast(error instanceof ApiError ? error.first : "Не получилось", "danger");

const settings = computed(() => route.value.query.get("tab") === "settings" && can("documents", "templates"));
const status = computed(() => route.value.query.get("status") || "review");
const text = computed({ get: () => route.value.query.get("q") ?? "", set: (q) => setQuery({ q }) });

const rows = ref<DocRow[]>([]);
const total = ref(0);
const counts = ref<Record<DocStatus, number>>({ review: 0, approved: 0, rejected: 0 });
const canApprove = ref(false);
const page = ref(1);
const loading = ref(false);
let asked = 0;
async function load(reset: boolean) {
  if (settings.value) return;
  const ticket = ++asked;
  if (reset) page.value = 1;
  loading.value = true;
  try {
    const q = new URLSearchParams({ page: String(page.value), status: status.value });
    if (text.value.trim()) q.set("q", text.value.trim());
    const out = await api<{ rows: DocRow[]; total: number; counts: Record<DocStatus, number>; canApprove: boolean }>("GET", `crm/contracts?${q}`);
    if (ticket !== asked) return;
    rows.value = reset ? out.rows : [...rows.value, ...out.rows];
    total.value = out.total;
    counts.value = out.counts;
    canApprove.value = out.canApprove;
  } catch (error) {
    fail(error);
  } finally {
    if (ticket === asked) loading.value = false;
  }
}
let timer: ReturnType<typeof setTimeout> | undefined;
watch([status, text, settings], (_, prev) => {
  clearTimeout(timer);
  timer = setTimeout(() => load(true), prev && prev[0] === status.value && prev[2] === settings.value ? 250 : 0);
}, { immediate: true });

const tabs = computed(() => [
  { key: "review", label: "На регистрации", count: counts.value.review },
  { key: "approved", label: "Зарегистрированы", count: counts.value.approved },
  { key: "rejected", label: "Отклонены", count: counts.value.rejected },
  { key: "all", label: "Все" },
]);

/* ---------- Карточка договора ---------- */
const openId = computed(() => Number(route.value.query.get("open")) || 0);
const opened = ref<DocRow | null>(null);
const comment = ref("");
const busy = ref(false);
watch(openId, async (id) => {
  opened.value = null;
  comment.value = "";
  if (!id) return;
  try {
    opened.value = await getDocument(id);
  } catch (error) {
    fail(error);
    setQuery({ open: null });
  }
}, { immediate: true });
async function decide(ok: boolean) {
  if (!opened.value) return;
  if (!ok && !comment.value.trim()) return toast("Напишите причину отказа", "danger");
  busy.value = true;
  try {
    await decideDocument(opened.value.id, ok, comment.value.trim());
    toast(ok ? "Договор зарегистрирован, менеджер получил уведомление" : "Договор возвращён менеджеру", "success");
    opened.value = await getDocument(opened.value.id);
    comment.value = "";
    load(true);
  } catch (error) {
    fail(error);
  } finally {
    busy.value = false;
  }
}

const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString("ru-RU") : "");
const at = (iso: string | null) => (iso ? new Date(iso).toLocaleString("ru-RU", { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" }) : "");
const sub = computed(() => (settings.value ? "Шаблоны, нумераторы и свои компании" : plural(total.value, "договор", "договора", "договоров")));
</script>

<template>
  <div class="flex h-full min-h-0 flex-col">
    <PageHead :title="settings ? 'Шаблоны документов' : 'Договоры'" :sub="sub">
      <template #toolbar>
        <template v-if="!settings">
          <Segmented :model-value="status" label="Статус" :items="tabs" @update:model-value="(key) => setQuery({ status: key === 'review' ? null : key })" />
          <SearchBox v-model="text" placeholder="Номер, сделка, компания" class="w-full min-w-0 sm:w-auto sm:flex-1" />
        </template>
        <button v-if="can('documents', 'templates')" type="button" class="button button--secondary button--sm ml-auto" @click="setQuery({ tab: settings ? null : 'settings', open: null })">
          <template v-if="settings"><FileText class="size-4" />К договорам</template>
          <template v-else><Settings2 class="size-4" />Шаблоны и компании</template>
        </button>
      </template>
    </PageHead>

    <div class="min-h-0 flex-1 overflow-y-auto px-3 pb-4 md:px-5 photo-scroll">
      <DocSettings v-if="settings" />
      <template v-else>
        <section class="sheet overflow-hidden rounded-2xl shadow-surface">
          <div class="hidden grid-cols-[minmax(240px,1.6fr)_minmax(180px,1.2fr)_minmax(150px,1fr)_150px_100px] gap-3 border-b border-separator px-4 py-2 text-xs text-muted md:grid">
            <span>Договор</span><span>Клиент и сделка</span><span>Менеджер</span><span>Статус</span><span class="text-right">Отправлен</span>
          </div>
          <button
            v-for="one in rows"
            :key="one.id"
            type="button"
            class="grid w-full grid-cols-1 gap-x-3 gap-y-1 border-b border-separator px-4 py-2.5 text-left text-sm transition last:border-b-0 hover:bg-default/60 md:grid-cols-[minmax(240px,1.6fr)_minmax(180px,1.2fr)_minmax(150px,1fr)_150px_100px] md:items-center"
            @click="setQuery({ open: one.id })"
          >
            <span class="min-w-0">
              <span class="block truncate font-medium">{{ one.title }}</span>
              <span class="block truncate text-xs text-muted">{{ [one.myCompany ? `от ${one.myCompany}` : "", one.template].filter(Boolean).join(" · ") }}</span>
            </span>
            <span class="min-w-0">
              <span class="block truncate">{{ one.deal?.company || "—" }}</span>
              <span class="block truncate text-xs text-muted">{{ one.deal?.title }}</span>
            </span>
            <span class="hidden min-w-0 items-center gap-2 md:flex"><template v-if="one.registeredBy"><ChatFace :user="person(one.registeredBy)" size="xs" /><span class="truncate">{{ nameOf(one.registeredBy) }}</span></template></span>
            <span class="min-w-0"><HueChip v-if="one.status" :hue="STATUS_HUES[one.status]">{{ STATUS_TITLES[one.status] }}</HueChip></span>
            <span class="hidden text-right text-muted tabular-nums md:block">{{ date(one.registeredAt) }}</span>
          </button>
          <p v-if="!rows.length && !loading" class="px-4 py-10 text-center text-muted">{{ status === "review" ? "Договоров на регистрации нет" : "Договоров не нашлось" }}</p>
          <p v-if="loading && !rows.length" class="px-4 py-10 text-center text-muted">Загружаю…</p>
        </section>
        <div v-if="rows.length < total" class="mt-3 flex justify-center">
          <button type="button" class="button button--secondary" :disabled="loading" @click="page++; load(false)">Показать ещё</button>
        </div>
        <p class="mt-3 px-1 text-xs text-muted on-photo">Договор отправляют на регистрацию из карточки сделки: блок «Документы», меню документа.</p>
      </template>
    </div>

    <Modal :open="!!openId" :title="opened?.title ?? 'Договор'" width="max-w-xl" @close="setQuery({ open: null })">
      <p v-if="!opened" class="py-6 text-center text-sm text-muted">Загружаю…</p>
      <div v-else class="flex flex-col gap-4 text-sm">
        <div class="flex flex-wrap items-center gap-2">
          <HueChip v-if="opened.status" :hue="STATUS_HUES[opened.status]">{{ STATUS_TITLES[opened.status] }}</HueChip>
          <a v-if="opened.file" :href="apiUrl(`crm/documents/${opened.id}/file`)" target="_blank" rel="noopener" class="button button--secondary button--sm"><ExternalLink class="size-4" />Открыть</a>
          <a v-if="opened.file" :href="apiUrl(`crm/documents/${opened.id}/file?download=1`)" class="button button--ghost button--sm"><Download class="size-4" />Скачать</a>
          <a v-if="opened.docx" :href="apiUrl(`crm/documents/${opened.id}/file?format=docx`)" class="button button--ghost button--sm"><FileType class="size-4" />Word</a>
        </div>
        <dl class="grid grid-cols-[9rem_1fr] gap-x-3 gap-y-1.5">
          <dt class="text-muted">Номер</dt><dd>{{ opened.number || "—" }}</dd>
          <template v-if="opened.myCompany"><dt class="text-muted">От кого</dt><dd>{{ opened.myCompany }}</dd></template>
          <template v-if="opened.deal">
            <dt class="text-muted">Сделка</dt><dd><a :href="href('/deals', { open: opened.deal.id })" class="link">{{ opened.deal.title }}</a></dd>
            <dt class="text-muted">Клиент</dt><dd>{{ opened.deal.company || "—" }}</dd>
            <dt class="text-muted">Сумма сделки</dt><dd class="tabular-nums">{{ money(opened.deal.amount) }}</dd>
            <dt class="text-muted">Ответственный</dt><dd>{{ nameOf(opened.deal.responsibleId) }}</dd>
          </template>
          <template v-if="opened.reviewComment"><dt class="text-muted">{{ opened.status === "rejected" ? "Причина" : "Комментарий юриста" }}</dt><dd :class="opened.status === 'rejected' ? 'text-danger' : ''">{{ opened.reviewComment }}</dd></template>
        </dl>
        <ol v-if="opened.log?.length" class="flex flex-col gap-2 border-t border-separator pt-3">
          <li v-for="one in opened.log" :key="one.id" class="flex gap-2.5">
            <ChatFace :user="person(one.userId ?? 0)" size="xs" class="mt-0.5" />
            <div class="min-w-0 flex-1">
              <p><span class="font-medium">{{ LOG_TITLES[one.action] ?? one.action }}</span><template v-if="one.text"> — {{ one.text }}</template></p>
              <p class="flex items-center gap-1 text-xs text-muted"><Clock class="size-3" />{{ at(one.at) }} · {{ nameOf(one.userId) }}</p>
            </div>
          </li>
        </ol>
        <label v-if="canApprove && opened.status === 'review'" class="flex flex-col gap-1 border-t border-separator pt-3">Комментарий
          <textarea v-model="comment" class="textarea min-h-20" maxlength="2000" placeholder="Для отказа — обязательно: что исправить" />
        </label>
      </div>
      <template v-if="opened && canApprove && opened.status === 'review'" #footer>
        <button type="button" class="button button--ghost text-danger" :disabled="busy" @click="decide(false)">Вернуть</button>
        <button type="button" class="button button--primary" :disabled="busy" @click="decide(true)">Зарегистрировать</button>
      </template>
    </Modal>
  </div>
</template>
