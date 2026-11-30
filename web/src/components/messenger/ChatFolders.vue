<!-- Папки мессенджера слева от списка, как в Битрикс24: значок и подпись,
     счётчик непрочитанных (без чатов «без звука»). Пустые папки скрыты. -->
<script setup lang="ts">
import { computed } from "vue";
import { folders, folderOf, chats } from "../../lib/messenger";

const model = defineModel<string>({ required: true });

const shown = computed(() =>
  folders
    .map((one) => {
      const list = one.id === "all" ? chats.value : chats.value.filter((chat) => folderOf(chat) === one.id);
      return { ...one, has: list.length > 0, unread: list.reduce((sum, chat) => sum + (chat.muted ? 0 : chat.unread), 0) };
    })
    .filter((one) => one.id === "all" || one.has || model.value === one.id),
);
</script>

<template>
  <nav class="flex h-full w-[72px] shrink-0 flex-col gap-1 overflow-y-auto border-r border-separator px-1.5 py-3 thin-scroll" aria-label="Папки чатов">
    <button
      v-for="one in shown"
      :key="one.id"
      type="button"
      class="relative flex w-full flex-col items-center gap-1 rounded-xl px-1 pt-2 pb-1.5 text-[11px] leading-3.5 font-medium outline-none transition-colors focus-visible:ring-2 focus-visible:ring-focus"
      :class="model === one.id ? 'bg-accent-soft text-accent-soft-foreground' : 'text-muted hover:bg-default/70 hover:text-foreground'"
      :aria-current="model === one.id ? 'true' : undefined"
      @click="model = one.id"
    >
      <component :is="one.icon" class="size-[22px]" :stroke-width="model === one.id ? 2.2 : 1.8" />
      <span class="w-full truncate text-center">{{ one.label }}</span>
      <span
        v-if="one.unread"
        class="absolute top-1 right-1.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-accent px-1 text-[10px] font-semibold text-accent-foreground tabular-nums"
        :aria-label="`Непрочитанных: ${one.unread}`"
      >{{ one.unread > 99 ? "99+" : one.unread }}</span>
    </button>
  </nav>
</template>
