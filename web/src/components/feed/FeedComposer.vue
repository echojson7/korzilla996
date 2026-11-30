<!-- Новая запись ленты: сообщение, объявление, благодарность, опрос.
     Свёрнута в строку «Написать…», по щелчку — редактор (как в задачах,
     с @упоминаниями), адресаты, файлы. В ленте группы адресат — группа. -->
<script setup lang="ts">
import { computed, ref, watch } from "vue";
import { MessageSquareText, Megaphone, Award, BarChart3, Paperclip, X, Plus, Loader2 } from "@lucide/vue";
import ChatFace from "../messenger/ChatFace.vue";
import Popover from "../Popover.vue";
import Checkbox from "../Checkbox.vue";
import UiDate from "../UiDate.vue";
import MarkdownField from "../editor/MarkdownField.vue";
import UserPick from "../tasks/UserPick.vue";
import TargetPicker, { type PickedTarget } from "./TargetPicker.vue";
import { person, meId } from "../../lib/messenger";
import { toast } from "../../lib/toast";
import { BADGES, createPost, feedTargets, uploadFeedFile, type FeedFile, type FeedPost, type FeedTargets, type PostType } from "../../lib/feed";

const props = defineProps<{ group?: { id: number; name: string } | null }>();
const emit = defineEmits<{ created: [FeedPost] }>();

const open = ref(false);
const options = ref<FeedTargets | null>(null);
const type = ref<PostType>("message");
const title = ref("");
const body = ref("");
const targets = ref<PickedTarget[]>([]);
const thanks = ref<number[]>([]);
const badge = ref("thanks");
const pollOptions = ref<string[]>(["", ""]);
const multiple = ref(false);
const until = ref("");
const files = ref<FeedFile[]>([]);
const uploading = ref(0);
const sending = ref(false);
const editorKey = ref(0);
const fileInput = ref<HTMLInputElement | null>(null);

const defaultTargets = (): PickedTarget[] => (props.group ? [{ kind: "group", id: props.group.id, name: props.group.name }] : options.value?.can.all === false ? [] : [{ kind: "all", id: 0, name: "Всем сотрудникам" }]);

async function expand(kind: PostType = "message") {
  type.value = kind;
  open.value = true;
  if (!options.value) {
    try {
      options.value = await feedTargets();
    } catch {
      options.value = null;
    }
  }
  if (!targets.value.length) targets.value = defaultTargets();
}
watch(() => props.group?.id, () => (targets.value = defaultTargets()));

const TYPES = computed(() => [
  { id: "message" as const, label: "Сообщение", icon: MessageSquareText },
  ...(options.value?.can.announce !== false ? [{ id: "announcement" as const, label: "Объявление", icon: Megaphone }] : []),
  { id: "thanks" as const, label: "Благодарность", icon: Award },
  { id: "poll" as const, label: "Опрос", icon: BarChart3 },
]);

async function pick(event: Event) {
  const input = event.target as HTMLInputElement;
  for (const file of [...(input.files ?? [])]) {
    uploading.value++;
    try {
      files.value.push(await uploadFeedFile(file));
    } catch (error) {
      toast(error instanceof Error ? error.message : "Файл не загрузился", "danger");
    } finally {
      uploading.value--;
    }
  }
  input.value = "";
}

function reset() {
  open.value = false;
  type.value = "message";
  title.value = "";
  body.value = "";
  thanks.value = [];
  badge.value = "thanks";
  pollOptions.value = ["", ""];
  multiple.value = false;
  until.value = "";
  files.value = [];
  targets.value = defaultTargets();
  editorKey.value++;
}

async function send() {
  if (sending.value || uploading.value) return;
  if (type.value === "thanks" && !thanks.value.length) return toast("Кого благодарим? Выберите сотрудников", "danger");
  if (type.value === "poll" && pollOptions.value.filter((o) => o.trim()).length < 2) return toast("Нужно хотя бы два варианта ответа", "danger");
  if (!targets.value.length) return toast("Кому адресована запись? Добавьте получателей", "danger");
  sending.value = true;
  try {
    const post = await createPost({
      type: type.value,
      title: title.value.trim() || null,
      body: body.value,
      targets: targets.value.map((t) => ({ kind: t.kind, id: t.id })),
      thanks: type.value === "thanks" ? thanks.value : undefined,
      badge: type.value === "thanks" ? badge.value : undefined,
      options: type.value === "poll" ? pollOptions.value : undefined,
      multiple: type.value === "poll" ? multiple.value : undefined,
      important_until: type.value === "announcement" && until.value ? until.value : null,
      file_ids: files.value.map((f) => f.id),
    });
    emit("created", post);
    reset();
  } catch (error) {
    toast(error instanceof Error ? error.message : "Не опубликовалось", "danger");
  } finally {
    sending.value = false;
  }
}
</script>

<template>
  <div class="sheet rounded-2xl shadow-surface">
    <div v-if="!open" class="flex items-center gap-3 p-3">
      <ChatFace :user="person(meId)" size="md" />
      <button type="button" class="h-10 min-w-0 flex-1 rounded-full bg-default px-4 text-left text-sm text-muted hover:bg-default-hover" @click="expand()">{{ group ? `Написать в группу «${group.name}»…` : "Написать сообщение…" }}</button>
      <button type="button" class="button button--ghost button--sm button--icon-only" title="Благодарность" aria-label="Благодарность" @click="expand('thanks')"><Award class="size-4" /></button>
      <button type="button" class="button button--ghost button--sm button--icon-only" title="Опрос" aria-label="Опрос" @click="expand('poll')"><BarChart3 class="size-4" /></button>
    </div>
    <div v-else class="p-3">
      <div class="mb-2 flex flex-wrap items-center gap-1">
        <button v-for="one in TYPES" :key="one.id" type="button" class="chip gap-1" :class="type === one.id ? 'chip--accent' : 'chip--soft'" @click="type = one.id"><component :is="one.icon" class="size-3.5" />{{ one.label }}</button>
        <button type="button" class="button button--ghost button--sm button--icon-only ml-auto" aria-label="Закрыть" @click="reset"><X class="size-4" /></button>
      </div>

      <div v-if="type === 'thanks'" class="mb-2 flex flex-wrap items-center gap-2 rounded-xl bg-amber-50 p-2 dark:bg-amber-950/30">
        <Popover align="left" width="w-auto">
          <template #trigger="{ toggle }">
            <button type="button" class="flex size-10 items-center justify-center rounded-xl bg-white text-2xl shadow-sm dark:bg-black/30" :title="BADGES[badge].label" aria-label="Выбрать значок" @click="toggle">{{ BADGES[badge].emoji }}</button>
          </template>
          <template #default="{ close }">
            <div class="grid grid-cols-5 gap-1">
              <button v-for="(one, key) in BADGES" :key="key" type="button" class="flex flex-col items-center gap-0.5 rounded-lg p-1.5 text-[11px] hover:bg-default" :class="badge === key ? 'bg-accent-soft' : ''" @click="badge = key as string; close()"><span class="text-2xl">{{ one.emoji }}</span>{{ one.label }}</button>
            </div>
          </template>
        </Popover>
        <span class="text-sm text-muted">Кому:</span>
        <span v-for="id in thanks" :key="id" class="chip chip--sm gap-1"><ChatFace :user="person(id)" size="xs" />{{ person(id)?.name }}<button type="button" aria-label="Убрать" @click="thanks = thanks.filter((x) => x !== id)"><X class="size-3" /></button></span>
        <Popover align="left" width="w-80">
          <template #trigger="{ toggle }">
            <button type="button" class="button button--ghost button--sm gap-1" @click="toggle"><Plus class="size-3.5" /> Сотрудник</button>
          </template>
          <template #default>
            <UserPick v-model="thanks" />
          </template>
        </Popover>
      </div>

      <input v-if="type !== 'thanks'" v-model="title" class="input mb-2 w-full" :placeholder="type === 'poll' ? 'Вопрос или тема опроса' : 'Заголовок (необязательно)'" aria-label="Заголовок" />
      <div class="overflow-hidden rounded-xl border border-separator bg-field focus-within:border-accent">
        <MarkdownField :key="editorKey" v-model="body" mentions autofocus toolbar="always" min-height="96px" :placeholder="type === 'thanks' ? 'За что благодарите?' : 'Текст… (@ — упомянуть сотрудника)'" />
      </div>

      <div v-if="type === 'poll'" class="mt-2 flex flex-col gap-1.5">
        <div v-for="(_, i) in pollOptions" :key="i" class="flex items-center gap-1.5">
          <input v-model="pollOptions[i]" class="input h-9 min-w-0 flex-1 py-0" :placeholder="`Вариант ${i + 1}`" :aria-label="`Вариант ${i + 1}`" />
          <button v-if="pollOptions.length > 2" type="button" class="button button--ghost button--sm button--icon-only" aria-label="Убрать вариант" @click="pollOptions.splice(i, 1)"><X class="size-4" /></button>
        </div>
        <div class="flex items-center gap-3">
          <button v-if="pollOptions.length < 20" type="button" class="button button--ghost button--sm gap-1" @click="pollOptions.push('')"><Plus class="size-3.5" /> Вариант</button>
          <label class="flex items-center gap-2 text-sm"><Checkbox v-model="multiple" /> Несколько ответов</label>
        </div>
      </div>

      <div v-if="type === 'announcement'" class="mt-2 flex flex-wrap items-center gap-2 text-sm">
        <Megaphone class="size-4 text-warning" />
        <span class="text-muted">Важное до</span>
        <UiDate v-model="until" size="sm" placeholder="бессрочно" aria-label="Важное до" />
        <span class="text-xs text-muted">Сотрудники отметят «Прочитано»</span>
      </div>

      <div v-if="files.length || uploading" class="mt-2 flex flex-wrap gap-1.5">
        <span v-for="(f, i) in files" :key="f.id" class="chip chip--sm gap-1">{{ f.name }}<button type="button" aria-label="Убрать файл" @click="files.splice(i, 1)"><X class="size-3" /></button></span>
        <span v-if="uploading" class="chip chip--sm gap-1"><Loader2 class="size-3 animate-spin" /> Загрузка…</span>
      </div>

      <div class="mt-3">
        <TargetPicker v-if="!group" v-model="targets" :options="options" />
        <p v-else class="text-sm text-muted">В группу «{{ group.name }}»</p>
      </div>

      <div class="mt-3 flex items-center gap-2">
        <button type="button" class="button button--primary" :disabled="sending || !!uploading" @click="send">{{ sending ? "Публикую…" : "Опубликовать" }}</button>
        <button type="button" class="button button--ghost" @click="reset">Отмена</button>
        <button type="button" class="button button--ghost button--icon-only ml-auto" aria-label="Прикрепить файл" title="Прикрепить файл" @click="fileInput?.click()"><Paperclip class="size-4" /></button>
        <input ref="fileInput" type="file" multiple class="hidden" @change="pick" />
      </div>
    </div>
  </div>
</template>
