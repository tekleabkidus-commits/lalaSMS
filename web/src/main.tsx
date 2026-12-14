import { useEffect, useState } from "react";
import { createRoot } from "react-dom/client";
import {
  Search,
  Download,
  Plus,
  PanelLeft,
  Moon,
  Sun,
  LogOut,
  RefreshCw,
  MessagesSquare,
  Users,
  Layers,
  Send,
  Radio,
  CheckCheck,
  ArrowUpRight,
  Inbox,
  ChevronRight,
  ArrowLeft,
} from "lucide-react";
import { request, label, csv, display, type Row, type User } from "./api";
import { Brand, Editor, Login } from "./Forms";
import { navigation, pages, type Dialog } from "./pages";
import { CampaignMessages, type Campaign } from "./Campaign";
import "./style.css";
function Overview({
  data: d,
  go,
  user,
}: {
  data: Row;
  go: (k: string) => void;
  user: User;
}) {
  const total = (states?: string[]) =>
    d.states.reduce(
      (sum: number, r: Row) =>
        sum + (!states || states.includes(r.status) ? Number(r.total) : 0),
      0,
    );
  const cards = [
    ["Messages", total(), MessagesSquare, "messages"],
    ["Queued", total(["queued"]), Layers, "messages"],
    ["Sent or delivered", total(["sent", "delivered"]), Send, "receipts"],
    ["Delivered", total(["delivered"]), CheckCheck, "receipts"],
  ] as const;
  const days = Array.from({ length: 7 }, (_, i) => {
    const date = new Date();
    date.setUTCDate(date.getUTCDate() + i - 6);
    return {
      day: date.toLocaleDateString("en", { weekday: "short", timeZone: "UTC" }),
      n: Number(
        d.daily.find((r: Row) => r.day === date.toISOString().slice(0, 10))
          ?.total || 0,
      ),
    };
  });
  const max = Math.max(1, ...days.map((x) => x.n));
  return (
    <>
      <div className="cards">
        {cards.map(([title, n, Icon, key]) => (
          <article key={title}>
            <div className="flex justify-between">
              <i>
                <Icon size={19} />
              </i>
              {navigation(user).includes(key) && (
                <button aria-label={"View " + title} onClick={() => go(key)}>
                  <ArrowUpRight size={17} />
                </button>
              )}
            </div>
            <strong>{n.toLocaleString()}</strong>
            {title}
          </article>
        ))}
      </div>
      <div className="panels">
        <article>
          <div className="flex justify-between items-center">
            <h2>Message volume</h2>
            <small>7 days · UTC</small>
          </div>
          <div
            className="chart"
            role="img"
            aria-label={days.map((x) => x.day + " " + x.n).join(", ")}
          >
            {days.map((x) => (
              <div key={x.day}>
                <small>{x.n}</small>
                <b style={{ height: (100 * x.n) / max + "%" }} />
                <span>{x.day}</span>
              </div>
            ))}
          </div>
        </article>
        <article>
          <h2>Delivery breakdown</h2>
          {!total() ? (
            <Empty text="No messages recorded" />
          ) : (
            <div className="breakdown">
              {d.states.map((s: Row) => (
                <div key={s.status}>
                  <div className="flex justify-between">
                    <span>{label(s.status)}</span>
                    <b>{s.total}</b>
                  </div>
                  <progress max={total()} value={s.total} />
                </div>
              ))}
            </div>
          )}
        </article>
      </div>
      <article>
        <h2>Workspace activity</h2>
        <div className="summary">
          {["campaigns", "contacts", "tenants", "online"]
            .filter((k) => d[k] != null)
            .map((k) => (
              <div key={k}>
                <small>{k === "online" ? "Online devices" : label(k)}</small>
                <strong>{d[k]}</strong>
              </div>
            ))}
        </div>
      </article>
    </>
  );
}
function Empty({ text }: { text: string }) {
  return (
    <div className="empty">
      <Inbox />
      {text}
    </div>
  );
}
function Workspace({ user, reload }: { user: User; reload: () => void }) {
  const [campaign, selectCampaign] = useState<Campaign>();
  const [sendId, selectSend] = useState<number>();
  const [period, range] = useState("");
  const [page, setPage] = useState("overview"),
    [num, number] = useState(1),
    [search, find] = useState(""),
    [filter, choose] = useState("");
  const [dark, theme] = useState(localStorage.theme === "dark"),
    [small, toggle] = useState(innerWidth < 850);
  const [data, setData] = useState<Row>(),
    [error, show] = useState(""),
    [dialog, edit] = useState<Dialog>(),
    [tick, refresh] = useState(0);
  const [title, Icon, , create, fields] = pages[page];
  const can = (a: string) => user.abilities.includes(a),
    tenant = user.tenant_id !== null;
  const go = (k: string, selected?: Campaign, send?: number) => {
    selectCampaign(selected);
    selectSend(send);
    show("");
    setPage(k);
    number(1);
    find("");
    choose("");
    setData(undefined);
    refresh((v) => v + 1);
    if (innerWidth < 850) toggle(true);
  };
  useEffect(() => {
    let valid = true;
    async function load() {
      try {
        const d = await request(
          "/console/" +
            (page === "campaigns" && campaign
              ? "campaigns/" + campaign.id + "/sends"
              : page) +
            "?page=" +
            num +
            (sendId ? "&send=" + sendId : "") +
            (page === "usage" ? period : ""),
        );
        if (valid) {
          setData(d);
          show("");
        }
      } catch (e) {
        if (valid) {
          show((e as Error).message);
          setData(undefined);
        }
      }
    }
    load();
    const t = setInterval(load, 15000);
    return () => {
      valid = false;
      clearInterval(t);
    };
  }, [page, num, tick, period, campaign, sendId]);
  const open = (title: string, path: string, fields?: string, fixed?: Row) =>
    edit({ title, path, fields, fixed, key: crypto.randomUUID() });
  const rows: Row[] = data?.data || [];
  const visible = rows.filter(
    (r) =>
      (!filter || r.status === filter) &&
      Object.values(r).some((v) =>
        display(v).toLowerCase().includes(search.toLowerCase()),
      ),
  );
  const download = () => {
    const a = document.createElement("a");
    a.href = URL.createObjectURL(
      new Blob([csv(visible)], { type: "text/csv" }),
    );
    a.download = page + ".csv";
    a.click();
    URL.revokeObjectURL(a.href);
  };
  function actions(r: Row) {
    const buttons: React.ReactNode[] = [];
    const path = page + "/" + r.id;
    const add = (text: string, url = path, fields?: string, fixed?: Row) =>
      buttons.push(
        <button key={text} onClick={() => open(text, url, fields, fixed)}>
          {text}
        </button>,
      );
    if ((page === "staff" && r.role !== "owner") || page === "tenants")
      add(r.active ? "Suspend" : "Enable", path, undefined, {
        active: !r.active,
      });
    if (page === "devices" && !r.revoked) {
      add(r.paused ? "Resume" : "Pause", path, undefined, {
        action: r.paused ? "resume" : "pause",
      });
      add("Revoke", path, undefined, { action: "revoke" });
    }
    if (page === "sims" && !tenant && user.role === "owner")
      if (r.tenant_id != null)
        add("Set policy", path, "phone per_minute evidence", { shared: false });
      else add("Set policy", path, "phone per_minute evidence shared pool?");
    if (page === "assignments" && r.active)
      add("Unassign", page, undefined, {
        active: false,
        tenant_id: r.tenant_id,
        sim_id: r.sim_id,
      });
    if ((page === "templates" || page === "groups") && can("campaigns"))
      buttons.push(
        <button
          key="new"
          onClick={() =>
            edit({
              title: "New campaign",
              path: "campaigns",
              fields: "name",
              key: crypto.randomUUID(),
              preset:
                page === "templates"
                  ? { body: r.body }
                  : { group_name: r.group_name },
            })
          }
        >
          {page === "templates" ? "Use template" : "Draft campaign"}
        </button>,
      );
    if (
      page === "messages" &&
      r.pilot &&
      r.status === "failed" &&
      tenant &&
      can("approve")
    )
      add("Create retry draft", path + "/retry");
    if (page === "inbox") {
      if (r.status === "open") add("Resolve");
      if (can("campaigns"))
        add("Draft reply", "campaigns", "body", {
          name: "Reply #" + r.id,
          phones: r.phone,
          assignment_id: r.assignment_id,
        });
    }
    if (page === "contacts") {
      add("Record consent", path, "source", { granted: true });
      add("Opt out", path, "source", { granted: false });
    }
    if (page === "billing" && !tenant) {
      add("Adjust", "adjust", "amount reason", { tenant_id: r.id });
      add(
        "Set pricing",
        "pricing",
        "price daily_limit monthly_limit free_segments credit_limit",
        { tenant_id: r.id },
      );
    }
    if (page === "campaigns") {
      buttons.push(
        <button
          key="open"
          onClick={() => go("campaigns", { id: r.id, name: r.name })}
        >
          Open campaign
        </button>,
      );
    }
    if (
      page === "messages" &&
      r.status === "queued" &&
      !r.pilot &&
      can("simulate")
    )
      add("Simulate", "simulate/" + r.id);
    if (
      page === "messages" &&
      r.status === "queued" &&
      !r.pilot &&
      tenant &&
      user.role === "owner" &&
      user.simulation === false
    )
      add("Authorize SMS #" + r.id, path + "/pilot", "confirmation");
    if (
      page === "messages" &&
      ["draft", "queued"].includes(r.status) &&
      can("campaigns")
    )
      add("Cancel", path + "/cancel");
    if (
      page === "attempts" &&
      !r.pilot &&
      can("simulate") &&
      ["dispatching", "sent", "unconfirmed"].includes(r.state)
    )
      add("Simulate result", "callback/" + r.id, "state");
    if (page === "hooks" && r.active) add("Revoke");
    if (page === "security") {
      if (!r.mfa) add("Get authenticator key", page, "password");
      add(r.mfa ? "Disable MFA" : "Enable MFA", page, "password otp");
    }
    if (page === "tokens") add("Revoke");
    return buttons;
  }
  const details = campaign && page === "campaigns";
  const hasActions = !details && visible.some((r) => actions(r).length);
  const pager = data && (
    <div className="pager">
      <small>
        Page {num} of {data.last_page}
      </small>
      {[-1, 1].map((n) => (
        <button
          key={n}
          disabled={num + n < 1 || num + n > data.last_page}
          onClick={() => {
            number(num + n);
            setData(undefined);
            find("");
            choose("");
          }}
        >
          {n < 0 ? "Previous" : "Next"}
        </button>
      ))}
    </div>
  );
  return (
    <div className={"shell " + (small ? "small " : "") + (dark ? "dark" : "")}>
      <aside>
        <Brand />
        <small className="eyebrow">
          {tenant ? "Tenant portal" : "Platform admin"}
        </small>
        <nav>
          {navigation(user).map((k) => {
            const [name, I] = pages[k];
            return (
              <button
                className={page === k ? "active" : ""}
                key={k}
                onClick={() => go(k)}
              >
                <I size={18} />
                {name}
              </button>
            );
          })}
        </nav>
        <footer>
          <i>{user.name[0]}</i>
          <div>
            <b>{user.name}</b>
            <small>{label(user.role)}</small>
          </div>
          <button
            aria-label="Sign out"
            onClick={async () => {
              await request("/logout", {});
              reload();
            }}
          >
            <LogOut size={17} />
          </button>
        </footer>
      </aside>
      <main>
        <header>
          <button aria-label="Toggle menu" onClick={() => toggle(!small)}>
            <PanelLeft size={19} />
          </button>
          <span className="crumb">
            Workspace <ChevronRight size={14} /> {title}
          </span>
          <span className="badge">
            <Radio size={15} />{" "}
            {user.simulation === false
              ? "SMS pilot enabled"
              : "Simulation only"}
          </span>
          <button
            aria-label="Toggle theme"
            onClick={() => {
              localStorage.theme = dark ? "light" : "dark";
              theme(!dark);
            }}
          >
            {dark ? <Sun size={19} /> : <Moon size={19} />}
          </button>
        </header>
        <section className="content">
          {campaign && (
            <button
              className="go-back"
              onClick={() => go("campaigns", sendId ? campaign : undefined)}
            >
              <ArrowLeft size={16} />
              {sendId ? "Back to campaign" : "All campaigns"}
            </button>
          )}
          <div className="heading">
            <div className="min-w-0">
              <h1 className="wrap-anywhere">
                {sendId
                  ? "Recipients for message #" + sendId
                  : campaign?.name || title}
              </h1>
              <small>
                {page === "overview"
                  ? "Workspace totals and delivery activity"
                  : details
                    ? "Campaign #" + campaign.id
                    : (data?.total ?? "…") +
                      (data?.total === 1 ? " record" : " records")}{" "}
                · Refreshes every 15s
              </small>
            </div>
            <div className="flex gap-2 flex-wrap">
              <button
                aria-label="Refresh"
                onClick={() => refresh((v) => v + 1)}
              >
                <RefreshCw size={17} />
              </button>
              {page === "contacts" && (
                <button
                  onClick={() => open("Import contacts", "import", "file")}
                >
                  Import
                </button>
              )}
              {create &&
                !details &&
                (page !== "devices" || tenant) &&
                (page !== "releases" || user.role === "owner") &&
                (page !== "campaigns" || can("campaigns")) && (
                  <button
                    className="primary"
                    onClick={() => open(create, page, fields)}
                  >
                    <Plus size={17} />
                    {create}
                  </button>
                )}
            </div>
          </div>
          {page === "devices" && (
            <p className="context-note">
              {tenant
                ? "Enroll a phone for this tenant, then pair it in the Android app under Gateway → Device pairing."
                : "Tenants enroll their own phones in the tenant portal. Existing shared devices stay under platform management."}
            </p>
          )}
          {page === "sims" && tenant && (
            <p className="context-note">
              After the platform owner approves a SIM, its number appears in
              Sender numbers automatically.
            </p>
          )}
          {error && <p role="alert">{error}</p>}
          {!data ? (
            !error && <p role="status">Loading…</p>
          ) : details ? (
            <CampaignMessages
              key={campaign.id}
              campaign={campaign}
              data={data}
              user={user}
              edit={edit}
              refresh={() => {
                number(1);
                selectCampaign({ id: campaign.id, name: campaign.name });
                refresh((v) => v + 1);
              }}
              recipients={(id) => go("messages", campaign, id)}
              paginate={pager}
            />
          ) : page === "overview" ? (
            <Overview data={data} go={go} user={user} />
          ) : (
            <article className="table">
              {page === "usage" && (
                <form
                  className="toolbar"
                  onSubmit={(e) => {
                    e.preventDefault();
                    const params = new URLSearchParams();
                    new FormData(e.currentTarget).forEach((v, k) => {
                      if (v) params.set(k, String(v));
                    });
                    range("&" + params.toString());
                    number(1);
                  }}
                >
                  <label>
                    From
                    <input name="from" type="date" />
                  </label>
                  <label>
                    To
                    <input name="to" type="date" />
                  </label>
                  <label>
                    Campaign
                    <input type="number" name="campaign" />
                  </label>
                  <select aria-label="Period" name="unit">
                    {["day", "hour", "week", "month"].map((u) => (
                      <option key={u} value={u}>
                        {label(u)}
                      </option>
                    ))}
                  </select>
                  <button className="primary">Apply</button>
                </form>
              )}
              <div className="toolbar">
                <label>
                  <Search size={17} />
                  <input
                    type="search"
                    placeholder="Search this page"
                    value={search}
                    onChange={(e) => find(e.target.value)}
                  />
                </label>
                {rows[0]?.status && (
                  <select
                    aria-label="Status"
                    value={filter}
                    onChange={(e) => choose(e.target.value)}
                  >
                    <option value="">All states</option>
                    {[...new Set(rows.map((r) => r.status))].map((s) => (
                      <option key={s} value={s}>
                        {label(s)}
                      </option>
                    ))}
                  </select>
                )}
                <button disabled={!visible.length} onClick={download}>
                  <Download size={16} /> Export page
                </button>
              </div>
              {!visible.length ? (
                <Empty
                  text={rows.length ? "No matching records" : "No records yet"}
                />
              ) : (
                <div className="scroll">
                  <table>
                    <thead>
                      <tr>
                        {Object.keys(rows[0]).map((k) => (
                          <th key={k}>{label(k)}</th>
                        ))}
                        {hasActions && <th>Actions</th>}
                      </tr>
                    </thead>
                    <tbody>
                      {visible.map((r) => (
                        <tr key={JSON.stringify(r)}>
                          {Object.entries(r).map(([k, v]) => (
                            <td key={k}>
                              {page === "campaigns" && k === "name" ? (
                                <button
                                  className="campaign-link"
                                  onClick={() =>
                                    go("campaigns", { id: r.id, name: r.name })
                                  }
                                >
                                  {v}
                                </button>
                              ) : (
                                <span
                                  className={
                                    [
                                      "state",
                                      "status",
                                      "active",
                                      "approved",
                                      "available",
                                    ].includes(k)
                                      ? "pill " + v
                                      : ""
                                  }
                                >
                                  {k === "pilot"
                                    ? v
                                      ? "Phone"
                                      : "Simulation"
                                    : v &&
                                        ((k === "created_at" &&
                                          page === "campaigns") ||
                                          k === "last_seen")
                                      ? new Date(v).toLocaleString()
                                      : display(v)}
                                </span>
                              )}
                            </td>
                          ))}
                          {hasActions && (
                            <td>
                              <div className="flex gap-1">{actions(r)}</div>
                            </td>
                          )}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              {pager}
            </article>
          )}
        </section>
      </main>
      {dialog && (
        <Editor
          dialog={dialog}
          created={(c) => go("campaigns", c)}
          close={() => edit(undefined)}
          user={user}
          refresh={() => refresh((v) => v + 1)}
        />
      )}
    </div>
  );
}
function App() {
  const [user, set] = useState<User | null | undefined>();
  const reload = () =>
    request("/console/me")
      .then((d) => set(d as User))
      .catch(() => set(null));
  useEffect(() => {
    reload();
  }, []);
  if (user === undefined) return <p>Loading workspace…</p>;
  return user ? (
    <Workspace user={user} reload={reload} />
  ) : (
    <Login reload={reload} />
  );
}
createRoot(document.getElementById("root")!).render(<App />);
