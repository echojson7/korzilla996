<!-- Лента записей с бесконечной прокруткой и живыми обновлениями.
     Общая лента (фильтр: все, мои, объявления, благодарности, опросы,
     группа) и лента группы (group). Новые записи других — сверху сразу. -->
<script setup lang="ts">
import { nextTick, onActivated, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { Loader2, Newspaper } from "@lucide/vue";
import FeedComposer from "./FeedComposer.vue";
import FeedPost from "./FeedPost.vue";
import { loadPeople, people, meId } from "../../lib/messenger";
import { fetchFeed, fetchPost, fetchPosts, feedState, mergePost, onFeed, type FeedPost as Post } from "../../lib/feed";

const props = defineProps<{ filter?: string; group?: { id: number; name: string } | null; q?: string; focusPost?: number; canPost?: boolean }>();

const posts = ref<Post[]>([]);
const more = ref(true);
const loading = ref(false);
const error = ref("");
const me = ref(meId.value);
const sentinel = ref<HTMLElement | null>(null);
const focused = ref<Post | null>(null);
let seq = 0;

/* Что подходит под фильтр этой ленты (для живых новых записей). */
function fits(one: Post) {
  if (props.group) return one.targets.some((t) => t.kind === "group" && t.id === props.group!.id);
  if (props.q) return false;
  switch (props.filter) {
    case "announcements": return one.type === "announcement";
    case "thanks": return one.type === "thanks";
    case "polls": return one.type === "poll";
    case "mine": return one.authorId === me.value || !!one.thanks?.users.includes(me.value) || one.targets.some((t) => t.kind === "user" && t.id === me.value);
    default: return true;
  }
}

async function load(reset = false) {
  if (loading.value && !reset) return;
  const mine = ++seq;
  loading.value = true;
  error.value = "";
  try {
    const before = reset ? null : posts.value[posts.value.length - 1]?.id ?? null;
    const page = await fetchFeed({ filter: props.filter, group: props.group?.id, q: props.q, before });
    if (mine !== seq) return;
    me.value = page.me;
    feedState.unreadImportant = page.unreadImportant;
    posts.value = reset ? page.posts : [...posts.value, ...page.posts.filter((p) => !posts.value.some((x) => x.id === p.id))];
    more.value = page.more;
  } catch (e) {
    if (mine === seq) error.value = e instanceof Error ? e.message : "Лента не загрузилась";
  } finally {
    if (mine === seq) loading.value = false;
  }
}

async function loadFocus() {
  focused.value = null;
  if (!props.focusPost) return;
  try {
    focused.value = await fetchPost(props.focusPost);
    await nextTick();
    document.getElementById(`feed-post-${props.focusPost}`)?.scrollIntoView({ block: "start", behavior: "smooth" });
  } catch {
    focused.value = null;
  }
}

let observer: IntersectionObserver | null = null;
onMounted(() => {
  if (!people.size) loadPeople().catch(() => undefined);
  load(true);
  loadFocus();
  observer = new IntersectionObserver((entries) => {
    if (entries.some((e) => e.isIntersecting) && more.value && !loading.value && posts.value.length) load();
  }, { rootMargin: "600px" });
  if (sentinel.value) observer.observe(sentinel.value);
});
watch(() => [props.filter, props.group?.id, props.q], () => load(true));
watch(() => props.focusPost, loadFocus);

const stop = onFeed((fresh, gone, all) => {
  if (all) return void load(true);
  for (const one of fresh) {
    const known = posts.value.some((p) => p.id === one.id);
    if (known || (fits(one) && (!posts.value.length || one.id > posts.value[posts.value.length - 1].id || !more.value))) mergePost(posts.value, one);
    if (focused.value?.id === one.id) focused.value = one;
  }
  if (gone.length) posts.value = posts.value.filter((p) => !gone.includes(p.id));
});
/* Вернулись в раздел (KeepAlive) или на вкладку после долгого перерыва — подтянуть пропущенное. */
let hiddenAt = 0;
const onVisible = () => {
  if (document.hidden) hiddenAt = Date.now();
  else if (hiddenAt && Date.now() - hiddenAt > 10 * 60_000) load(true);
};
document.addEventListener("visibilitychange", onVisible);
onActivated(() => {
  if (posts.value.length) load(true);
});
onBeforeUnmount(() => {
  stop();
  observer?.disconnect();
  document.removeEventListener("visibilitychange", onVisible);
});

function update(one: Post) {
  mergePost(posts.value, one);
  if (focused.value?.id === one.id) focused.value = one;
}
function removed(id: number) {
  posts.value = posts.value.filter((p) => p.id !== id);
  if (focused.value?.id === id) focused.value = null;
}
async function refresh(id: number) {
  const [one] = await fetchPosts([id]).catch(() => [] as Post[]);
  if (one) update(one);
}
function created(one: Post) {
  if (fits(one) || props.group) mergePost(posts.value, one);
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <FeedComposer v-if="canPost !== false" :group="group" @created="created" />
    <FeedPost v-if="focused && !posts.some((p) => p.id === focused!.id)" :post="focused" :me="me" highlight @update="update" @removed="removed" @refresh="refresh" />
    <FeedPost v-for="one in posts" :key="one.id" :post="one" :me="me" :highlight="one.id === focusPost" @update="update" @removed="removed" @refresh="refresh" />
    <div ref="sentinel" class="h-1" />
    <div v-if="loading" class="flex justify-center py-6 text-white/90"><Loader2 class="size-6 animate-spin" /></div>
    <div v-else-if="error" class="sheet rounded-2xl p-6 text-center text-sm shadow-surface">
      <p class="text-danger">{{ error }}</p>
      <button type="button" class="button button--sm mt-2" @click="load(!posts.length)">Повторить</button>
    </div>
    <div v-else-if="!posts.length" class="sheet rounded-2xl p-10 text-center shadow-surface">
      <Newspaper class="mx-auto size-10 text-muted" />
      <p class="mt-3 font-semibold">Записей пока нет</p>
      <p class="mt-1 text-sm text-muted">{{ group ? "Напишите первое сообщение в группу." : "Напишите что-нибудь коллегам." }}</p>
    </div>
    <p v-else-if="!more" class="py-4 text-center text-sm text-white/70">Это все записи</p>
  </div>
</template>
