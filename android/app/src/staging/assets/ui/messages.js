"use strict";
const colors = [
  ["#DAE9F9", "#22476D"],
  ["#c6f2e8", "#075d55"],
  ["#ffe3ca", "#92450e"],
  ["#cfe6ff", "#124e8d"],
  ["#ffdeec", "#96335d"],
  ["#e5edc7", "#405722"],
];
const nameOf = (m) => E(m.name || m.phone || "Unknown");
const cleanPhone = (n) => n.replace(/[\s().-]/g, "");
const titleCase = (s) =>
  s
    .replaceAll("_", " ")
    .toLowerCase()
    .replace(/^\w/, (x) => x.toUpperCase());
const failed = (m) =>
  ["FAILED", "DELIVERY_FAILED", "PARTIAL"].includes(m.state);
const mark = (m) =>
  m.state === "DELIVERED"
    ? "<span class=ok>" + I("CheckCheck", 17) + "</span>"
    : failed(m)
      ? "<span class=error>" + I("CircleAlert", 17) + "</span>"
      : "";
function face(m) {
  const i =
    Array.from(m.phone || "").reduce((a, c) => a + c.charCodeAt(0), 0) %
    colors.length;
  const initials = m.name
    ? m.name
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((w) => w[0])
        .join("")
        .toUpperCase()
    : m.phone?.slice(-2);
  return `<div class=face style="background:${colors[i][0]};color:${colors[i][1]}">${initials ? E(initials) : I("UserRound")}</div>`;
}
function threads() {
  const groups = new Map();
  for (const m of state.rows) {
    if (!groups.has(m.thread))
      groups.set(m.thread, {
        m,
        n: 0,
        star: false,
        business: false,
        search: "",
      });
    const g = groups.get(m.thread);
    if (m.type === 1 && !m.read) g.n++;
    g.star ||= m.star;
    g.business ||= m.business;
    g.search += " " + m.body;
  }
  return [...groups.values()];
}
const options = () => [
  "All",
  "Unread " +
    state.rows.filter((m) => m.type === 1 && !m.read && !m.archive && !m.block)
      .length,
  "Business",
  "Starred",
  "Archived",
  "Blocked",
];
let searchable = [];
function filterRows() {
  const q = query.toLowerCase();
  let matches = 0;
  for (const [i, el] of app.querySelectorAll(".contact").entries()) {
    const show = searchable[i].includes(q);
    el.style.display = show ? "" : "none";
    if (show) matches++;
  }
  if ($("noMatch")) $("noMatch").hidden = matches > 0;
}
function inbox() {
  const opts = options();
  const list = threads().filter(({ m, n, business, star }) =>
    filter === 5
      ? m.block
      : filter === 4
        ? m.archive && !m.block
        : !m.block && !m.archive && [true, n, business, star][filter],
  );
  searchable = list.map(({ m, search }) =>
    (m.name + " " + m.phone + search).toLowerCase(),
  );
  const contacts = list
    .map(({ m, n }) =>
      b(
        () => openChat(m),
        face(m) +
          `<div class=grow><div class=between><span class=clip>${nameOf(m)}</span><small style="${n ? "color:var(--primary);font-weight:740" : ""}">${age(m.date)}</small></div><p>${mark(m)}<span class=clip style="${n ? "font-weight:680;color:var(--ink)" : ""}">${E(m.body)}</span>${n ? "<span class=count>" + n + "</span>" : ""}</p></div>`,
        "contact",
      ),
    )
    .join("");
  const empty = `<div id=noMatch><div class=centered style="margin-top:70px">${art("message")}<h2>${list.length ? "No matches" : "No conversations yet"}</h2>${state.ready ? "<p class=sub>Your texts will appear here.</p>" : btn(state.role ? 20 : 19, "Set up SMS", "MessageSquare")}</div></div>`;
  return shell(
    brand(),
    heading(
      "Messages",
      b(25, I("SlidersHorizontal", 21), "circle", "Filter messages"),
    ) +
      "<div class=search>" +
      I("Search", 20) +
      '<input id=query aria-label="Search messages" placeholder="Search messages" value="' +
      E(query) +
      '"></div>' +
      chips(opts.slice(0, filter > 3 ? 6 : 4), filter, (i) => () => {
        filter = i;
        render();
      }) +
      contacts +
      empty +
      (state.more
        ? b(() => send("more"), "Load older messages", "link wide")
        : "") +
      '<div style="height:70px"></div>',
    0,
    b(
      state.ready ? 2 : state.role ? 20 : 19,
      I("SquarePen", 20) + "New SMS",
      "fab",
    ),
  );
}
function filters() {
  return sheet(
    inbox(),
    "Filter messages",
    "<p>Choose what to show in your inbox.</p>" +
      group(
        ...options().map((t, i) =>
          row(
            ["Inbox", "Mail", "BriefcaseBusiness", "Star", "Archive", "Ban"][i],
            t,
            "",
            () => {
              filter = i;
              back();
            },
            "",
            checkmark(filter === i),
          ),
        ),
      ),
    "Show messages",
    back,
  );
}
function openChat(m) {
  if (threadId !== m.thread) reply = "";
  person = m.phone;
  threadId = m.thread;
  selected = m;
  send("openThread", { thread: m.thread, id: m.id });
  go(1);
}
const threadRows = () => state.rows.filter((m) => m.thread === threadId);
function chat() {
  const messages = threadRows(),
    m = messages[0] || selected;
  let prev = "";
  const list = messages
    .reverse()
    .map((x) => {
      const date = day(x.date),
        out = x.type !== 1;
      const sep =
        date === prev
          ? ""
          : '<div class="center small" style="margin:10px 0 18px">' +
            date +
            "</div>";
      prev = date;
      return (
        sep +
        b(
          () => {
            selected = x;
            go(31);
          },
          E(x.body),
          "bubble " + (out ? "out" : ""),
        ) +
        `<div class="bubblemeta ${out ? "right" : ""}">${x.star ? I("Star", 15) : ""}${minutes(x.date)}${out ? " &nbsp;·&nbsp; " + titleCase(x.state) + mark(x) : ""}</div>`
      );
    })
    .join("");
  const last = messages.reverse().find((x) => x.type === 1);
  return shell(
    "<div class=bar>" +
      b(0, I("ArrowLeft"), "", "Back") +
      face(m) +
      '<div class=grow style="padding-left:8px"><h3 class=clip>' +
      nameOf(m) +
      "</h3><small>" +
      E(m.name ? person : slot(m.sub)) +
      "</small></div>" +
      b(32, I("EllipsisVertical"), "", "Conversation actions") +
      "</div>",
    list +
      (last && state.paired
        ? b(
            () => {
              selected = last;
              go(22);
            },
            I("Share2", 16) + "Share business reply",
            "link",
          )
        : ""),
    -1,
    "<div class=compose><div class=between>" +
      b(
        33,
        I("CardSim", 17) +
          "<span class=clip>" +
          sender(sub) +
          "</span>" +
          I("ChevronDown", 15),
        "link",
      ) +
      b(24, I("BookOpenText", 17) + "Templates", "link") +
      '</div><div class=row><div class="search grow"><input id=reply maxlength=1600 aria-label="Reply" placeholder="Text message" value="' +
      E(reply) +
      '"></div>' +
      b(
        () => {
          compose(person, reply, m.name);
          requestPreview();
        },
        I("ArrowUp"),
        "primary up",
        "Review message",
      ) +
      "</div></div>",
  );
}
function messageActions() {
  const m = selected,
    act = (f) => () => {
      back();
      f();
    };
  return modal(
    chat(),
    "Message actions",
    group(
      row(
        "Reply",
        "Reply",
        "",
        act(() => $("reply").focus()),
      ),
      row(
        "Forward",
        "Forward",
        "",
        act(() => compose("", m.body)),
      ),
      row(
        "Copy",
        "Copy",
        "",
        act(() => send("copy", { body: m.body })),
      ),
      row(
        "Star",
        m.star ? "Remove star" : "Star",
        "",
        act(() => pref("star:" + m.id, !m.star)),
      ),
      m.type === 1
        ? row("Mail", m.read ? "Mark unread" : "Mark read", "", () => {
            send("read", { id: m.id, value: !m.read });
            go(0);
          })
        : row(
            "Info",
            "Message details",
            "",
            act(() => go(12)),
          ),
      m.type === 1 && state.paired
        ? row(
            "Share2",
            "Share business reply",
            "",
            act(() => go(22)),
          )
        : "",
      row(
        "Trash2",
        "Delete",
        "",
        act(() => go(23)),
        "warn",
      ),
    ),
  );
}
function conversationActions() {
  const m = threadRows()[0] || selected;
  return modal(
    chat(),
    "Conversation actions",
    group(
      ...["mute", "archive", "block"].map((k, i) =>
        row(
          ["BellOff", "Archive", "Ban"][i],
          m[k] ? "Un" + k : titleCase(k),
          k === "block" ? "Hide and silence this conversation" : "",
          () => {
            pref(k + ":" + m.phone, !m[k]);
            go(0);
          },
          i === 2 ? "warn" : "",
        ),
      ),
    ),
  );
}
function share() {
  return sheet(
    chat(),
    "Share this reply?",
    "<p>Only this reply will be visible to your team. Check for private information first.</p><div class=card><b>" +
      nameOf(selected) +
      "</b><p class=sms>" +
      E(selected.body) +
      "</p>" +
      tag(E(state.name) + " · " + slot(selected.sub), "CardSim") +
      "</div>",
    "Share with team",
    () => {
      send("share", { id: selected.id, body: selected.body });
      back();
    },
  );
}
function removeMessage() {
  return sheet(
    chat(),
    "Delete this message?",
    '<p>This removes the selected text from your phone history.</p><div class="card sms">' +
      E(selected.body) +
      "</div>",
    "Delete message",
    () => {
      send("delete", { id: selected.id });
      back();
    },
    "danger",
  );
}
function saveDraft() {
  if (!external) send("draft", { to, body });
}
function compose(number, text, name = "") {
  to = number;
  body = text;
  contactName = name;
  external = false;
  saveDraft();
  go(2);
}
function simRows(callback) {
  return state.sims.length
    ? group(
        ...state.sims.map((s) =>
          row(
            "CardSim",
            E(s.operator),
            slot(s.subscription),
            () => {
              sub = s.subscription;
              send("pref", { key: "sub", value: sub });
              callback();
            },
            s.subscription === sub ? "" : "gray",
            checkmark(s.subscription === sub),
          ),
        ),
      )
    : group(
        row(
          "CardSim",
          "No active SIM",
          "Check phone access and SIM settings",
          20,
          "warn",
        ),
      );
}
function chooseSim() {
  return modal(
    historyStack.at(-1) === 1 ? chat() : smsSettings(),
    "Preferred SIM",
    simRows(back),
  );
}
function write() {
  return shell(
    appbar("New message", back, b(24, I("BookOpenText"), "", "Templates")),
    label("To") +
      '<div class="card row" style="padding:10px 14px">' +
      face({ name: contactName, phone: to }) +
      "<div class=grow>" +
      (contactName ? "<h3 class=clip>" + E(contactName) + "</h3>" : "") +
      '<input type=tel id=to class="recipient ' +
      (contactName ? "small" : "") +
      '" autocomplete=off aria-label="Recipient" placeholder="Phone number" maxlength=60 value="' +
      E(to) +
      '"></div>' +
      b(() => send("pick"), I("UserRoundPlus"), "link", "Choose a contact") +
      "</div>" +
      label("Message") +
      '<div class=card><textarea id=text rows=6 maxlength=1600 aria-label="SMS body" placeholder="Text message">' +
      E(body) +
      "</textarea><div class=rule></div><div class=between>" +
      b(24, I("LayoutTemplate", 18) + "Templates", "link") +
      "<small id=length></small></div></div>" +
      label("Send from") +
      simRows(render) +
      '<div style="height:19px"></div>' +
      btn(requestPreview, "Review SMS", "Send") +
      (body || to
        ? b(
            () => {
              to = body = contactName = "";
              saveDraft();
              render();
            },
            "Clear draft",
            "link wide",
          )
        : ""),
  );
}
function updateCount() {
  const gsm =
    /^[@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&'()*+,\-./0-9:;<=>?¡A-ZÄÖÑÜ§¿a-zäöñüà^{}\\[\]~|€\f]*$/.test(
      body,
    );
  $("length").textContent =
    body.length + " characters · " + (gsm ? "GSM-7" : "Unicode");
}
function requestPreview() {
  if (!state.ready) {
    go(state.role ? 20 : 19);
    return;
  }
  if (
    !/^\+?[0-9]{3,15}$/.test(cleanPhone(to)) ||
    !body.trim() ||
    body.length > 1600
  ) {
    toast("Enter a phone number and a message up to 1,600 characters.");
    return;
  }
  if (!lineFor(sub)) {
    toast("Choose an active SIM first.");
    return;
  }
  send("preview", { sub, to: cleanPhone(to), body, external });
}
function confirmMessage() {
  const p = preview;
  return sheet(
    write(),
    "Send this SMS?",
    "<p>Carrier charges may apply.</p><div class=card>" +
      info("Recipient", E(p.to)) +
      info("From", sender(p.sub)) +
      info("SMS parts", p.count + " · " + E(p.encoding)) +
      "<div class=rule></div><div class=sms>" +
      E(p.body) +
      "</div></div>",
    "Send SMS",
    () => {
      if (busy) return;
      if (!lineFor(p.sub)) {
        toast("Check your SIM first.");
        return;
      }
      busy = true;
      send("send", {
        to: p.to,
        body: p.body,
        sub: p.sub,
        external: p.external,
      });
    },
  );
}
function templates() {
  if (!state.ready)
    return basic(
      "Templates",
      back,
      btn(state.role ? 20 : 19, "Set up SMS", "MessageSquare"),
    );
  const items = state.templates;
  return shell(
    appbar(
      "Templates",
      back,
      b(
        () => {
          templateIndex = -1;
          templateText = historyStack.at(-1) === 2 ? body : "";
          go(35);
        },
        I("Plus"),
        "",
        "Add template",
      ),
    ),
    heading("Saved messages") +
      group(
        ...items.map((t, i) =>
          row(
            "FileText",
            E(t.split("\n")[0].slice(0, 36)),
            E(t.slice(0, 120)),
            () => {
              templateIndex = i;
              templateText = t;
              go(35);
            },
          ),
        ),
      ) +
      (!items.length
        ? "<p class=sub>Use + to save your first message.</p>"
        : ""),
  );
}
function editTemplate() {
  const save = (remove = false) => {
    let items = state.templates.slice();
    if (remove) items.splice(templateIndex, 1);
    else {
      if (!templateText.trim()) return toast("Enter a message.");
      if (templateIndex < 0 && items.length >= 100)
        return toast("You can save up to 100 templates.");
      items[templateIndex < 0 ? items.length : templateIndex] = templateText;
    }
    state.templates = items;
    send("templates", { items });
    back();
  };
  return basic(
    "Template",
    back,
    '<div class=card><textarea id=template maxlength=1600 rows=7 aria-label="Template">' +
      E(templateText) +
      "</textarea></div><br>" +
      btn(() => save(), "Save template", "Check") +
      "<br>" +
      btn(
        () => {
          if (!templateText.trim()) return;
          historyStack.pop();
          if (historyStack.at(-1) === 1) {
            reply = templateText;
            back();
          } else if (historyStack.at(-1) === 2) {
            body = templateText;
            saveDraft();
            back();
          } else compose("", templateText);
        },
        "Use template",
        "FileText",
        "secondary",
      ) +
      (templateIndex >= 0
        ? b(() => save(true), "Delete template", "link wide")
        : ""),
  );
}
app.addEventListener("input", ({ target: t }) => {
  switch (t.id) {
    case "query":
      query = t.value;
      filterRows();
      break;
    case "reply":
      reply = t.value;
      break;
    case "to":
      to = t.value;
      contactName = "";
      if (t.previousElementSibling) t.previousElementSibling.remove();
      saveDraft();
      break;
    case "text":
      body = t.value;
      saveDraft();
      updateCount();
      break;
    case "template":
      templateText = t.value;
      break;
    case "pace":
      $("seconds").textContent = t.value + " seconds minimum";
      break;
  }
});
