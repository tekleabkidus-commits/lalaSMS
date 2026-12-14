"use strict";
function toggle(key, title, icon, subtitle, invert = false) {
  const checked = invert ? !state[key] : state[key];
  return row(
    icon,
    title,
    subtitle,
    () => pref(key, !state[key]),
    "",
    '<span class="switch ' +
      (checked ? "yes" : "") +
      '" role=switch aria-checked="' +
      checked +
      '" aria-label="' +
      E(title) +
      '"><i></i></span>',
  );
}
const systemPage = (page) => () => send("settings", { page });
function preferences() {
  return shell(
    brand(),
    heading("Settings") +
      group(
        row(
          "MessageCircle",
          "Default SMS app",
          state.role ? "LalaSMS · Active" : "Choose default SMS app",
          19,
          state.role ? "good" : "gray",
        ),
        row(
          "CardSim",
          "SMS preferences",
          "SIM, delivery reports, previews",
          15,
        ),
        row(
          "ShieldCheck",
          "Privacy & sharing",
          "Business replies and protection",
          16,
        ),
      ) +
      label("Personalization") +
      group(
        row("Palette", "Appearance", "Theme and text size", 17),
        row("Languages", "Language", "English · አማርኛ text", 17, "gray"),
        row("BookOpenText", "Templates", "Saved messages", 24),
      ) +
      label("Business") +
      group(
        row(
          "Smartphone",
          "Linked device",
          E(state.name || "Connect a device"),
          8,
        ),
        row(
          "UserRoundMinus",
          "Opt-outs",
          state.stopReview
            ? "Awaiting review"
            : state.pending
              ? "Waiting for sync"
              : "Up to date",
          21,
          blocked() ? "warn" : "good",
        ),
      ),
    4,
  );
}
function smsSettings() {
  return basic(
    "SMS preferences",
    back,
    label("Messaging") +
      group(
        row("CardSim", "Preferred SIM", slot(sub), 33),
        toggle(
          "receipts",
          "Delivery reports",
          "CheckCheck",
          "When supported by your carrier",
        ),
        toggle(
          "preview",
          "Show message previews",
          "Bell",
          "Include text in notifications",
        ),
      ) +
      label("Campaigns") +
      group(
        row("Timer", "Batch spacing", state.pace + " seconds minimum", 37),
        row("CirclePause", "Pause jobs", "Stop new submissions", 7, "warn"),
      ) +
      label("Device access") +
      group(
        row(
          "ShieldCheck",
          "Permissions",
          state.ready ? "Active" : "Check SMS and phone access",
          20,
        ),
        row(
          "Bell",
          "Notification settings",
          state.notifications ? "Enabled" : "Off",
          systemPage("notifications"),
        ),
      ),
  );
}
function privacy() {
  const reply = state.rows.find(
    (m) =>
      m.type === 1 &&
      state.rows.some((x) => x.thread === m.thread && x.business),
  );
  return basic(
    "Privacy & sharing",
    back,
    heading("Your inbox stays local") +
      "<p>Share individual business replies only after checking the text. Never share passwords, security codes or banking messages.</p><br>" +
      group(
        toggle(
          "preview",
          "Hide private previews",
          "EyeOff",
          "Keep message text off the lock screen",
          true,
        ),
        row(
          "Share2",
          "Review a business reply",
          reply
            ? "Inspect the confirmation step"
            : "Select a message from your inbox",
          () => {
            if (!reply || !state.paired) return go(0);
            openChat(reply);
            go(22);
          },
        ),
        row(
          "UserRoundMinus",
          "Opt-outs",
          "Review unmatched STOP messages",
          21,
          "warn",
        ),
      ) +
      label("Device access") +
      group(row("Link", "Connected server", E(state.host || "Not paired"), 8)),
  );
}
function appearance() {
  return basic(
    "Appearance",
    back,
    heading("Theme") +
      group(
        row(
          "Sun",
          "Light",
          "",
          () => pref("dark", false),
          "",
          checkmark(!state.dark),
        ),
        row(
          "Moon",
          "Dark",
          "",
          () => pref("dark", true),
          "",
          checkmark(state.dark),
        ),
      ) +
      label("Reading") +
      group(
        row("Type", "Text size", "Follow Android settings", systemPage("size")),
        row(
          "Languages",
          "App language",
          "English · አማርኛ text support",
          systemPage("language"),
        ),
      ) +
      label("Sample") +
      "<div class=card><h3>Hana Bekele</h3>See you on Monday!<br>ሰኞ እንገናኝ!</div>",
  );
}
function setup(n) {
  const title = [
    "Your messages, together",
    "Make LalaSMS your SMS app",
    "Permissions",
  ][n - 18];
  const start = () => {
    pref("started", true);
    go(19);
  };
  const grant = () => (state.role ? send("permissions") : go(19));
  return shell(
    appbar("LalaSMS", back),
    '<div class="hero centered" style="height:205px"><div style="position:relative;width:167px;height:154px">' +
      art(n === 18 ? "plane" : "signal") +
      '</div></div><div style="height:23px"></div>' +
      heading(title) +
      (n === 18
        ? "<p>Text from either SIM and manage approved business campaigns on a dedicated phone.</p><br>" +
          group(
            row(
              "LockKeyhole",
              "Private by default",
              "Your personal inbox stays on this phone.",
              16,
              "good",
            ),
            row(
              "ShieldCheck",
              "Review before sending",
              "Check recipients and SIM first.",
              start,
            ),
          ) +
          "<br>" +
          btn(start, "Get started", "ArrowRight")
        : n === 19
          ? '<p>Android will route messages from both SIMs to LalaSMS. You can change this later in system settings.</p><br><div class="card stack"><b class=error>Use a dedicated test phone</b>SMS can incur charges. This version cannot send or retrieve MMS media.</div><br>' +
            (state.role
              ? btn(20, "Check permissions", "ShieldCheck") +
                b(systemPage("default"), "Change default apps", "link wide")
              : btn(
                  () => send("role"),
                  "Choose default SMS app",
                  "MessageSquare",
                ) +
                b(
                  () => {
                    pref("started", true);
                    go(8);
                  },
                  "Continue in monitor mode",
                  "link wide",
                ))
          : group(
              row(
                "MessageSquare",
                "SMS access",
                "Read, send and receive SMS",
                grant,
                state.ready ? "good" : "",
              ),
              row(
                "CardSim",
                "Phone access",
                "Choose the correct SIM",
                grant,
                state.phoneAccess ? "good" : "",
              ),
              row(
                "Bell",
                "Notifications",
                "See new messages and errors",
                systemPage("notifications"),
                state.notifications ? "good" : "",
              ),
            ) +
            "<br>" +
            btn(state.ready ? 0 : grant, "Continue", "ArrowRight") +
            b(systemPage("app"), "Android app settings", "link wide")),
  );
}
function stops() {
  const m = state.rows.find(
    (x) =>
      x.type === 1 &&
      ["STOP", "CANCEL", "UNSUBSCRIBE", "አቁም"].includes(
        x.body.trim().toUpperCase(),
      ),
  );
  if (!state.stopReview)
    return basic(
      "Opt-outs",
      back,
      heading(state.pending ? "Sending paused" : "Up to date") +
        (state.pending
          ? "<p>Sync the pending opt-out before resuming jobs.</p><br>" +
            btn(syncNow, "Sync now", "RefreshCw")
          : "<p>No opt-outs are waiting for review on this phone.</p>"),
    );
  return basic(
    "Opt-outs",
    back,
    heading("Sending paused") +
      '<div class="card stack"><b class=error>Unmatched STOP request</b><p>We couldn’t match a reply to a campaign. Record the opt-out before resuming.</p>' +
      (m
        ? info("Latest STOP", slot(m.sub)) +
          info("Time", day(m.date) + " · " + minutes(m.date))
        : "") +
      "</div>" +
      label("Required steps") +
      group(
        row(
          "Search",
          "Find the business contact",
          "Check the sender and the receiving SIM.",
          m ? () => openChat(m) : 0,
        ),
        row(
          "UserRoundMinus",
          "Record the opt-out",
          "Verify suppression in the web console.",
          () =>
            toast(
              "Open Suppressions in the web console and record each opt-out.",
            ),
          "warn",
        ),
      ) +
      "<br>" +
      btn(
        () => {
          send("verified");
          go(8);
        },
        "I verified the opt-out",
        "ShieldCheck",
      ),
  );
}
