<!-- Оболочка: меню слева, шапка, раздел. Разделы держатся в KeepAlive:
     возврат в уже открытый раздел мгновенный и с тем же скроллом. -->
<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import Sidebar from "./Sidebar.vue";
import Topbar from "./Topbar.vue";
import Palette from "./Palette.vue";
import ChatRail from "./ChatRail.vue";
import { totalUnread } from "../lib/messenger";
import Toasts from "../components/Toasts.vue";
import CallPopup from "../components/telephony/CallPopup.vue";
import { route } from "../lib/router";
import { views, pageOf, warmUp, PAGES, isAllowed } from "../pages";
import NoAccess from "../components/NoAccess.vue";
import { href } from "../lib/router";
import { local } from "../lib/prefs";
import { brand } from "../lib/session";

const collapsed = local("collapsed", false);
const mobileOpen = ref(false);
const searching = ref(false);

const view = computed(() => views.get(pageOf(route.value.path).path));
/* Раздел есть, но закрыт для роли (ссылка от коллеги): экран «Нет доступа». */
const closed = computed(() => {
  const one = PAGES.find((page) => page.path === route.value.path);
  return one && !isAllowed(one) ? one : null;
});
/* Непрочитанные — числом в заголовке вкладки, как в Telegram Web. */
watch(() => [route.value.path, totalUnread.value, brand.name] as const, ([path, unread, name]) => {
  document.title = `${unread ? `(${unread > 99 ? "99+" : unread}) ` : ""}${closed.value ? "Нет доступа" : pageOf(path).title} — ${name}`;
}, { immediate: true });

const onKey = (event: KeyboardEvent) => {
  if ((event.metaKey || event.ctrlKey) && (event.key.toLowerCase() === "k" || event.code === "KeyK")) {
    event.preventDefault();
    searching.value = !searching.value;
  }
};
onMounted(() => {
  document.addEventListener("keydown", onKey);
  warmUp();
});
onBeforeUnmount(() => document.removeEventListener("keydown", onKey));
</script>

<template>
  <div class="photo-shade flex h-full">
    <Sidebar :collapsed="collapsed" :mobile-open="mobileOpen" @toggle="collapsed = !collapsed" @close-mobile="mobileOpen = false" />
    <div class="flex min-w-0 flex-1 flex-col">
      <Topbar @menu="mobileOpen = true" @search="searching = true" />
      <main class="min-h-0 flex-1">
        <div v-if="closed" class="flex h-full items-start justify-center px-3 pt-[10vh] md:px-5">
          <NoAccess state="forbidden" what="section" class="sheet w-full max-w-lg rounded-3xl shadow-surface">
            <a :href="href('/')" class="button button--secondary button--sm">На обзор</a>
          </NoAccess>
        </div>
        <KeepAlive v-else :max="6">
          <component :is="view" :key="pageOf(route.path).path" />
        </KeepAlive>
      </main>
    </div>
    <ChatRail />
    <Palette :open="searching" @close="searching = false" />
    <Toasts />
    <CallPopup />
  </div>
</template>
