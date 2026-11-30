/*
 * Виджет открытой линии Korzilla 996 — чат с сайта.
 *
 * Вставка на сайт (код есть в настройках линии в портале):
 *   <script src="https://портал/openlines/widget.js" data-line="2" async></script>
 *
 * Один файл без зависимостей: кнопка в углу и окно чата в Shadow DOM
 * (стили сайта не ломают виджет и наоборот). Посетитель узнаётся по
 * токену в localStorage. Новые сообщения — опросом: пока ничего нового,
 * сервер отвечает одной меткой и базу не трогает.
 * Запросы «простые» (GET и POST multipart без своих заголовков) —
 * без предварительного OPTIONS.
 */
(function () {
  "use strict";
  var script = document.currentScript || document.querySelector("script[data-line][src*='openlines/widget.js']");
  if (!script) return;
  var lineId = parseInt(script.getAttribute("data-line"), 10);
  if (!lineId || window["__k996ol" + lineId]) return;
  window["__k996ol" + lineId] = true;

  var api = new URL("../index.php/ol/lines/" + lineId + "/", script.src).href;
  var storeKey = "k996ol:" + new URL(script.src).host + ":" + lineId;
  var token = read(storeKey);
  var config = null;
  var state = { open: false, last: 0, v: null, messages: [], status: null, vote: false, rating: null, unread: 0, sending: false, contactsAsked: !!read(storeKey + ":c"), contactsOpen: false };
  var timer = 0;
  var root, els = {};

  function read(key) {
    try { return localStorage.getItem(key); } catch (e) { return null; }
  }
  function write(key, value) {
    try { localStorage.setItem(key, value); } catch (e) { /* приватный режим */ }
  }

  function request(method, path, data) {
    var url = api + path;
    var init = { method: method, headers: { Accept: "application/json" }, credentials: "omit", mode: "cors" };
    if (method === "GET" && data) {
      var q = new URLSearchParams();
      Object.keys(data).forEach(function (k) { if (data[k] != null) q.set(k, data[k]); });
      url += "?" + q.toString();
    } else if (data) {
      var form = data instanceof FormData ? data : new FormData();
      if (!(data instanceof FormData)) Object.keys(data).forEach(function (k) { if (data[k] != null) form.append(k, data[k]); });
      init.body = form;
    }
    return fetch(url, init).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (json) {
        if (!r.ok) {
          var err = new Error((json && (json.errors ? Object.values(json.errors)[0][0] : json.message)) || "Не получилось, попробуйте ещё раз");
          err.status = r.status;
          throw err;
        }
        return json.data;
      });
    });
  }

  /* ---------- Вид ---------- */

  var CSS = [
    ":host{all:initial}",
    "*{box-sizing:border-box;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;text-shadow:none}",
    ".btn{position:fixed;bottom:24px;z-index:2147483000;display:flex;align-items:center;gap:10px;height:56px;padding:0 20px 0 16px;border:0;border-radius:28px;color:#fff;font-size:15px;font-weight:600;cursor:pointer;box-shadow:0 8px 24px rgba(0,0,0,.18);transition:transform .15s}",
    ".btn:hover{transform:translateY(-2px)}",
    ".btn svg{width:26px;height:26px;flex:none}",
    ".badge{position:absolute;top:-4px;right:-4px;min-width:22px;height:22px;padding:0 6px;border-radius:11px;background:#ff5752;color:#fff;font-size:12px;line-height:22px;text-align:center}",
    ".win{position:fixed;bottom:24px;z-index:2147483001;display:flex;flex-direction:column;width:370px;max-width:calc(100vw - 24px);height:560px;max-height:calc(100vh - 48px);border-radius:18px;background:#fff;color:#1f2329;box-shadow:0 12px 48px rgba(0,0,0,.25);overflow:hidden}",
    "@media (max-width:480px){.win{inset:0!important;width:100%;max-width:none;height:100%;max-height:none;border-radius:0}.btn span{display:none}.btn{padding:0 15px}}",
    ".head{display:flex;align-items:center;gap:12px;padding:16px 16px 14px;color:#fff}",
    ".head b{display:block;font-size:16px;line-height:1.25}",
    ".head small{display:block;margin-top:2px;font-size:12.5px;opacity:.9}",
    ".head .x{margin-left:auto;width:32px;height:32px;border:0;border-radius:16px;background:rgba(255,255,255,.2);color:#fff;font-size:20px;line-height:32px;cursor:pointer}",
    ".list{flex:1;overflow-y:auto;padding:14px 12px;background:#f3f5f7;display:flex;flex-direction:column;gap:6px}",
    ".msg{max-width:82%;padding:8px 12px;border-radius:14px;font-size:14px;line-height:1.4;white-space:pre-wrap;word-wrap:break-word;overflow-wrap:anywhere}",
    ".msg.me{align-self:flex-end;color:#fff;border-bottom-right-radius:4px}",
    ".msg.them{align-self:flex-start;background:#fff;border-bottom-left-radius:4px;box-shadow:0 1px 2px rgba(0,0,0,.06)}",
    ".msg .who{display:block;margin-bottom:2px;font-size:12px;font-weight:600;opacity:.7}",
    ".msg time{display:block;margin-top:2px;font-size:11px;opacity:.6;text-align:right}",
    ".msg a{color:inherit}",
    ".msg img{display:block;max-width:100%;max-height:220px;margin-top:4px;border-radius:8px}",
    ".sys{align-self:center;max-width:90%;padding:4px 10px;border-radius:10px;background:rgba(0,0,0,.05);color:#6b7280;font-size:12px;text-align:center}",
    ".empty{margin:auto;padding:20px;color:#6b7280;font-size:14px;text-align:center}",
    ".vote{align-self:center;display:flex;gap:8px;margin:4px 0}",
    ".vote button{padding:8px 14px;border:1px solid #d6dbe1;border-radius:18px;background:#fff;font-size:14px;cursor:pointer}",
    ".form{padding:12px;border-top:1px solid #e6e9ed;background:#fff;display:flex;flex-direction:column;gap:8px}",
    ".form p{margin:0;font-size:13px;color:#4b5563}",
    ".form input{width:100%;height:38px;padding:0 12px;border:1px solid #d6dbe1;border-radius:10px;font-size:14px;outline:none}",
    ".form input:focus,.foot textarea:focus{border-color:#9aa4b2}",
    ".row{display:flex;gap:8px}",
    ".row button{flex:1;height:36px;border:0;border-radius:10px;font-size:14px;cursor:pointer}",
    ".ghost{background:#eef1f4;color:#374151}",
    ".foot{display:flex;align-items:flex-end;gap:6px;padding:10px;border-top:1px solid #e6e9ed;background:#fff}",
    ".foot textarea{flex:1;min-height:40px;max-height:120px;padding:10px 12px;border:1px solid #d6dbe1;border-radius:12px;font-size:14px;line-height:1.35;resize:none;outline:none}",
    ".icon{flex:none;width:40px;height:40px;border:0;border-radius:20px;background:transparent;color:#6b7280;cursor:pointer;display:flex;align-items:center;justify-content:center}",
    ".icon svg{width:22px;height:22px}",
    ".send{color:#fff}",
    ".send:disabled{opacity:.5;cursor:default}",
    ".files{display:flex;flex-wrap:wrap;gap:4px;padding:0 10px 8px;background:#fff}",
    ".files span{padding:3px 8px;border-radius:8px;background:#eef1f4;font-size:12px}",
    ".err{padding:6px 12px;background:#fff1f1;color:#c62828;font-size:13px}",
  ].join("");

  var ICON_CHAT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>';
  var ICON_CLIP = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>';
  var ICON_SEND = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4z"/><path d="M22 2 11 13"/></svg>';

  function el(tag, attrs, html) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === "style") node.style.cssText = attrs[k];
      else if (k.slice(0, 2) === "on") node.addEventListener(k.slice(2), attrs[k]);
      else node.setAttribute(k, attrs[k]);
    });
    if (html != null) node.innerHTML = html;
    return node;
  }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; });
  }
  /* Текст с переносами и ссылками. */
  function text(s) {
    return esc(s).replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
  }
  function time(iso) {
    try { return new Date(iso).toLocaleTimeString("ru-RU", { hour: "2-digit", minute: "2-digit" }); } catch (e) { return ""; }
  }
  function fileUrl(f, download) {
    return api + "files/" + f.id + "?token=" + encodeURIComponent(token) + (download ? "&download=1" : "");
  }

  function build() {
    var host = el("div", { id: "k996-openline-" + lineId });
    document.body.appendChild(host);
    root = host.attachShadow ? host.attachShadow({ mode: "open" }) : host;
    root.appendChild(el("style", {}, CSS));
    var side = config.position === "left" ? "left:24px" : "right:24px";
    var color = config.color;

    els.btn = el("button", { class: "btn", type: "button", style: side + ";background:" + color, "aria-label": config.button, onclick: toggle }, ICON_CHAT + "<span>" + esc(config.button) + "</span>");
    els.badge = el("i", { class: "badge", style: "display:none" });
    els.btn.appendChild(els.badge);
    root.appendChild(els.btn);

    els.win = el("div", { class: "win", style: side + ";display:none", role: "dialog", "aria-label": config.title });
    var head = el("div", { class: "head", style: "background:" + color }, "<div><b>" + esc(config.title) + "</b><small>" + esc(config.online ? config.subtitle : "Сейчас не в сети — оставьте сообщение") + "</small></div>");
    head.appendChild(el("button", { class: "x", type: "button", "aria-label": "Закрыть", onclick: toggle }, "×"));
    els.list = el("div", { class: "list" });
    els.err = el("div", { class: "err", style: "display:none" });
    els.form = el("div", { class: "form", style: "display:none" });
    els.files = el("div", { class: "files", style: "display:none" });
    var foot = el("div", { class: "foot" });
    els.file = el("input", { type: "file", multiple: "", style: "display:none", onchange: showFiles });
    els.text = el("textarea", { rows: "1", placeholder: "Введите сообщение…", oninput: grow, onkeydown: function (e) { if (e.key === "Enter" && !e.shiftKey) { e.preventDefault(); send(); } } });
    els.send = el("button", { class: "icon send", type: "button", style: "background:" + color, "aria-label": "Отправить", onclick: send }, ICON_SEND);
    foot.appendChild(el("button", { class: "icon", type: "button", "aria-label": "Прикрепить файл", onclick: function () { els.file.click(); } }, ICON_CLIP));
    foot.appendChild(els.text);
    foot.appendChild(els.send);
    foot.appendChild(els.file);
    [head, els.list, els.err, els.form, els.files, foot].forEach(function (n) { els.win.appendChild(n); });
    root.appendChild(els.win);
  }

  function grow() {
    els.text.style.height = "auto";
    els.text.style.height = Math.min(120, els.text.scrollHeight) + "px";
  }
  function showFiles() {
    var list = Array.prototype.slice.call(els.file.files || []);
    els.files.innerHTML = list.map(function (f) { return "<span>" + esc(f.name) + "</span>"; }).join("");
    els.files.style.display = list.length ? "flex" : "none";
  }
  function error(message) {
    els.err.textContent = message || "";
    els.err.style.display = message ? "block" : "none";
  }

  function render() {
    var stick = els.list.scrollHeight - els.list.scrollTop - els.list.clientHeight < 60;
    var html = "";
    if (!state.messages.length) html = '<div class="empty">' + esc(config.online ? "Задайте вопрос — мы ответим здесь же." : config.offline) + "</div>";
    state.messages.forEach(function (m) {
      if (m.from === "system") { html += '<div class="sys">' + esc(m.body) + "</div>"; return; }
      var mine = m.from === "visitor";
      var files = (m.files || []).map(function (f) {
        return f.image
          ? '<a href="' + fileUrl(f) + '" target="_blank" rel="noopener"><img src="' + fileUrl(f) + '" alt="' + esc(f.name) + '"></a>'
          : '<a href="' + fileUrl(f, true) + '" target="_blank" rel="noopener">📎 ' + esc(f.name) + "</a>";
      }).join("<br>");
      html += '<div class="msg ' + (mine ? "me" : "them") + '"' + (mine ? ' style="background:' + config.color + '"' : "") + ">" +
        (!mine && m.name ? '<span class="who">' + esc(m.name) + "</span>" : "") +
        (m.body ? text(m.body) : "") + (files ? (m.body ? "<br>" : "") + files : "") +
        "<time>" + time(m.at) + "</time></div>";
    });
    els.list.innerHTML = html;
    if (state.vote && !state.rating) {
      var vote = el("div", { class: "vote" });
      vote.appendChild(el("button", { type: "button", onclick: function () { rate("like"); } }, "👍 Хорошо"));
      vote.appendChild(el("button", { type: "button", onclick: function () { rate("dislike"); } }, "👎 Плохо"));
      els.list.appendChild(vote);
    }
    if (stick || state.justSent) els.list.scrollTop = els.list.scrollHeight;
    state.justSent = false;
    els.badge.style.display = state.unread && !state.open ? "block" : "none";
    els.badge.textContent = state.unread > 9 ? "9+" : String(state.unread);
  }

  function contactsForm() {
    els.form.innerHTML = "";
    els.form.appendChild(el("p", {}, "Оставьте контакты — так мы сможем ответить, даже если вы закроете страницу."));
    var name = el("input", { placeholder: "Имя", autocomplete: "name" });
    var phone = el("input", { placeholder: "Телефон", type: "tel", autocomplete: "tel" });
    var email = el("input", { placeholder: "Почта", type: "email", autocomplete: "email" });
    var row = el("div", { class: "row" });
    var done = function () { state.contactsOpen = false; state.contactsAsked = true; write(storeKey + ":c", "1"); els.form.style.display = "none"; };
    row.appendChild(el("button", { type: "button", class: "ghost", onclick: done }, "Не сейчас"));
    row.appendChild(el("button", { type: "button", style: "background:" + config.color + ";color:#fff", onclick: function () {
      request("POST", "contacts", { token: token, name: name.value.trim(), phone: phone.value.trim(), email: email.value.trim() })
        .then(function () { done(); error(""); poll(true); })
        .catch(function (e) { error(e.message); });
    } }, "Отправить"));
    [name, phone, email, row].forEach(function (n) { els.form.appendChild(n); });
    els.form.style.display = "flex";
  }

  /* ---------- Данные ---------- */

  function apply(data, fresh) {
    if (!data) return;
    if (data.v != null) state.v = data.v;
    if (!("messages" in data)) return;
    var known = {};
    state.messages.forEach(function (m) { known[m.id] = true; });
    var incoming = (data.messages || []).filter(function (m) { return !known[m.id]; });
    if (fresh) state.messages = data.messages || [];
    else state.messages = state.messages.concat(incoming);
    if (!fresh && !state.open) state.unread += incoming.filter(function (m) { return m.from === "operator" || m.from === "bot"; }).length;
    if (data.last != null) state.last = Math.max(state.last, data.last);
    state.status = data.status;
    state.vote = !!data.vote;
    state.rating = data.rating;
    render();
  }

  function start() {
    var q = new URLSearchParams(location.search);
    var data = { token: token, page: location.href.slice(0, 1000), referrer: document.referrer.slice(0, 1000) };
    var form = new FormData();
    Object.keys(data).forEach(function (k) { if (data[k]) form.append(k, data[k]); });
    ["utm_source", "utm_medium", "utm_campaign", "utm_content", "utm_term"].forEach(function (k) { if (q.get(k)) form.append("utm[" + k + "]", q.get(k)); });
    return request("POST", "start", form).then(function (out) {
      token = out.token;
      write(storeKey, token);
      if (out.visitor && (out.visitor.name || out.visitor.phone || out.visitor.email)) state.contactsAsked = true;
      apply(out, true);
    });
  }

  function poll(force) {
    if (!token) return Promise.resolve();
    return request("GET", "poll", { token: token, v: force ? null : state.v, after: state.last })
      .then(function (out) { apply(out, force && !state.last); })
      .catch(function (e) {
        if (e.status === 401) { token = null; write(storeKey, ""); }
      });
  }

  function schedule() {
    clearTimeout(timer);
    var delay = document.hidden ? 30000 : state.open ? 3000 : 15000;
    timer = setTimeout(function () { poll(false).then(schedule, schedule); }, delay);
  }

  function send() {
    var body = els.text.value.trim();
    var files = Array.prototype.slice.call(els.file.files || []);
    if ((!body && !files.length) || state.sending) return;
    if (files.length > config.files.max) return error("Не больше " + config.files.max + " файлов за раз");
    state.sending = true;
    els.send.disabled = true;
    var go = token ? Promise.resolve() : start();
    go.then(function () {
      var form = new FormData();
      form.append("token", token);
      form.append("after", String(state.last));
      if (body) form.append("body", body);
      files.forEach(function (f) { form.append("files[]", f); });
      return request("POST", "messages", form);
    }).then(function (out) {
      els.text.value = "";
      els.file.value = "";
      showFiles();
      grow();
      error("");
      state.justSent = true;
      apply(out, false);
      if (config.askContacts && !state.contactsAsked && !state.contactsOpen) {
        state.contactsOpen = true;
        contactsForm();
      }
    }).catch(function (e) { error(e.message); })
      .then(function () { state.sending = false; els.send.disabled = false; });
  }

  function rate(value) {
    request("POST", "rate", { token: token, rating: value }).then(function () { state.rating = value; poll(true); }).catch(function (e) { error(e.message); });
  }

  function toggle() {
    state.open = !state.open;
    els.win.style.display = state.open ? "flex" : "none";
    els.btn.style.display = state.open ? "none" : "flex";
    if (state.open) {
      state.unread = 0;
      (token ? poll(true) : start()).then(function () { render(); els.list.scrollTop = els.list.scrollHeight; els.text.focus(); }).catch(function (e) { error(e.message); });
    }
    render();
    schedule();
  }

  function init() {
    request("GET", "config").then(function (out) {
      config = out;
      build();
      render();
      if (token) poll(true).then(schedule);
      document.addEventListener("visibilitychange", schedule);
    }).catch(function () { /* линия выключена или сайт не подключён — ничего не показываем */ });
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
