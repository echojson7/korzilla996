<!-- Общие настройки портала (вкладки «Общие», «Почта», «GIF» в «Настройках»):
     владелец и администраторы правят то, что раньше было только в .env.
     Сервер — SettingsController / App\Support\Settings. Пароли и ключи
     сервер не отдаёт: поле пустое, рядом «задан», пустое — «не менять». -->
<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from "vue";
import { Save, Send, Upload, Trash2, Mail, Check, KeyRound } from "@lucide/vue";
import UiSelect from "../UiSelect.vue";
import Checkbox from "../Checkbox.vue";
import { api, upload, ApiError } from "../../lib/api";
import { auth, setBrand } from "../../lib/session";
import { toast } from "../../lib/toast";

const props = defineProps<{ tab: "general" | "mail" | "gifs" }>();

type Secret = { set: boolean; source: "portal" | "env" | null };
interface Values {
  "portal.name": string; "portal.logo": string | null; "portal.timezone": string;
  "timeman.start": string; "timeman.hours": number; "timeman.late_after": number;
  "mail.enabled": boolean; "mail.host": string | null; "mail.port": number | null; "mail.encryption": "ssl" | "tls" | "none";
  "mail.username": string | null; "mail.password": Secret; "mail.from_address": string | null; "mail.from_name": string | null;
  "gifs.provider": string | null; "gifs.klipy_key": Secret; "gifs.giphy_key": Secret; "gifs.locale": string | null; "gifs.rating": string | null;
}
interface State { values: Values; brand: { name: string; logo: string | null }; timezones: string[] }

const state = ref<State | null>(null);
const failed = ref("");
const saving = ref(false);

/* Черновик формы: строки, как в полях ввода. */
const form = reactive<Record<string, string | boolean>>({});
const secrets = reactive<Record<string, string>>({ "mail.password": "", "gifs.klipy_key": "", "gifs.giphy_key": "" });

function fill(next: State) {
  state.value = next;
  const v = next.values;
  Object.assign(form, {
    "portal.name": v["portal.name"] ?? "", "portal.timezone": v["portal.timezone"] ?? "Europe/Moscow",
    "timeman.start": v["timeman.start"] ?? "09:00", "timeman.hours": String(v["timeman.hours"] ?? 8), "timeman.late_after": String(v["timeman.late_after"] ?? 0),
    "mail.enabled": !!v["mail.enabled"], "mail.host": v["mail.host"] === "127.0.0.1" ? "" : v["mail.host"] ?? "", "mail.port": v["mail.port"] ? String(v["mail.port"]) : "",
    "mail.encryption": v["mail.encryption"] ?? "ssl", "mail.username": v["mail.username"] ?? "",
    "mail.from_address": v["mail.from_address"] === "hello@example.com" ? "" : v["mail.from_address"] ?? "", "mail.from_name": v["mail.from_name"] ?? "",
    "gifs.provider": v["gifs.provider"] ?? "", "gifs.locale": v["gifs.locale"] ?? "ru", "gifs.rating": v["gifs.rating"] ?? "pg-13",
  });
  for (const key of Object.keys(secrets)) secrets[key] = "";
  setBrand(next.brand);
}

const errorText = (error: unknown) => (error instanceof ApiError ? error.first : "Нет связи с сервером");

onMounted(async () => {
  try {
    fill(await api<State>("GET", "settings"));
  } catch (error) {
    failed.value = error instanceof ApiError && error.status === 403 ? "Только для владельца и администраторов" : "Не получилось загрузить настройки";
  }
});

/* «portal.name» → { portal: { name } }: так их ждёт проверка Laravel. */
function nest(flat: Record<string, unknown>) {
  const out: Record<string, Record<string, unknown>> = {};
  for (const [key, value] of Object.entries(flat)) {
    const [group, field] = key.split(".");
    (out[group] ??= {})[field] = value;
  }
  return out;
}

const KEYS = {
  general: ["portal.name", "portal.timezone", "timeman.start", "timeman.hours", "timeman.late_after"],
  mail: ["mail.enabled", "mail.host", "mail.port", "mail.encryption", "mail.username", "mail.from_address", "mail.from_name"],
  gifs: ["gifs.provider", "gifs.locale", "gifs.rating"],
} as const;
const SECRETS = { general: [], mail: ["mail.password"], gifs: ["gifs.klipy_key", "gifs.giphy_key"] } as const;

async function save(clear: string[] = []) {
  const flat: Record<string, unknown> = {};
  for (const key of KEYS[props.tab]) flat[key] = form[key];
  for (const key of SECRETS[props.tab]) if (secrets[key]) flat[key] = secrets[key];
  saving.value = true;
  try {
    fill(await api<State>("PATCH", "settings", { ...nest(flat), clear }));
    toast(clear.length ? "Удалено" : "Настройки сохранены", "success");
  } catch (error) {
    toast(errorText(error), "danger");
  } finally {
    saving.value = false;
  }
}

/* ---------- Общие ---------- */

const logoInput = ref<HTMLInputElement | null>(null);
const logoBusy = ref(false);
async function pickLogo(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0];
  (event.target as HTMLInputElement).value = "";
  if (!file) return;
  const data = new FormData();
  data.append("logo", file);
  logoBusy.value = true;
  try {
    fill(await upload<State>("settings/logo", data));
    toast("Логотип обновлён", "success");
  } catch (error) {
    toast(errorText(error), "danger");
  } finally {
    logoBusy.value = false;
  }
}
async function dropLogo() {
  logoBusy.value = true;
  try {
    fill(await api<State>("DELETE", "settings/logo"));
    toast("Логотип убран: снова знак Korzilla", "success");
  } catch (error) {
    toast(errorText(error), "danger");
  } finally {
    logoBusy.value = false;
  }
}
const logoUrl = computed(() => (state.value?.brand.logo ? `../index.php/api/${state.value.brand.logo}` : null));
const zones = computed(() => (state.value?.timezones ?? []).map((zone) => ({ value: zone, label: zone.replace(/_/g, " ") })));

/* ---------- Почта ---------- */

const PRESETS = [
  { key: "yandex", label: "Яндекс", host: "smtp.yandex.ru", port: "465", encryption: "ssl" },
  { key: "mailru", label: "Mail.ru", host: "smtp.mail.ru", port: "465", encryption: "ssl" },
  { key: "gmail", label: "Gmail", host: "smtp.gmail.com", port: "587", encryption: "tls" },
  { key: "beget", label: "Beget", host: "smtp.beget.com", port: "465", encryption: "ssl" },
];
function preset(one: (typeof PRESETS)[number]) {
  Object.assign(form, { "mail.host": one.host, "mail.port": one.port, "mail.encryption": one.encryption });
}
const ENCRYPTIONS = [
  { value: "ssl", label: "SSL/TLS (обычно порт 465)" },
  { value: "tls", label: "STARTTLS (обычно порт 587)" },
  { value: "none", label: "Без шифрования (порт 25)" },
];
/* Сменили шифрование при стандартном порте — подставим порт под него. */
watch(() => form["mail.encryption"], (mode, was) => {
  if (!was) return;
  const port = String(form["mail.port"] ?? "");
  const usual: Record<string, string> = { ssl: "465", tls: "587", none: "25" };
  if (!port || Object.values(usual).includes(port)) form["mail.port"] = usual[String(mode)];
});

const testTo = ref("");
watch(() => auth.me?.email, (email) => { if (!testTo.value && email?.includes("@")) testTo.value = email; }, { immediate: true });
const testing = ref(false);
const testResult = ref<{ ok: boolean; text: string } | null>(null);
async function sendTest() {
  testing.value = true;
  testResult.value = null;
  try {
    await api("POST", "settings/mail/test", {
      to: testTo.value.trim(),
      host: form["mail.host"] || null, port: form["mail.port"] ? Number(form["mail.port"]) : null,
      encryption: form["mail.encryption"], username: form["mail.username"] || null,
      password: secrets["mail.password"] || null,
      from_address: form["mail.from_address"] || null, from_name: form["mail.from_name"] || null,
    });
    testResult.value = { ok: true, text: `Письмо ушло на ${testTo.value.trim()}. Если его нет во «Входящих», проверьте «Спам».` };
  } catch (error) {
    testResult.value = { ok: false, text: errorText(error) };
  } finally {
    testing.value = false;
  }
}

const secretNote = (secret: Secret | undefined) => (!secret?.set ? "не задан" : secret.source === "env" ? "задан в .env сервера" : "задан");
</script>

<template>
  <p v-if="failed" class="sheet rounded-2xl px-4 py-10 text-center text-muted shadow-surface">{{ failed }}</p>
  <p v-else-if="!state" class="sheet rounded-2xl px-4 py-10 text-center text-muted shadow-surface">Загружаем…</p>

  <!-- Общие -->
  <form v-else-if="tab === 'general'" class="grid gap-3 lg:grid-cols-2" @submit.prevent="save()">
    <section class="sheet flex flex-col gap-3 rounded-2xl p-4 shadow-surface md:p-5">
      <h2 class="text-lg font-semibold">Портал</h2>
      <label class="flex flex-col gap-1 text-sm">Название
        <input v-model="form['portal.name']" class="input" maxlength="60" placeholder="Korzilla CRM" />
        <span class="text-xs text-muted">В меню (если нет логотипа), на экране входа и в заголовке вкладки браузера.</span>
      </label>
      <div class="flex flex-col gap-2 text-sm">
        Логотип
        <div class="flex flex-wrap items-center gap-3">
          <span class="flex h-14 min-w-28 items-center justify-center rounded-xl bg-[#1f2a3a] px-3 text-white">
            <img v-if="logoUrl" :src="logoUrl" alt="Логотип" class="max-h-10 max-w-48 object-contain" />
            <span v-else class="text-xs text-white/70">знак Korzilla</span>
          </span>
          <button type="button" class="button button--secondary button--sm" :disabled="logoBusy" @click="logoInput?.click()"><Upload class="size-4" />Загрузить</button>
          <button v-if="logoUrl" type="button" class="button button--ghost button--sm text-danger" :disabled="logoBusy" @click="dropLogo"><Trash2 class="size-4" />Убрать</button>
          <input ref="logoInput" type="file" accept="image/png,image/jpeg,image/webp" class="hidden" @change="pickLogo" />
        </div>
        <span class="text-xs text-muted">PNG, JPEG или WebP до 2 МБ, лучше светлый на прозрачном фоне: меню лежит на тёмном стекле. Высота в меню — до 36 px.</span>
      </div>
      <label class="flex flex-col gap-1 text-sm">Часовой пояс компании
        <UiSelect v-model="form['portal.timezone']" :options="zones" size="lg" search />
        <span class="text-xs text-muted">В нём считаются рабочий день, опоздания и повторы событий календаря. Сотрудники видят время в поясе своего браузера.</span>
      </label>
    </section>
    <section class="sheet flex flex-col gap-3 rounded-2xl p-4 shadow-surface md:p-5">
      <h2 class="text-lg font-semibold">Рабочее время</h2>
      <label class="flex flex-col gap-1 text-sm">Начало рабочего дня
        <input v-model="form['timeman.start']" type="time" class="input w-36" required />
      </label>
      <label class="flex flex-col gap-1 text-sm">Норма часов в день
        <input v-model="form['timeman.hours']" type="number" min="1" max="24" step="0.5" class="input w-36" required />
      </label>
      <label class="flex flex-col gap-1 text-sm">Опоздание — позже начала дня на, минут
        <input v-model="form['timeman.late_after']" type="number" min="0" max="240" class="input w-36" required />
        <span class="text-xs text-muted">0 — опозданием считается любая минута после начала.</span>
      </label>
      <div class="mt-auto flex justify-end pt-2">
        <button type="submit" class="button button--primary" :disabled="saving"><Save class="size-4" />Сохранить</button>
      </div>
    </section>
  </form>

  <!-- Почта -->
  <div v-else-if="tab === 'mail'" class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_360px]">
    <form class="sheet flex flex-col gap-3 rounded-2xl p-4 shadow-surface md:p-5" autocomplete="off" @submit.prevent="save()">
      <div class="flex flex-wrap items-center gap-2">
        <h2 class="min-w-0 flex-1 text-lg font-semibold">Исходящая почта (SMTP)</h2>
        <span class="chip chip--sm chip--soft" :class="state.values['mail.enabled'] ? 'chip--success' : 'chip--warning'">
          <span class="chip__label">{{ state.values["mail.enabled"] ? "Письма уходят" : "Письма не уходят" }}</span>
        </span>
      </div>
      <p class="text-sm text-muted">С этого ящика портал отправляет письма: документы клиентам из сделок и договоров. Ответ клиента придёт сотруднику, который отправил письмо.</p>
      <Checkbox v-model="form['mail.enabled'] as boolean" label="Отправлять письма через SMTP">Отправлять письма через SMTP</Checkbox>

      <div class="flex flex-wrap items-center gap-1.5 text-sm">
        <span class="text-muted">Заполнить для:</span>
        <button v-for="one in PRESETS" :key="one.key" type="button" class="button button--ghost button--sm" @click="preset(one)">{{ one.label }}</button>
      </div>
      <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_120px]">
        <label class="flex flex-col gap-1 text-sm">Сервер
          <input v-model="form['mail.host']" class="input" maxlength="255" placeholder="smtp.yandex.ru" spellcheck="false" />
        </label>
        <label class="flex flex-col gap-1 text-sm">Порт
          <input v-model="form['mail.port']" type="number" min="1" max="65535" class="input" placeholder="465" />
        </label>
      </div>
      <label class="flex flex-col gap-1 text-sm">Шифрование
        <UiSelect v-model="form['mail.encryption']" :options="ENCRYPTIONS" size="lg" />
      </label>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="flex flex-col gap-1 text-sm">Логин
          <input v-model="form['mail.username']" class="input" maxlength="255" placeholder="crm@company.ru" autocomplete="off" spellcheck="false" />
        </label>
        <label class="flex flex-col gap-1 text-sm">
          <span class="flex items-center gap-1.5">Пароль <span class="text-xs text-muted">· {{ secretNote(state.values["mail.password"]) }}</span></span>
          <input v-model="secrets['mail.password']" type="password" class="input" maxlength="255" autocomplete="new-password" :placeholder="state.values['mail.password'].set ? 'Оставьте пустым — не менять' : 'Пароль ящика'" />
        </label>
      </div>
      <p class="-mt-1 text-xs text-muted">Для Яндекса, Mail.ru и Gmail нужен пароль приложения, а не пароль от почты. Пароль хранится зашифрованным и обратно не показывается.</p>
      <div class="grid gap-3 sm:grid-cols-2">
        <label class="flex flex-col gap-1 text-sm">Адрес отправителя
          <input v-model="form['mail.from_address']" type="email" class="input" maxlength="255" placeholder="crm@company.ru" />
        </label>
        <label class="flex flex-col gap-1 text-sm">Имя отправителя
          <input v-model="form['mail.from_name']" class="input" maxlength="120" placeholder="ООО «Компания»" />
        </label>
      </div>
      <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
        <button v-if="state.values['mail.password'].source === 'portal'" type="button" class="button button--ghost button--sm text-danger mr-auto" :disabled="saving" @click="save(['mail.password'])"><KeyRound class="size-4" />Удалить пароль</button>
        <button type="submit" class="button button--primary" :disabled="saving"><Save class="size-4" />Сохранить</button>
      </div>
    </form>

    <section class="sheet flex h-max flex-col gap-3 rounded-2xl p-4 shadow-surface md:p-5">
      <h2 class="flex items-center gap-2 text-lg font-semibold"><Mail class="size-5 text-muted" />Проверка</h2>
      <p class="text-sm text-muted">Письмо уйдёт с настройками, которые сейчас в форме, даже несохранёнными. Пароль — введённый или сохранённый.</p>
      <label class="flex flex-col gap-1 text-sm">Кому
        <input v-model="testTo" type="email" class="input" placeholder="you@company.ru" />
      </label>
      <button type="button" class="button button--secondary" :disabled="testing || !testTo.includes('@')" @click="sendTest"><Send class="size-4" />{{ testing ? "Отправляем…" : "Отправить тестовое письмо" }}</button>
      <p v-if="testResult" class="flex gap-2 rounded-xl px-3 py-2 text-sm" :class="testResult.ok ? 'bg-success/10 text-success' : 'bg-danger/10 text-danger'">
        <Check v-if="testResult.ok" class="mt-0.5 size-4 shrink-0" />{{ testResult.text }}
      </p>
    </section>
  </div>

  <!-- GIF -->
  <form v-else class="sheet flex max-w-2xl flex-col gap-3 rounded-2xl p-4 shadow-surface md:p-5" autocomplete="off" @submit.prevent="save()">
    <h2 class="text-lg font-semibold">GIF и стикеры в чатах</h2>
    <p class="text-sm text-muted">Поиск GIF идёт через сервер портала, ключ в браузеры сотрудников не попадает. Ключ KLIPY — partner.klipy.com, GIPHY — developers.giphy.com.</p>
    <label class="flex flex-col gap-1 text-sm">Сервис
      <UiSelect v-model="form['gifs.provider']" :options="[{ value: '', label: 'Какой ключ есть (сначала KLIPY)' }, { value: 'klipy', label: 'KLIPY' }, { value: 'giphy', label: 'GIPHY' }]" size="lg" />
    </label>
    <label class="flex flex-col gap-1 text-sm">
      <span>Ключ KLIPY <span class="text-xs text-muted">· {{ secretNote(state.values["gifs.klipy_key"]) }}</span></span>
      <input v-model="secrets['gifs.klipy_key']" type="password" class="input" maxlength="255" autocomplete="new-password" placeholder="Оставьте пустым — не менять" />
    </label>
    <label class="flex flex-col gap-1 text-sm">
      <span>Ключ GIPHY <span class="text-xs text-muted">· {{ secretNote(state.values["gifs.giphy_key"]) }}</span></span>
      <input v-model="secrets['gifs.giphy_key']" type="password" class="input" maxlength="255" autocomplete="new-password" placeholder="Оставьте пустым — не менять" />
    </label>
    <div class="grid gap-3 sm:grid-cols-2">
      <label class="flex flex-col gap-1 text-sm">Язык поиска
        <UiSelect v-model="form['gifs.locale']" :options="[{ value: 'ru', label: 'Русский' }, { value: 'en', label: 'Английский' }]" size="lg" />
      </label>
      <label class="flex flex-col gap-1 text-sm">Ограничение по возрасту
        <UiSelect v-model="form['gifs.rating']" :options="[{ value: 'g', label: 'G — для всех' }, { value: 'pg', label: 'PG' }, { value: 'pg-13', label: 'PG-13' }, { value: 'r', label: 'R — без ограничений' }]" size="lg" />
      </label>
    </div>
    <div class="flex flex-wrap items-center justify-end gap-2 pt-1">
      <button v-if="state.values['gifs.klipy_key'].source === 'portal'" type="button" class="button button--ghost button--sm text-danger" :disabled="saving" @click="save(['gifs.klipy_key'])">Удалить ключ KLIPY</button>
      <button v-if="state.values['gifs.giphy_key'].source === 'portal'" type="button" class="button button--ghost button--sm text-danger" :disabled="saving" @click="save(['gifs.giphy_key'])">Удалить ключ GIPHY</button>
      <button type="submit" class="button button--primary" :disabled="saving"><Save class="size-4" />Сохранить</button>
    </div>
  </form>
</template>
