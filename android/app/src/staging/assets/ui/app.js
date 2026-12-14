"use strict";
let port,
  state,
  view = 0,
  actions = [],
  historyStack = [],
  busy = false,
  lastBars,
  offline = false;
let query = "",
  filter = 0,
  selected = null,
  person = "",
  threadId = -1,
  reply = "",
  contactName = "",
  external = false;
let to = "",
  body = "",
  sub = -1,
  preview = null,
  period = 0,
  category = "",
  simInfo = -1;
let jobs = [],
  batch = [],
  campaign = "",
  progress = 0,
  running = false,
  loaded = false,
  templateText = "",
  templateIndex = -1;
const E = (s) =>
  String(s ?? "").replace(
    /[&<>"']/g,
    (c) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[
        c
      ],
  );
function send(cmd, data = {}) {
  port.postMessage(JSON.stringify({ cmd, ...data }));
}
function pref(key, value) {
  state[key] = value;
  send("pref", { key, value });
  render();
}
function b(action, text, style = "", label = "") {
  const id = actions.push(action) - 1;
  return `<button class="${style}" data-action="${id}" ${label ? 'aria-label="' + E(label) + '"' : ""}>${text}</button>`;
}
const $ = (id) => document.getElementById(id),
  app = $("app");
const destinations = [
  "Messages",
  "Campaigns",
  "Gateway",
  "Reports",
  "Settings",
];
const I = (k, n = 22) =>
  icons[k].replace("<svg", '<svg width="' + n + '" height="' + n + '"');
const glyph = (icon, style = "") =>
  '<span class="glyph ' + style + '">' + I(icon, 21) + "</span>";
const btn = (target, label, icon, style = "primary") =>
  b(target, (icon ? I(icon, 20) : "") + label, style);
const tag = (t, icon) =>
  '<span class="badge">' + (icon ? I(icon, 15) : "") + t + "</span>";
const row = (
  icon,
  title,
  caption,
  target,
  style = "",
  tail = I("ChevronRight", 18),
) =>
  b(
    target,
    glyph(icon, style) +
      "<span class=grow>" +
      title +
      (caption ? "<small>" + caption + "</small>" : "") +
      "</span>" +
      tail,
    "line",
  );
const group = (...a) => "<div class=group>" + a.join("") + "</div>";
const label = (t) => "<div class=legend>" + t + "</div>";
const heading = (t, action = "") =>
  "<div class=title><h1>" + t + "</h1>" + action + "</div>";
const info = (k, v) =>
  "<div class=between><span class=small>" + k + "</span><b>" + v + "</b></div>";
const banner = (t) => "<span class=online>" + t + "</span>";
const appbar = (title, back = 0, extra = "") =>
  "<div class=bar>" +
  b(back, I("ArrowLeft"), "", "Back") +
  "<strong class=grow>" +
  title +
  "</strong>" +
  extra +
  "</div>";
function nav(selected) {
  return (
    "<footer><div class=tabbar>" +
    destinations
      .map((t, i) =>
        b(
          [0, 4, 8, 11, 14][i],
          "<span>" +
            I(
              [
                "MessagesSquare",
                "Megaphone",
                "RadioTower",
                "ChartNoAxesColumn",
                "Settings",
              ][i],
              21,
            ) +
            "</span>" +
            t,
          i === selected ? "on" : "",
        ),
      )
      .join("") +
    "</div><div class=handle></div></footer>"
  );
}
const shell = (bar, content, index = -1, extra = "") =>
  bar +
  "<main>" +
  content +
  "</main>" +
  extra +
  (index < 0 ? "<div class=handle></div>" : nav(index));
const chips = (arr, current, action) =>
  "<div class=filters>" +
  arr
    .map((t, i) =>
      b(action(i), "<span>" + t + "</span>", current === i ? "on" : ""),
    )
    .join("") +
  "</div>";
const stats = (arr) =>
  "<div class=metrics>" +
  arr
    .map(([n, t]) => "<div><b>" + n + "</b><small>" + t + "</small></div>")
    .join("") +
  "</div>";
function basic(t, back, body) {
  return shell(appbar(t, back), body);
}
const logo = '<img src="delivered.svg" width="35" height="35" alt="">';
const online = () =>
  state.paired && navigator.onLine && !offline && !!state.last;
const brand = () =>
  "<div class=bar><div class=brand>" +
  logo +
  "<div>Lala<span>SMS</span></div></div><div class=grow></div>" +
  b(
    8,
    online()
      ? banner("Online")
      : state.paired
        ? tag("Offline", "WifiOff")
        : tag("Local", "Smartphone"),
  ) +
  b(14, I("Settings", 21), "", "Settings") +
  "</div>";
function modal(base, title, content) {
  return (
    base +
    '<section role="dialog" aria-modal="true" aria-label="' +
    E(title) +
    '" class=sheet><h2>' +
    E(title) +
    "</h2>" +
    content +
    b(back, "Cancel", "link wide") +
    "</section>"
  );
}
const sheet = (base, title, content, yes, action, style = "primary") =>
  modal(base, title, content + btn(action, yes, "", style));
const checkmark = (on) => I(on ? "CircleCheck" : "Circle", 21);
const lineFor = (id) => state.sims.find((s) => s.subscription === id);
const slot = (id) =>
  lineFor(id)
    ? "SIM " + (lineFor(id).slot + 1)
    : id > 0
      ? "Subscription #" + Number(id)
      : "Choose SIM";
const sender = (id) =>
  slot(id) + (lineFor(id) ? " · " + E(lineFor(id).operator) : "");
const minutes = (date) =>
  new Date(date)
    .toLocaleTimeString("en-US", {
      hour: "numeric",
      minute: "2-digit",
      hour12: false,
    })
    .replace(/^0/, "");
const today = (n = 1) => {
  const d = new Date();
  d.setHours(0, 0, 0, 0);
  d.setDate(d.getDate() - n + 1);
  return +d;
};
const day = (date) =>
  date >= today()
    ? "Today"
    : date >= today(2)
      ? "Yesterday"
      : new Date(date).toLocaleDateString("en-GB", {
          day: "numeric",
          month: "short",
        });
const age = (date) => (date >= today() ? minutes(date) : day(date));
function toast(text) {
  app.querySelector(".toast")?.remove();
  const p = document.createElement("div");
  p.className = "toast";
  p.setAttribute("role", "status");
  p.textContent = text;
  app.append(p);
  setTimeout(() => p.remove(), 4600);
}
function go(n, replace = false) {
  if (n === 4 && running) n = 6;
  if (n !== view) {
    if ([0, 4, 6, 8, 11, 14].includes(n)) historyStack = [];
    else if (!replace) historyStack.push(view);
    view = n;
  }
  render(true);
}
function back() {
  if (historyStack.length) {
    view = historyStack.pop();
    render(true);
  } else if (view === 0 && query) {
    query = "";
    render();
  } else if (view !== 0 && view !== 18) go(0);
  else send("close");
}
function run(action) {
  if (typeof action === "function") action();
  else if (typeof action === "number") go(action);
}
app.addEventListener("click", (ev) => {
  const target = ev.target.closest("button");
  if (!target || target.closest("[inert]")) return;
  run(actions[+target.dataset.action]);
});
function render(reset = false) {
  if (!state) return;
  const focus = reset ? null : document.activeElement;
  const scroll = reset ? 0 : app.querySelector("main")?.scrollTop || 0;
  const sheetTop = reset ? 0 : app.querySelector(".sheet")?.scrollTop || 0;
  const input = focus?.id,
    from = focus?.selectionStart,
    end = focus?.selectionEnd;
  const fields = reset
    ? []
    : Array.from(app.querySelectorAll("input,textarea"))
        .filter((el) => ["host", "code", "job", "pace"].includes(el.id))
        .map((el) => [el.id, el.value]);
  if (lastBars !== state.dark) {
    lastBars = state.dark;
    send("bars", { dark: state.dark });
  }
  actions = [];
  app.className = state.dark ? "dark" : "";
  const statusMessage = reset ? null : app.querySelector(".toast");
  app.innerHTML = page(view);
  if (statusMessage) app.append(statusMessage);
  const main = app.querySelector("main"),
    dialog = app.querySelector(".sheet");
  if (dialog) {
    for (const child of app.children)
      if (child !== dialog) child.setAttribute("inert", "");
    dialog.scrollTop = sheetTop;
  }
  if (main) main.scrollTop = reset && view === 1 ? main.scrollHeight : scroll;
  for (const [id, val] of fields) if ($(id)) $(id).value = val;
  if (input && $(input)) {
    $(input).focus({ preventScroll: true });
    if (from != null) $(input).setSelectionRange(from, end);
  }
  if ($("query")) filterRows();
  if ($("length")) updateCount();
}
function page(n) {
  switch (n) {
    case 0:
      return inbox();
    case 1:
      return chat();
    case 2:
      return write();
    case 3:
      return confirmMessage();
    case 4:
    case 6:
      return campaigns();
    case 5:
      return review();
    case 7:
      return pauseSheet();
    case 8:
      return gateway();
    case 9:
      return simDetails();
    case 10:
      return pairing();
    case 11:
      return reports();
    case 12:
    case 13:
      return details();
    case 14:
      return preferences();
    case 15:
      return smsSettings();
    case 16:
      return privacy();
    case 17:
      return appearance();
    case 18:
    case 19:
    case 20:
      return setup(n);
    case 21:
      return stops();
    case 22:
      return share();
    case 23:
      return removeMessage();
    case 24:
      return templates();
    case 25:
      return filters();
    case 31:
      return messageActions();
    case 32:
      return conversationActions();
    case 33:
      return chooseSim();
    case 34:
      return activityList();
    case 35:
      return editTemplate();
    case 36:
      return journal();
    case 37:
      return spacing();
    case 38:
      return individualJobs();
  }
}
function receive({ kind, value: v }) {
  switch (kind) {
    case "state": {
      const first = !state,
        lost = state?.ready && !v.ready;
      state = v;
      if (first || lost) {
        sub = v.sub;
        if (!lineFor(sub) && v.sims.length === 1) sub = v.sims[0].subscription;
        view = v.ready ? 0 : v.started ? 8 : 18;
        if (lost) {
          person = reply = to = body = query = contactName = templateText = "";
          preview = selected = null;
          historyStack = [];
          batch = [];
          jobs = [];
          running = false;
          view = v.role ? 20 : 19;
        }
      }
      if (v.route?.external) {
        to = v.route.to;
        body = v.route.body;
        external = true;
      } else if (first && v.ready) {
        to = v.to;
        body = v.draft;
      }
      if (external && v.ready && (first || view === 20 || view === 19)) {
        go(2);
        return;
      }
      if (first && v.route?.thread > 0) {
        const m = v.rows.find((x) => x.thread === v.route.thread);
        if (m) {
          openChat(m);
          return;
        }
      }
      if (
        [1, 22, 23, 31, 32].includes(view) &&
        !v.rows.some((m) => m.thread === threadId)
      ) {
        go(0);
        return;
      }
      if (view === 20 && v.ready && v.notifications) {
        go(0);
        return;
      }
      render(first || lost);
      break;
    }
    case "notice":
      toast(v);
      break;
    case "unavailable":
      app.innerHTML =
        '<div class="centered grow"><p>Unable to load phone data.</p>' +
        b(() => send("refresh"), "Try again", "link") +
        "</div>";
      break;
    case "role":
      if (v) go(20);
      else toast("LalaSMS needs the SMS role for phone messages.");
      break;
    case "busy":
      busy = v;
      app.setAttribute("aria-busy", String(v));
      break;
    case "contact":
      to = v.phone;
      contactName = v.name;
      saveDraft();
      render();
      break;
    case "preview":
      if (
        view === 2 &&
        body === v.body &&
        sub === v.sub &&
        cleanPhone(to) === v.to
      ) {
        preview = v;
        go(3);
      }
      break;
    case "sent":
      if (!external) {
        body = to = reply = contactName = "";
      } else {
        to = state.to || "";
        body = state.draft || "";
        external = false;
      }
      preview = null;
      go(0);
      toast("Submitted to Android. Check Reports for delivery.");
      break;
    case "connected":
      offline = false;
      if (v === "pair") go(8);
      toast("Synced with LalaSMS");
      break;
    case "queue":
      loaded = true;
      jobs = v.jobs || v.ids.map((id) => ({ id, name: "Approved messages" }));
      render();
      break;
    case "review":
      batch = v;
      if ([4, 38].includes(view)) go(5);
      break;
    case "submitted":
      jobs = jobs.filter((j) => j.id !== v);
      break;
    case "progress":
      progress = v;
      render();
      break;
    case "complete":
    case "stopped":
      running = false;
      batch = [];
      go(4);
      toast(
        kind === "complete"
          ? "Submitted. Check Reports for delivery."
          : "Batch paused. Check Reports before continuing.",
      );
      break;
    case "error":
      if ([4, 5, 8, 10, 21].includes(view)) offline = true;
      if (view === 3) back();
      if (running) {
        running = false;
        go(4);
      }
      toast(v);
      break;
    case "back":
      back();
      break;
  }
}
window.addEventListener("message", (e) => {
  if (port || e.data !== "init" || !e.ports[0]) return;
  port = e.ports[0];
  port.onmessage = (ev) => receive(JSON.parse(ev.data));
  send("init");
});

window.addEventListener("offline", () => {
  offline = true;
  render();
});
window.addEventListener("online", () => {
  if (state?.paired && !busy) send("sync");
});
