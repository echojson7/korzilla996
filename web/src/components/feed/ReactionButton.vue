<!-- «Нравится» и другие реакции: щелчок — 👍 (или снять свою), наведение —
     выбор смайла. Рядом — какие реакции стоят и сколько. -->
<script setup lang="ts">
import { computed } from "vue";
import { ThumbsUp } from "@lucide/vue";
import Popover from "../Popover.vue";
import { person } from "../../lib/messenger";
import { REACTIONS, type Reactions } from "../../lib/feed";

const props = defineProps<{ reactions: Reactions; small?: boolean }>();
const emit = defineEmits<{ react: [emoji: string | null] }>();
const top = computed(() => Object.entries(props.reactions.counts).sort((a, b) => b[1] - a[1]).slice(0, 3));
const who = computed(() => props.reactions.users.map((one) => `${one.emoji} ${person(one.id)?.name ?? "Сотрудник"}`).join("\n"));
</script>

<template>
  <span class="inline-flex items-center gap-1.5">
    <Popover hover align="left" width="w-auto" up>
      <template #trigger>
      <button
        type="button"
        class="inline-flex items-center gap-1 rounded-lg transition-colors hover:text-foreground"
        :class="[small ? '' : 'px-2 py-1 text-sm hover:bg-default', reactions.mine ? 'font-semibold text-accent' : '']"
        @click="emit('react', reactions.mine ? null : '👍')"
      >
        <span v-if="reactions.mine && reactions.mine !== '👍'">{{ reactions.mine }}</span>
        <ThumbsUp v-else :class="small ? 'size-3' : 'size-4'" />
        Нравится
      </button>
      </template>
      <template #default="{ close }">
        <div class="flex gap-0.5">
          <button v-for="one in REACTIONS" :key="one" type="button" class="flex size-9 items-center justify-center rounded-lg text-xl transition-transform hover:scale-125 hover:bg-default" :class="reactions.mine === one ? 'bg-accent-soft' : ''" :aria-label="`Реакция ${one}`" @click="close(); emit('react', reactions.mine === one ? null : one)">{{ one }}</button>
        </div>
      </template>
    </Popover>
    <span v-if="reactions.total" class="inline-flex items-center gap-0.5 text-muted" :class="small ? 'text-xs' : 'text-sm'" :title="who">
      <span v-for="[emoji] in top" :key="emoji">{{ emoji }}</span>
      <span class="tabular-nums">{{ reactions.total }}</span>
    </span>
  </span>
</template>
