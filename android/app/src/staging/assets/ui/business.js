"use strict";
const amount = (n, unit) => n + " " + unit + (n === 1 ? "" : "s");
const gap = '<div style="height:17px"></div>';
const syncNow = () => send("sync");
const refreshQueue = () => {
  if (!busy) send("queue");
};
const blocked = () => state.pending || state.stopReview;
function fetchReview(list) {
  if (!state.ready) return go(state.role ? 20 : 19);
  if (blocked()) return go(21);
  if (busy || !list.length) return;
  campaign = list[0].name || "Approved messages";
  send("review", { ids: list.slice(0, 10).map((x) => x.id) });
}
function campaigns() {
  const byCampaign = new Map();
  for (const j of jobs) {
    if (!byCampaign.has(j.campaign_id)) byCampaign.set(j.campaign_id, []);
    byCampaign.get(j.campaign_id).push(j);
  }
  const [first = [], ...others] = [...byCampaign.values()];
  const list = running ? batch : first.slice(0, 10);
  const count = list.length,
    percent = count ? Math.round((progress * 100) / count) : 0;
  const ready = state.paired && state.ready && !blocked();
  let hero;
  if (running || (ready && count)) {
    hero =
      `${banner(running ? "Sending" : "Ready to review")}<h2 style="margin:16px 0 6px">${E(running ? campaign : first[0].name)}</h2><small>${sender(list[0].subscription)}</small>` +
      (running
        ? `<div class=progress><div style="width:${percent}%"></div></div><div class=between><b>${progress} of ${count} sent</b><b>${percent}%</b></div><small>Stay in the app while sending</small>`
        : stats([
            [count, "Recipients"],
            [
              list[0].segments ? list.reduce((v, j) => v + j.segments, 0) : "—",
              "SMS parts",
            ],
            [state.pace + " s", "Spacing"],
          ])) +
      '<div style="margin-top:20px">' +
      btn(
        running ? 7 : () => fetchReview(list),
        running ? "Pause batch" : "Review " + amount(count, "message"),
        running ? "Pause" : "ArrowRight",
        "light",
      ) +
      "</div>";
  } else {
    const [title, action, target] = !state.paired
      ? ["Connect a device", "Pair device", 10]
      : !state.ready
        ? ["Set up SMS", "Set up SMS", state.role ? 20 : 19]
        : blocked()
          ? ["Sending paused", "Check opt-outs", 21]
          : [
              loaded ? "Queue is empty" : "Approved jobs",
              "Refresh queue",
              refreshQueue,
            ];
    hero =
      tag("Campaigns", "Megaphone") +
      '<h2 style="margin:16px 0 40px">' +
      title +
      "</h2>" +
      btn(target, action, "ArrowRight", "light");
  }
  const recent = state.rows.filter((m) => m.business).slice(0, 4);
  return shell(
    brand(),
    heading(
      "Campaigns",
      b(
        state.paired ? refreshQueue : 10,
        I("RefreshCw", 20),
        "circle",
        "Refresh",
      ),
    ) +
      "<div class=hero>" +
      art("plane") +
      hero +
      "</div>" +
      (!running && ready
        ? label("Queue") +
          group(
            ...others.map((a) =>
              row(
                "CalendarClock",
                E(a[0].name),
                a.length + " messages · " + slot(a[0].subscription),
                () => fetchReview(a),
              ),
            ),
            row(
              "Timer",
              "Batch spacing",
              state.pace + " seconds minimum",
              37,
              "gray",
            ),
            row(
              "Clock3",
              "Review individual jobs",
              jobs.length
                ? amount(jobs.length, "message") + " available"
                : "Find a message by ID",
              38,
            ),
          )
        : "") +
      (running
        ? label("Queue") +
          group(
            ...batch
              .slice(progress, progress + 2)
              .map(
                (j, i) =>
                  "<div class=line>" +
                  glyph(i ? "Clock3" : "CalendarClock") +
                  "<span class=grow>Message #" +
                  Number(j.id) +
                  "<small>" +
                  slot(j.subscription) +
                  " · " +
                  (i ? "Waiting" : "Next submission") +
                  "</small></span></div>",
              ),
          )
        : "") +
      (recent.length
        ? label("Recent") + group(...recent.map(activityRow))
        : ""),
    1,
  );
}
function review() {
  const canSend =
    state.ready &&
    !state.local_pause &&
    !state.remote &&
    !blocked() &&
    batch.every((j) => lineFor(j.subscription));
  return shell(
    appbar("Review batch", 4),
    heading(E(campaign)) +
      "<div class=card>" +
      info("Sender", sender(batch[0].subscription)) +
      info("Recipients", batch.length) +
      info(
        "SMS parts",
        batch.reduce((n, x) => n + x.segments, 0),
      ) +
      info("Minimum spacing", state.pace + " seconds") +
      "</div>" +
      label("Personalized messages · " + batch.length) +
      group(
        ...batch.map(
          (j) =>
            '<div class="line roomy">' +
            glyph("MessageSquare") +
            "<span class=grow>" +
            E(j.phone) +
            " · " +
            slot(j.subscription) +
            " · " +
            amount(Number(j.segments), "part") +
            "<small class=sms>" +
            E(j.body) +
            "</small></span></div>",
        ),
      ) +
      '<div class="card row" style="margin-top:16px;background:var(--pale)">' +
      I("Info") +
      '<span style="font-size:14px">Carrier fees may apply. Stay in the app while the batch is sending.</span></div>' +
      gap +
      (canSend
        ? btn(
            () => {
              if (!busy) {
                running = busy = true;
                progress = 0;
                go(6);
                send("batch");
              }
            },
            "Send " + amount(batch.length, "message"),
            "Send",
          )
        : btn(
            blocked() ? 21 : 8,
            blocked()
              ? "Check opt-outs"
              : state.remote
                ? "Server paused · Check gateway"
                : "Check SIM and resume jobs",
            "RadioTower",
            "secondary",
          )),
  );
}
function pauseSheet() {
  return sheet(
    historyStack.at(-1) === 8
      ? gateway()
      : historyStack.at(-1) === 15
        ? smsSettings()
        : campaigns(),
    "Pause sending?",
    "<p>Messages already handed to Android may still be sent. The remaining recipients will stay in the queue.</p>",
    "Pause sending",
    () => {
      send("pause");
      state.local_pause = true;
      back();
    },
    "danger",
  );
}
function spacing() {
  return basic(
    "Batch spacing",
    back,
    '<div class="card stack"><b id=seconds>' +
      state.pace +
      ' seconds minimum</b><input id=pace aria-label="Seconds" type=range min=10 max=120 value="' +
      state.pace +
      '">' +
      info("10 s", "120 s") +
      "</div>" +
      gap +
      btn(
        () => {
          pref("pace", Number($("pace").value));
          back();
        },
        "Save spacing",
        "Check",
      ),
  );
}
function gateway() {
  const off = state.paired && !online();
  const last = state.lastAt
    ? Math.floor((Date.now() - state.lastAt) / 60000)
    : null;
  const lastText =
    last == null
      ? E(state.last || "Never")
      : last < 1
        ? "Just now"
        : last < 60
          ? last + " min ago"
          : new Date(state.lastAt).toLocaleDateString();
  return shell(
    brand(),
    heading("Gateway") +
      "<div class=hero>" +
      art() +
      (off
        ? tag("Offline", "WifiOff")
        : state.paired
          ? banner("Connected")
          : tag("Local", "Smartphone")) +
      '<h2 style="margin:16px 0 5px">' +
      E(state.name || "This phone") +
      "</h2><small class=last>Last sync · " +
      lastText +
      "</small>" +
      stats([
        [state.battery + "%", "Battery"],
        [state.temperature + " °C", "Temperature"],
        [state.sims.length, "Active SIMs"],
      ]) +
      "</div>" +
      (off
        ? '<div class="card row" style="margin-top:10px;padding:10px;color:var(--bad)">' +
          I("CircleAlert") +
          "Sync to check for jobs.</div>"
        : "") +
      label("SIM cards") +
      (state.sims.length
        ? group(
            ...state.sims.map((s, i) =>
              row(
                "CardSim",
                E(s.operator),
                slot(s.subscription) +
                  (s.subscription === sub ? " · Preferred" : ""),
                () => {
                  simInfo = s.subscription;
                  go(9);
                },
                i ? "good" : "",
                I(
                  [
                    "SignalZero",
                    "SignalLow",
                    "SignalMedium",
                    "SignalHigh",
                    "Signal",
                  ][s.signal] || "SignalZero",
                ),
              ),
            ),
          )
        : group(
            row("CardSim", "No active SIM", "Check phone access", () =>
              send("permissions"),
            ),
          )) +
      label("Device controls") +
      group(
        state.paired
          ? row("RefreshCw", "Sync now", "Check for new jobs", syncNow)
          : "",
        row(
          "Link",
          "Device pairing",
          E(state.host || "Connect a device"),
          10,
          "gray",
        ),
      ) +
      (state.paired
        ? gap +
          (running || !state.local_pause
            ? btn(7, "Pause all jobs", "Pause", "danger")
            : off
              ? btn(syncNow, "Reconnect", "RefreshCw", "secondary")
              : blocked()
                ? btn(21, "Review opt-outs", "UserRoundMinus", "danger")
                : btn(
                    state.ready ? () => send("resume") : state.role ? 20 : 19,
                    "Resume jobs",
                    "Play",
                    "secondary",
                  ))
        : "") +
      (state.remote && state.paired
        ? '<p class="center sub">The server has paused business sending.</p>'
        : "") +
      (state.notice ? "<p class=sub>" + E(state.notice) + "</p>" : "") +
      b(36, "Simulation journal", "link wide"),
    2,
  );
}
function journal() {
  return basic(
    "Simulation journal",
    back,
    heading("Gateway activity") +
      "<div class=card>" +
      ["accepted", "dispatching", "sent", "delivered", "failed", "unconfirmed"]
        .map((k) => info(titleCase(k), Number(state.counts[k] || 0)))
        .join("") +
      "</div>" +
      state.recent.map((t) => "<p class=sub>" + E(t) + "</p>").join(""),
  );
}
function simDetails() {
  const sim = lineFor(simInfo);
  if (!sim) return basic("SIM details", back, "SIM unavailable");
  const parts = state.rows
    .filter((m) => m.sub === simInfo && m.date >= today())
    .flatMap((m) => m.parts || [])
    .filter((p) => p.sent === -1);
  const delivered = parts.filter((p) => p.delivery === 0).length;
  return basic(
    "SIM details",
    back,
    heading(E(sim.operator)) +
      "<div class=card>" +
      info("Subscription", slot(simInfo) + " · #" + simInfo) +
      info(
        "Signal",
        sim.signal == null
          ? "Unknown"
          : ["No signal", "Low", "Fair", "Good", "Excellent"][sim.signal] +
              " · " +
              sim.signal +
              "/4",
      ) +
      info(
        "Business access",
        jobs.some((j) => j.subscription === simInfo)
          ? "Assigned jobs"
          : "Check server",
      ) +
      info("Status", banner("Available")) +
      "</div>" +
      label("Usage today") +
      "<div class=card>" +
      info("Submitted parts", parts.length) +
      info("Delivered parts", delivered) +
      info(
        "Awaiting receipt",
        parts.filter(
          (p) => p.delivery == null || (p.delivery >= 32 && p.delivery < 64),
        ).length,
      ) +
      "</div><br>" +
      btn(11, "View reports", "ChartNoAxesColumn", "secondary"),
  );
}
function pairing() {
  if (state.paired)
    return basic(
      "Linked device",
      back,
      heading(E(state.name)) +
        "<div class=card>" +
        info("Server", E(state.host)) +
        info("Last sync", E(state.last || "Never")) +
        info("App version", E(state.version)) +
        "</div><br>" +
        btn(syncNow, "Sync now", "RefreshCw"),
    );
  return basic(
    "Connect a device",
    back,
    heading("Pair with LalaSMS") +
      "<p class=sub>Get a one-time activation code from your administrator. Use a trusted HTTPS server.</p>" +
      label("Server address") +
      '<input class=entry type=url id=host aria-label="Server address" placeholder="https://sms.example.org" autocomplete=off>' +
      label("Activation code") +
      '<input class=entry type=password id=code autocomplete=off aria-label="Activation code"><br><br>' +
      btn(
        () => {
          const host = $("host").value.trim(),
            code = $("code").value.trim();
          if (!/^https:\/\/[^/?#@\s]+\/?$/.test(host) || !code)
            return toast("Enter a trusted HTTPS address and activation code.");
          send("pair", { host, code });
          $("code").value = "";
        },
        "Pair device",
        "Link",
      ) +
      "<br>" +
      group(
        row(
          "ShieldCheck",
          "Private by default",
          "Pairing does not upload your SMS history.",
          16,
          "good",
        ),
      ),
  );
}
const buckets = ["Delivered", "Sent", "Pending", "Failed"];
const bucket = (m) =>
  failed(m) ? 3 : m.state === "DELIVERED" ? 0 : m.state === "SENT" ? 1 : 2;
const rangeRows = () =>
  state.rows.filter(
    (m) => m.date >= today([1, 7, 30][period]) && [2, 4, 5].includes(m.type),
  );
const activityRow = (m) =>
  row(
    failed(m)
      ? "CircleAlert"
      : m.state === "DELIVERED"
        ? "CheckCheck"
        : m.state === "SENT"
          ? "Check"
          : "Clock3",
    nameOf(m),
    titleCase(m.state) + " · " + slot(m.sub) + " · " + age(m.date),
    () => {
      selected = m;
      go(12);
    },
    failed(m) ? "warn" : m.state === "DELIVERED" ? "good" : "",
  );
function reports() {
  const rows = rangeRows(),
    n = rows.length;
  const counts = buckets.map(
    (_, i) => rows.filter((m) => bucket(m) === i).length,
  );
  const palette = ["var(--ring)", "#1da88c", "#f3ac48", "#eb6376"];
  let end = 0;
  const ring = counts
    .map((c, i) => {
      if (!c) return "";
      const start = end;
      end += (c / n) * 100;
      return (
        palette[i] +
        " " +
        start +
        "% " +
        Math.max(start, end - 1) +
        "%,var(--card) " +
        Math.max(start, end - 1) +
        "% " +
        end +
        "%"
      );
    })
    .filter(Boolean)
    .join(",");
  const list = (i) => () => {
    category = i;
    go(34);
  };
  const download = () =>
    send("export", {
      csv:
        "Period,Messages,Delivered,Sent,Pending,Failed\r\n" +
        [[1, 7, 30][period] + " days", n, ...counts].join(",") +
        "\r\n",
    });
  return shell(
    brand(),
    heading(
      "Reports",
      b(state.ready ? download : 19, I("Download", 20), "circle", "Export"),
    ) +
      chips(["Today", "7 days", "30 days"], period, (i) => () => {
        period = i;
        render();
      }) +
      `<div class="card between" style="margin:10px 0 0"><div class=donut style="background:${n ? "conic-gradient(" + ring + ")" : "var(--soft)"}"><div><h1>${n}</h1><small>Messages</small></div></div><div class="grow stack" style="margin-left:7px">${buckets.map((t, i) => '<div class=between><span class=small><i style="display:inline-block;width:10px;height:10px;border-radius:3px;background:' + palette[i] + ';margin-right:7px"></i>' + t + "</span><b>" + counts[i] + "</b></div>").join("")}</div></div>` +
      label("Needs attention") +
      group(
        row(
          "CircleAlert",
          "Failed messages",
          "Check the reason before retrying",
          list(3),
          "warn",
          tag(counts[3]),
        ),
        row(
          "Clock3",
          "Pending confirmation",
          "Waiting for a network report",
          list(2),
          "gray",
          tag(counts[2]),
        ),
      ) +
      label("Recent activity") +
      group(...rows.slice(0, 5).map(activityRow)) +
      (rows.length > 5
        ? b(list(-1), "View all", "link wide")
        : !n
          ? "<p class=sub>No outgoing messages in this period.</p>"
          : "") +
      (state.more
        ? b(() => send("more"), "Showing loaded SMS · Load more", "link wide")
        : ""),
    3,
  );
}
function activityList() {
  const rows = rangeRows().filter(
    (m) => category === -1 || bucket(m) === category,
  );
  return basic(
    buckets[category] || "Recent activity",
    back,
    rows.length ? group(...rows.map(activityRow)) : "No messages here.",
  );
}
function details() {
  const m = state.rows.find((x) => x.id === selected.id) || selected;
  const fail = failed(m),
    parts = m.parts || [];
  const reason = (p) =>
    ({ 2: "Radio off", 4: "No mobile service", 5: "Limit reached" })[p.sent] ||
    "Submission failed";
  const item = (icon, t, c, style) =>
    '<div class="line roomy">' +
    glyph(icon, style) +
    "<span class=grow>" +
    t +
    "<small>" +
    c +
    "</small></span></div>";
  const timeline = parts.map((p, i) => {
    const prefix = parts.length > 1 ? "Part " + (i + 1) + " · " : "";
    const sent = p.sent === -1;
    const status =
      p.sent == null ? "No confirmation" : sent ? "Sent to network" : reason(p);
    return (
      item(
        sent ? "Check" : p.sent == null ? "Clock3" : "WifiOff",
        prefix + status,
        p.sent == null
          ? "Check before retrying"
          : sent
            ? minutes(m.date)
            : "Android error " +
              Number(p.sent) +
              (p.modem != null ? " · Modem " + Number(p.modem) : ""),
        sent ? "good" : p.sent == null ? "gray" : "warn",
      ) +
      (p.delivery != null
        ? item(
            p.delivery === 0 ? "CircleCheck" : "Info",
            p.delivery === 0
              ? "Delivery confirmed"
              : p.delivery >= 64
                ? "Delivery failed"
                : "Carrier report",
            "Status " + Number(p.delivery),
            p.delivery === 0 ? "good" : "gray",
          )
        : "")
    );
  });
  return basic(
    "Message details",
    back,
    '<div class="centered card">' +
      face(m) +
      "<h2>" +
      nameOf(m) +
      '</h2><b class="' +
      (fail ? "error" : "ok") +
      '">' +
      I(
        fail ? "CircleAlert" : m.state === "DELIVERED" ? "CheckCheck" : "Info",
      ) +
      " " +
      titleCase(m.state) +
      "</b></div>" +
      label("Submission") +
      "<div class=card>" +
      info("Sender", sender(m.sub)) +
      info("Encoding", E(m.encoding || "Unknown")) +
      info("SMS parts", parts.length || "Unknown") +
      info(
        "Attempt",
        m.attempt
          ? "#" + E(m.attempt.slice(0, 6).toUpperCase())
          : "Phone history",
      ) +
      "</div>" +
      label("Status history") +
      group(
        item(
          "Check",
          parts.length ? "Accepted by device" : titleCase(m.state),
          day(m.date) + " · " + minutes(m.date),
          "good",
        ),
        ...timeline,
      ) +
      (m.retry
        ? "<p class=sub>Check signal and consent. Creating a draft does not resend the message.</p><br>" +
          btn(
            () => {
              sub = m.sub;
              compose(m.phone, m.body, m.name);
            },
            "Create retry draft",
            "FilePenLine",
          )
        : fail || m.state === "UNCONFIRMED"
          ? "<p class=sub>" +
            (m.business
              ? "Review this attempt in the web console."
              : "Check the outcome before sending another message.") +
            "</p>"
          : ""),
  );
}

function individualJobs() {
  return basic(
    "Review individual jobs",
    back,
    label("Find by ID") +
      '<div class="row"><input id=job class="entry grow" inputmode=numeric aria-label="Message ID" placeholder="Message ID">' +
      b(
        () => {
          const id = Number($("job").value);
          if (Number.isSafeInteger(id) && id > 0) fetchReview([{ id }]);
          else toast("Enter a message ID.");
        },
        "Review",
        "link",
      ) +
      "</div>" +
      label("Queue") +
      group(
        ...jobs.map((j) =>
          row(
            "MessageSquare",
            "Message #" + Number(j.id),
            E(j.name) + " · " + slot(j.subscription),
            () => fetchReview([j]),
          ),
        ),
      ),
  );
}
