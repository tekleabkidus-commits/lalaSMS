import { useEffect, useState, type FormEvent } from "react";
import {
  CalendarClock,
  Contact,
  MessageSquarePlus,
  Radio,
  Users,
  X,
} from "lucide-react";
import { label, request, type Row, type User } from "./api";
import type { Dialog } from "./pages";

export type Campaign = { id: number; name: string; preset?: Row };

async function options(page: string, signal: AbortSignal) {
  const rows: Row[] = [];
  for (let n = 1; !signal.aborted; n++) {
    const result = await request("/console/" + page + "?page=" + n);
    rows.push(...result.data);
    if (n >= result.last_page) break;
  }
  return rows;
}

function Composer({
  campaign,
  contacts,
  close,
  saved,
}: {
  campaign: Campaign;
  contacts: boolean;
  close: () => void;
  saved: () => void;
}) {
  const [key] = useState(() => crypto.randomUUID());
  const [senders, setSenders] = useState<Row[]>();
  const [groups, setGroups] = useState<Row[]>([]);
  const [templates, setTemplates] = useState<Row[]>([]);
  const [body, setBody] = useState<string>(campaign.preset?.body || "");
  const [group, setGroup] = useState(!!campaign.preset?.group_name);
  const [preview, setPreview] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  useEffect(() => {
    const abort = new AbortController();
    const load = (page: string) => options(page, abort.signal);
    Promise.all([
      load("senders"),
      contacts ? load("groups") : [],
      contacts ? load("templates") : [],
    ])
      .then(([numbers, audience, library]) => {
        if (abort.signal.aborted) return;
        setSenders(numbers);
        setGroups(audience);
        setTemplates(library);
      })
      .catch((err) => setError(err.message));
    return () => abort.abort();
  }, [contacts]);

  useEffect(() => {
    setPreview("");
    if (!body.trim()) return;
    let current = true;
    const timer = setTimeout(async () => {
      try {
        const data = await request("/console/preview", { body });
        if (current)
          setPreview(
            data.encoding +
              " · " +
              data.segments +
              (data.segments === 1 ? " segment" : " segments") +
              " before personalization",
          );
      } catch {
        if (current) setPreview("Preview unavailable");
      }
    }, 400);
    return () => {
      current = false;
      clearTimeout(timer);
    };
  }, [body]);

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault();
    const fields = new FormData(e.currentTarget);
    setBusy(true);
    setError("");
    try {
      const date = String(fields.get("scheduled_at") || "");
      const data: Row = { assignment_id: fields.get("assignment_id"), body };
      if (date) data.scheduled_at = new Date(date).toISOString();
      if (group) data.group_name = fields.get("group_name");
      else
        data.phones = String(fields.get("phones"))
          .split(/[,\n]+/)
          .map((s) => s.trim())
          .filter(Boolean);
      await request("/console/campaigns/" + campaign.id + "/sends", data, key);
      saved();
    } catch (err) {
      setError((err as Error).message);
      setBusy(false);
    }
  }

  return (
    <article className="composer">
      <form onSubmit={submit}>
        <div className="flex justify-between items-center">
          <h2>New message</h2>
          <button
            type="button"
            aria-label="Close composer"
            disabled={busy}
            onClick={close}
          >
            <X size={19} />
          </button>
        </div>
        <div className="compose-grid">
          <div>
            <label>
              Sender number
              <select
                name="assignment_id"
                required
                defaultValue={campaign.preset?.assignment_id || ""}
                key={senders ? "ready" : "waiting"}
              >
                <option value="" disabled>
                  {senders ? "Choose a sender" : "Loading senders…"}
                </option>
                {senders?.map((s) => (
                  <option value={s.id} key={s.id}>
                    {s.phone} · {s.operator}
                    {!s.available ? " (unavailable)" : ""}
                  </option>
                ))}
              </select>
            </label>
            {senders?.length === 0 && (
              <p role="status">
                No approved sender yet. Pair a phone under Devices and ask the
                platform owner to approve its SIM.
              </p>
            )}
            <fieldset>
              <legend>Recipients</legend>
              <div className="audience">
                <button
                  type="button"
                  aria-pressed={!group}
                  onClick={() => setGroup(false)}
                >
                  <Contact size={16} />
                  Numbers
                </button>
                <button
                  type="button"
                  aria-pressed={group}
                  onClick={() => setGroup(true)}
                >
                  <Users size={16} />
                  Contact group
                </button>
              </div>
              <div hidden={group}>
                <textarea
                  aria-label="Registered numbers"
                  name="phones"
                  placeholder="Enter registered numbers"
                  disabled={group}
                  required={!group}
                />
                <small>Separate numbers with commas or line breaks.</small>
              </div>
              <div hidden={!group}>
                {contacts ? (
                  <select
                    aria-label="Contact group"
                    name="group_name"
                    required={group}
                    disabled={!group}
                    key={groups.length}
                    defaultValue={campaign.preset?.group_name || ""}
                  >
                    <option disabled value="">
                      {groups.length
                        ? "Choose a group"
                        : "No contact groups yet"}
                    </option>
                    {groups.map((g) => (
                      <option key={g.group_name} value={g.group_name}>
                        {g.group_name} ({g.contacts})
                      </option>
                    ))}
                  </select>
                ) : (
                  <input
                    aria-label="Contact group"
                    placeholder="Group name"
                    name="group_name"
                    disabled={!group}
                    required={group}
                  />
                )}
              </div>
            </fieldset>
          </div>
          <div>
            {templates.length > 0 && (
              <label>
                Template (optional)
                <select
                  value=""
                  onChange={(e) => {
                    const template = templates.find(
                      (t) => String(t.id) === e.target.value,
                    );
                    if (template) setBody(template.body);
                  }}
                >
                  <option disabled value="">
                    Insert a saved template
                  </option>
                  {templates.map((t) => (
                    <option key={t.id} value={t.id}>
                      {t.name}
                    </option>
                  ))}
                </select>
              </label>
            )}
            <label>
              Message
              <textarea
                name="body"
                rows={5}
                required
                maxLength={1600}
                placeholder="Write your SMS"
                value={body}
                onChange={(e) => setBody(e.target.value)}
              />
              <small>Use {"{{name}}"} to insert the recipient’s name.</small>
            </label>
            {preview && <small role="status">{preview}</small>}
            <label>
              Schedule (optional)
              <input name="scheduled_at" type="datetime-local" />
              <small>Local time. Leave blank to queue after approval.</small>
            </label>
          </div>
        </div>
        {error && <p role="alert">{error}</p>}
        <div className="compose-actions">
          <small>
            Saving a draft won’t send an SMS. Only contacts with consent are
            eligible.
          </small>
          <div className="flex gap-2">
            <button type="button" disabled={busy} onClick={close}>
              Cancel
            </button>
            <button className="primary" disabled={busy || !senders?.length}>
              Save draft
            </button>
          </div>
        </div>
      </form>
    </article>
  );
}

const actions: Record<string, string[]> = {
  draft: ["approve", "cancel"],
  active: ["pause", "cancel"],
  scheduled: ["pause", "cancel"],
  paused: ["resume", "cancel"],
};

export function CampaignMessages({
  campaign,
  user,
  data,
  edit,
  refresh,
  recipients,
  paginate,
}: {
  campaign: Campaign;
  user: User;
  data: Row;
  edit: (d: Dialog) => void;
  refresh: () => void;
  recipients: (id: number) => void;
  paginate: React.ReactNode;
}) {
  const [composing, compose] = useState(!!campaign.preset);
  const [preset, setPreset] = useState(campaign.preset);
  const can = (permission: string) => user.abilities.includes(permission);
  const manage = user.tenant_id !== null && can("campaigns");
  const close = () => {
    compose(false);
    setPreset(undefined);
  };
  return (
    <>
      {manage && composing ? (
        <Composer
          campaign={{ ...campaign, preset }}
          contacts={can("contacts")}
          close={close}
          saved={() => {
            close();
            refresh();
          }}
        />
      ) : (
        <div className="heading">
          <h2>Campaign messages ({data.total})</h2>
          {manage && (
            <button className="primary" onClick={() => compose(true)}>
              <MessageSquarePlus size={18} />
              Add message
            </button>
          )}
        </div>
      )}
      {!data.total && !composing && (
        <article className="empty">
          <MessageSquarePlus size={30} />
          <h2>No messages yet</h2>
          {manage && (
            <p>Add a message to choose a sender, recipients and schedule.</p>
          )}
        </article>
      )}
      {!composing &&
        data.data.map((s: Row) => (
          <article className="campaign-send" key={s.id}>
            <div className="flex items-center justify-between gap-2">
              <strong>Message #{s.id}</strong>
              <span className={"pill " + s.status}>{label(s.status)}</span>
            </div>
            {s.body && <div className="sms-copy">{s.body}</div>}
            <div className="send-meta">
              {s.sender && (
                <span>
                  <Radio size={16} />
                  {s.sender}
                </span>
              )}
              <span>
                <Users size={16} />
                {s.group_name && s.group_name + " · "}
                {s.recipients} {s.recipients === 1 ? "recipient" : "recipients"}
                {s.suppressed > 0 && " · " + s.suppressed + " suppressed"}
              </span>
              <span>
                <CalendarClock size={16} />
                {new Date(s.scheduled_at) > new Date(s.created_at)
                  ? new Date(s.scheduled_at).toLocaleString()
                  : "On approval"}
              </span>
            </div>
            <div className="send-actions">
              {can("reports") && (
                <button onClick={() => recipients(s.id)}>
                  View recipients
                </button>
              )}
              {manage &&
                (actions[s.status] || []).map((action) =>
                  ["approve", "resume"].includes(action) &&
                  !can("approve") ? null : (
                    <button
                      key={action}
                      className={action === "approve" ? "primary" : ""}
                      onClick={() =>
                        edit({
                          title: label(action) + " message #" + s.id,
                          path: "sends/" + s.id,
                          fixed: { action },
                          key: crypto.randomUUID(),
                        })
                      }
                    >
                      {label(action)}
                    </button>
                  ),
                )}
            </div>
          </article>
        ))}
      {!composing && data.last_page > 1 && paginate}
    </>
  );
}
