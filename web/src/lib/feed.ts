/* Живая лента: записи с сервера, действия с ними и обновления в реальном
   времени (событие feed из общего канала, lib/realtime.ts): по id
   догружаются только поменявшиеся записи. Список у каждой ленты свой
   (общая лента, лента группы), события раздаются всем открытым. */

import { reactive } from "vue";
import { api, apiUrl, upload } from "./api";
import { on, startRealtime } from "./realtime";

export type PostType = "message" | "announcement" | "thanks" | "poll";
export type TargetKind = "all" | "user" | "dept" | "group";

export interface FeedFile { id: number; name: string; size: number; mime: string | null; image: boolean; url: string; remote: boolean }
export interface Reactions { counts: Record<string, number>; mine: string | null; users: { id: number; emoji: string }[]; total: number }
export interface Mention { id: number; name: string }
export interface FeedComment {
  id: number;
  postId: number;
  parentId: number | null;
  userId: number | null;
  body: string;
  createdAt: string | null;
  editedAt: string | null;
  files: FeedFile[];
  reactions: Reactions;
  mentions: Mention[];
  can: { edit: boolean };
}
export interface FeedTarget { kind: TargetKind; id: number; name?: string | null }
export interface FeedPost {
  id: number;
  type: PostType;
  title: string | null;
  body: string;
  authorId: number | null;
  createdAt: string | null;
  editedAt: string | null;
  toAll: boolean;
  targets: FeedTarget[];
  importantUntil: string | null;
  read: boolean;
  readCount: number;
  thanks: { badge: string; users: number[] } | null;
  poll: { multiple: boolean; options: { id: number; text: string; votes: number }[]; mine: number[]; voters: number } | null;
  files: FeedFile[];
  reactions: Reactions;
  comments: number;
  commentItems: FeedComment[];
  mentions: Mention[];
  can: { edit: boolean; delete: boolean };
}
export interface PostInput {
  type?: PostType;
  title?: string | null;
  body?: string;
  targets?: { kind: TargetKind; id?: number }[];
  thanks?: number[];
  badge?: string;
  options?: string[];
  multiple?: boolean;
  important_until?: string | null;
  file_ids?: number[];
  remove_files?: number[];
}
export interface FeedTargets {
  departments: { id: number; name: string }[];
  groups: { id: number; name: string; avatar: string | null }[];
  can: { post: boolean; announce: boolean; all: boolean };
  badges: string[];
  reactions: string[];
}

export const BADGES: Record<string, { emoji: string; label: string }> = {
  thanks: { emoji: "🙏", label: "Спасибо" },
  cup: { emoji: "🏆", label: "Кубок" },
  star: { emoji: "⭐", label: "Звезда" },
  heart: { emoji: "❤️", label: "С любовью" },
  idea: { emoji: "💡", label: "За идею" },
  rocket: { emoji: "🚀", label: "Ракета" },
  gift: { emoji: "🎁", label: "Подарок" },
  like: { emoji: "👍", label: "Молодец" },
  crown: { emoji: "👑", label: "Корона" },
  fire: { emoji: "🔥", label: "Огонь" },
};
export const REACTIONS = ["👍", "❤️", "😂", "😮", "😢", "🔥", "👏", "🎉"];
export const TYPE_LABEL: Record<PostType, string> = { message: "Сообщение", announcement: "Объявление", thanks: "Благодарность", poll: "Опрос" };

/* ---------- Запросы ---------- */

export interface FeedPage { posts: FeedPost[]; more: boolean; me: number; unreadImportant: number }
export const fetchFeed = (query: Record<string, string | number | null | undefined>) => {
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) if (value != null && value !== "") params.set(key, String(value));
  return api<FeedPage>("GET", `feed?${params}`);
};
export const fetchPosts = (ids: number[]) => api<{ posts: FeedPost[] }>("GET", `feed?ids=${ids.join(",")}`).then((r) => r.posts);
export const fetchPost = (id: number) => api<FeedPost>("GET", `feed/${id}`);
export const createPost = (input: PostInput) => api<FeedPost>("POST", "feed", input);
export const updatePost = (id: number, input: PostInput) => api<FeedPost>("PATCH", `feed/${id}`, input);
export const deletePost = (id: number) => api<null>("DELETE", `feed/${id}`);
export const markRead = (id: number) => api<FeedPost>("POST", `feed/${id}/read`);
export const fetchReaders = (id: number) => api<{ userId: number; at: string | null }[]>("GET", `feed/${id}/readers`);
export const vote = (id: number, options: number[]) => api<FeedPost>("POST", `feed/${id}/vote`, { options });
export const reactPost = (id: number, emoji: string | null) => api<FeedPost>("POST", `feed/${id}/react`, { emoji });
export const fetchComments = (id: number) => api<FeedComment[]>("GET", `feed/${id}/comments`);
export const addComment = (id: number, body: string, parentId: number | null, fileIds: number[]) =>
  api<FeedComment>("POST", `feed/${id}/comments`, { body, parent_id: parentId, file_ids: fileIds });
export const updateComment = (id: number, body: string) => api<FeedComment>("PATCH", `feed/comments/${id}`, { body });
export const deleteComment = (id: number) => api<null>("DELETE", `feed/comments/${id}`);
export const reactComment = (id: number, emoji: string | null) => api<FeedComment>("POST", `feed/comments/${id}/react`, { emoji });
export function uploadFeedFile(file: File, onProgress?: (part: number) => void) {
  const form = new FormData();
  form.append("file", file);
  return upload<FeedFile>("feed/files", form, onProgress);
}

let targetsPromise: Promise<FeedTargets> | null = null;
export const feedTargets = (fresh = false) => (fresh || !targetsPromise ? (targetsPromise = api<FeedTargets>("GET", "feed/targets").catch((error) => { targetsPromise = null; throw error; })) : targetsPromise);

/* ---------- Живые обновления ---------- */

/* Каждая открытая лента регистрирует обработчик: ему приходят свежие
   записи (и id исчезнувших — удалены или больше не видны). */
type Listener = (fresh: FeedPost[], gone: number[], all: boolean) => void;
const listeners = new Set<Listener>();
let wired = false;
export const feedState = reactive({ unreadImportant: 0 });

export function onFeed(fn: Listener): () => void {
  listeners.add(fn);
  if (!wired) {
    wired = true;
    startRealtime();
    on("feed", async (event) => {
      const ids = (event.ids ?? []).filter((id) => Number.isInteger(id));
      if (!ids.length || !listeners.size) return;
      try {
        const fresh = await fetchPosts(ids);
        const got = new Set(fresh.map((one) => one.id));
        const gone = ids.filter((id) => !got.has(id));
        for (const one of listeners) one(fresh, gone, false);
      } catch {
        /* Не догрузили — догрузит следующий опрос/переход. */
      }
    });
    on("reset", () => {
      for (const one of listeners) one([], [], true);
    });
  }
  return () => listeners.delete(fn);
}

/* Вставить или обновить запись в списке (новые — сверху). */
export function mergePost(list: FeedPost[], post: FeedPost) {
  const at = list.findIndex((one) => one.id === post.id);
  if (at >= 0) list.splice(at, 1, post);
  else {
    const pos = list.findIndex((one) => one.id < post.id);
    list.splice(pos < 0 ? list.length : pos, 0, post);
  }
}

export function fileHref(file: FeedFile, inline = false) {
  return apiUrl(`${file.url}${inline ? "?inline=1" : ""}`);
}

export function sizeLabel(bytes: number) {
  if (!bytes) return "";
  if (bytes < 1024) return `${bytes} Б`;
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} КБ`;
  return `${(bytes / 1024 / 1024).toLocaleString("ru-RU", { maximumFractionDigits: 1 })} МБ`;
}

/* «5 минут назад», «вчера в 12:30», «3 марта 2024». */
export function when(iso: string | null) {
  if (!iso) return "";
  const date = new Date(iso);
  const diff = (Date.now() - date.getTime()) / 1000;
  const hm = date.toLocaleTimeString("ru-RU", { hour: "2-digit", minute: "2-digit" });
  if (diff < 60) return "только что";
  if (diff < 3600) return `${Math.floor(diff / 60)} мин назад`;
  const today = new Date();
  const start = new Date(today.getFullYear(), today.getMonth(), today.getDate()).getTime();
  if (date.getTime() >= start) return `сегодня в ${hm}`;
  if (date.getTime() >= start - 86_400_000) return `вчера в ${hm}`;
  const sameYear = date.getFullYear() === today.getFullYear();
  return date.toLocaleDateString("ru-RU", { day: "numeric", month: "long", ...(sameYear ? {} : { year: "numeric" }) }) + (sameYear ? ` в ${hm}` : "");
}
