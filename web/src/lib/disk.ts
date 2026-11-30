/* Диск: типы, запросы, загрузка (обычная и по частям), значки файлов. */
import { api, apiUrl, upload, ApiError, BASE, csrfToken } from "./api";

export type DiskLevel = "none" | "read" | "edit" | "full";
export interface DiskStorage { id: number; kind: "user" | "common" | "dept" | "group"; name: string; rootId: number; level: DiskLevel; userId: number | null; departmentId: number | null }
export interface DiskItem {
  id: number; type: "folder" | "file"; name: string; size: number; mime: string | null; ext: string;
  parentId: number | null; storageId: number; createdBy: number | null; updatedBy: number | null;
  createdAt: string | null; updatedAt: string | null; versionId: number | null; level: DiskLevel; linked: boolean; shared: boolean;
  storageName?: string; parentName?: string; deletedAt?: string; deletedBy?: number | null; purgeAt?: string; ownerId?: number | null;
}
export interface DiskVersion { id: number; size: number; userId: number | null; createdAt: string | null; current: boolean }
export interface DiskLink { id: number; url: string; password: boolean; expiresAt: string | null; downloads: number; createdBy: number | null; createdAt: string | null }
export interface DiskDetails extends DiskItem { crumbs: Crumb[]; storage: DiskStorage; versions?: DiskVersion[]; links: DiskLink[]; stats?: { files: number; bytes: number } }
export interface Crumb { id: number; name: string }
export interface DiskHome { storages: DiskStorage[]; shared: number; canGroups: boolean; canLinks: boolean; canManage: boolean; chunk: number }
export interface FolderView { folder: DiskItem; storage: DiskStorage; crumbs: Crumb[]; items: DiskItem[] }
export interface Right { subject: "user" | "dept" | "role" | "all"; id: string; level: "read" | "edit" | "full" }
export interface RightsView { own: Right[]; inherited: Right[]; owner: number | null; departments: { id: number; name: string }[]; roles: { key: string; title: string }[] }
export interface Attachment { id: number; name: string; size: number; mime: string | null; ext: string; createdAt: string | null; userId: number | null; ownerId: number; ownerTitle: string | null; ownerType: string; url: string }

export const LEVEL_LABEL: Record<string, string> = { read: "Чтение", edit: "Изменение", full: "Полный доступ" };
export const canEdit = (level: DiskLevel) => level === "edit" || level === "full";

export const getHome = () => api<DiskHome>("GET", "disk/home");
export const getFolder = (id: number) => api<FolderView>("GET", `disk/folders/${id}`);
export const getDetails = (id: number) => api<DiskDetails>("GET", `disk/objects/${id}`);
export const makeFolder = (parent: number, name: string, reuse = false) => api<DiskItem>("POST", `disk/folders/${parent}/folders`, { name, reuse });
export const rename = (id: number, name: string) => api<DiskItem>("PATCH", `disk/objects/${id}`, { name });
export const moveItems = (ids: number[], target: number, copy = false) => api<DiskItem[]>("POST", "disk/move", { ids, target_id: target, copy });
export const trashItems = (ids: number[]) => api<null>("POST", "disk/trash", { ids });
export const getTrash = () => api<DiskItem[]>("GET", "disk/trash");
export const restoreItems = (ids: number[]) => api<DiskItem[]>("POST", "disk/trash/restore", { ids });
export const forgetItems = (ids: number[]) => api<null>("POST", "disk/trash/delete", { ids });
export const getShared = () => api<DiskItem[]>("GET", "disk/shared");
export const search = (q: string) => api<DiskItem[]>("GET", `disk/search?q=${encodeURIComponent(q)}`);
export const subFolders = (id: number) => api<{ id: number; name: string; hasChildren: boolean }[]>("GET", `disk/folders/${id}/folders`);
export const getRights = (id: number) => api<RightsView>("GET", `disk/objects/${id}/rights`);
export const saveRights = (id: number, rights: Right[]) => api<RightsView>("PUT", `disk/objects/${id}/rights`, { rights });
export const makeLink = (id: number, input: { password?: string; days?: number | null }) => api<DiskLink>("POST", `disk/objects/${id}/links`, input);
export const dropLink = (id: number) => api<null>("DELETE", `disk/links/${id}`);
export const restoreVersion = (id: number) => api<DiskItem>("POST", `disk/versions/${id}/restore`);
export const dropVersion = (id: number) => api<null>("DELETE", `disk/versions/${id}`);
export const makeGroup = (name: string, members: number[]) => api<DiskStorage>("POST", "disk/groups", { name, members });
export const renameStorage = (id: number, name: string) => api<DiskStorage>("PATCH", `disk/storages/${id}`, { name });
export const dropStorage = (id: number) => api<null>("DELETE", `disk/storages/${id}`);
export const getAttachments = (kind: "chats" | "tasks", q: string, mine: boolean, page: number) =>
  api<{ total: number; rows: Attachment[] }>("GET", `disk/attachments?kind=${kind}&q=${encodeURIComponent(q)}&mine=${mine ? 1 : ""}&page=${page}`);
export const saveAttachment = (kind: "chats" | "tasks", id: number, folderId?: number) => api<DiskItem>("POST", "disk/attachments/save", { kind, id, folder_id: folderId ?? null });

export const fileUrl = (id: number, opts: { download?: boolean; version?: number } = {}) =>
  apiUrl(`disk/objects/${id}/download?${opts.download ? "download=1&" : ""}${opts.version ? `version=${opts.version}` : ""}`);
export const thumbUrl = (one: DiskItem) => apiUrl(`disk/objects/${one.id}/thumb?v=${one.versionId ?? 0}`);
export const previewUrl = (id: number) => apiUrl(`disk/objects/${id}/preview`);

/* ---------- Загрузка ---------- */

const SMALL = 40 * 1024 * 1024;

/* Один файл в папку: маленький — обычной формой, большой — частями по chunk байт. */
export async function uploadFile(folderId: number, file: File, chunk: number, onProgress: (part: number) => void, mode: "version" | "copy" = "version"): Promise<DiskItem> {
  if (file.size <= SMALL) {
    const form = new FormData();
    form.append("files[]", file, file.name);
    form.append("mode", mode);
    const out = await upload<DiskItem[]>(`disk/folders/${folderId}/files`, form, onProgress);
    return out[0];
  }
  const start = await api<{ token: string; chunk: number }>("POST", "disk/uploads", { folder_id: folderId, name: file.name, size: file.size, mode });
  const size = start.chunk || chunk;
  let offset = 0;
  for (;;) {
    const part = file.slice(offset, offset + size);
    const response = await fetch(`${BASE}/disk/uploads/${start.token}?offset=${offset}`, {
      method: "POST", credentials: "same-origin", body: part,
      headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", "Content-Type": "application/octet-stream", "X-CSRF-TOKEN": csrfToken() },
    });
    const json = await response.json().catch(() => null);
    if (!response.ok) throw new ApiError(response.status, json);
    offset += part.size;
    onProgress(Math.min(1, offset / file.size));
    if (json?.data?.object) return json.data.object as DiskItem;
    if (offset >= file.size) throw new ApiError(500, { message: "Сервер не подтвердил загрузку" });
  }
}

/* Файлы из перетаскивания, вместе с папками: [путь папки, файл]. */
export async function filesFromDrop(items: DataTransferItemList): Promise<{ dir: string; file: File }[]> {
  const out: { dir: string; file: File }[] = [];
  const entries = [...items].map((one) => (one.kind === "file" ? (one as DataTransferItem & { webkitGetAsEntry?: () => FileSystemEntry | null }).webkitGetAsEntry?.() : null));
  if (!entries.some(Boolean)) return [...items].map((one) => one.getAsFile()).filter((one): one is File => !!one).map((file) => ({ dir: "", file }));
  async function walk(entry: FileSystemEntry, dir: string) {
    if (entry.isFile) {
      const file = await new Promise<File>((resolve, reject) => (entry as FileSystemFileEntry).file(resolve, reject));
      out.push({ dir, file });
    } else if (entry.isDirectory) {
      const reader = (entry as FileSystemDirectoryEntry).createReader();
      const path = dir ? `${dir}/${entry.name}` : entry.name;
      for (;;) {
        const batch = await new Promise<FileSystemEntry[]>((resolve, reject) => reader.readEntries(resolve, reject));
        if (!batch.length) break;
        for (const one of batch) await walk(one, path);
      }
    }
  }
  for (const entry of entries) if (entry) await walk(entry, "");
  return out;
}

/* ---------- Вид ---------- */

export function size(bytes: number) {
  if (bytes < 1024) return `${bytes} Б`;
  const units = ["КБ", "МБ", "ГБ", "ТБ"];
  let value = bytes / 1024;
  let i = 0;
  while (value >= 1024 && i < units.length - 1) {
    value /= 1024;
    i++;
  }
  return `${value.toLocaleString("ru-RU", { maximumFractionDigits: value < 10 ? 1 : 0 })} ${units[i]}`;
}

export type Kind = "folder" | "image" | "video" | "audio" | "pdf" | "word" | "excel" | "slides" | "archive" | "text" | "code" | "other";
const EXT: Record<string, Kind> = {
  jpg: "image", jpeg: "image", png: "image", gif: "image", webp: "image", avif: "image", bmp: "image", svg: "image", heic: "image", tif: "image", tiff: "image",
  mp4: "video", webm: "video", mov: "video", avi: "video", mkv: "video", mp3: "audio", wav: "audio", ogg: "audio", m4a: "audio", flac: "audio",
  pdf: "pdf", doc: "word", docx: "word", odt: "word", rtf: "word", xls: "excel", xlsx: "excel", ods: "excel", csv: "excel",
  ppt: "slides", pptx: "slides", odp: "slides", zip: "archive", rar: "archive", "7z": "archive", gz: "archive", tar: "archive",
  txt: "text", md: "text", log: "text", json: "code", xml: "code", html: "code", css: "code", js: "code", ts: "code", php: "code", sql: "code",
};
export const kindOf = (one: { type?: string; ext: string }): Kind => (one.type === "folder" ? "folder" : EXT[one.ext] ?? "other");
/* Оттенок значка по типу. */
export const HUE: Record<Kind, number> = { folder: 45, image: 300, video: 340, audio: 270, pdf: 15, word: 225, excel: 150, slides: 30, archive: 60, text: 210, code: 190, other: 220 };
export const OFFICE = new Set(["doc", "docx", "odt", "rtf", "xls", "xlsx", "ods", "csv", "ppt", "pptx", "odp"]);
export const THUMB = new Set(["jpg", "jpeg", "png", "gif", "webp", "avif", "bmp"]);
/* Что умеем показать прямо в портале. */
export const canPreview = (one: DiskItem) => one.type === "file" && (["image", "video", "audio", "pdf", "text", "code"].includes(kindOf(one)) || OFFICE.has(one.ext));
