import { useEffect, useState } from "react";
import { Copy, Plus } from "lucide-react";
import { plural, request, type Phone, type Sim } from "./api";
import {
  Battery,
  Button,
  Dialog,
  Form,
  Loading,
  SimCard,
  toast,
  useLive,
} from "./ui";

function Connect({ close, phones }: { close: () => void; phones: Phone[] }) {
  const { data, error, load } = useLive<{
    username: string;
    password: string;
    server: string;
  }>("/console/phone-login");
  const [before] = useState(phones.map((p) => p.id));
  const [renew, askRenew] = useState(false);
  const added = phones.find((p) => !before.includes(p.id) && p.online);
  useEffect(() => {
    if (added) toast(`${added.name} is connected`);
  }, [added?.id]);
  const copy = (text: string) =>
    navigator.clipboard.writeText(text).then(() => toast("Copied"));
  return (
    <Dialog title="Connect a phone" close={close}>
      {!data ? (
        <Loading error={error} />
      ) : (
        <>
          <ol className="steps">
            <li>
              On the Android phone, open this address and install LalaSMS.{" "}
              <a href="/how-to-install.mp4" target="_blank">
                Watch how
              </a>
              <button
                className="code"
                onClick={() => copy(data.server + "/app")}
              >
                {data.server.replace(/^https?:\/\//, "")}/app <Copy size={16} />
              </button>
            </li>
            <li>
              Open the app and sign in with
              <button className="code" onClick={() => copy(data.username)}>
                <small>Username</small>
                {data.username} <Copy size={16} />
              </button>
              <button className="code" onClick={() => copy(data.password)}>
                <small>Password</small>
                {data.password} <Copy size={16} />
              </button>
            </li>
            <li>The phone appears here by itself</li>
          </ol>
          <p className={added ? "notice good" : "notice"} role="status">
            {added
              ? `${added.name} is connected with ${plural(added.sims.length, "SIM")}. You can connect the next phone now.`
              : "Waiting for the phone…"}
          </p>
          <p className="muted">
            Use the same username and password on all your phones.{" "}
            <button className="link" onClick={() => askRenew(!renew)}>
              Make a new password
            </button>
          </p>
          {renew && (
            <p className="notice">
              Connected phones keep working. New phones will need the new
              password.{" "}
              <Button
                onClick={async () => {
                  await request("/console/phone-login", {});
                  await load();
                  askRenew(false);
                }}
              >
                Make new password
              </Button>
            </p>
          )}
        </>
      )}
    </Dialog>
  );
}

function SimSettings({ sim, close }: { sim: Sim; close: () => void }) {
  return (
    <Dialog title={`${sim.operator}, SIM ${sim.slot}`} close={close}>
      <Form
        action="Save"
        submit={async (d) => {
          await request("/console/sims/" + sim.id, {
            phone: d.phone || null,
            max_rate: Number(d.max_rate),
          });
          close();
        }}
      >
        <label className="field">
          Phone number of this SIM
          <input
            name="phone"
            inputMode="tel"
            defaultValue={sim.phone || ""}
            placeholder="Optional"
          />
        </label>
        <label className="field">
          Fastest speed, SMS a minute
          <input
            name="max_rate"
            type="number"
            min={6}
            max={200}
            defaultValue={sim.max_rate}
          />
          <small className="muted">
            Now {sim.rate} a minute. The system speeds up to this limit while
            sending goes well and slows down when it does not.
          </small>
        </label>
      </Form>
      {sim.state === "resting" && (
        <Button
          className="wide"
          onClick={async () => {
            await request("/console/sims/" + sim.id, { retry: true });
            toast("Trying this SIM again");
            close();
          }}
        >
          Try again now
        </Button>
      )}
    </Dialog>
  );
}

export function Phones({ manage, part }: { manage: boolean; part?: boolean }) {
  const { data, error, load } = useLive<{ phones: Phone[] }>(
    "/console/phones",
    4,
  );
  const [connect, open] = useState(false);
  const [sim, setSim] = useState<Sim>();
  const [remove, askRemove] = useState<Phone>();
  const [rename, askRename] = useState<Phone>();
  const act = async (p: Phone, d: Record<string, unknown>) => {
    await request("/console/phones/" + p.id, d);
    await load();
  };
  const phones = data?.phones || [];
  return (
    <>
      <div className="row between top">
        {!part && <h1>Phones</h1>}
        {manage && (
          <Button kind="main" onClick={() => open(true)}>
            <Plus size={18} /> Connect a phone
          </Button>
        )}
      </div>
      {!data ? (
        <Loading error={error} />
      ) : (
        !phones.length && (
          <div className="empty">
            <p>
              No phones yet. Every SIM in a connected phone can send your
              messages.
            </p>
          </div>
        )
      )}
      {phones.map((p) => (
        <section className="phone" key={p.id}>
          <div className="row between">
            <h2>
              <i className={"lamp" + (p.online ? " on" : "")} aria-hidden />
              {p.name}
            </h2>
            <span className="row muted">
              {p.online ? "Online" : "Offline"} <Battery phone={p} />
            </span>
          </div>
          {p.online && p.default_app === false && (
            <p className="notice">
              Open LalaSMS on this phone and make it the default SMS app. Until
              then Android limits it to about 30 SMS a minute.
            </p>
          )}
          <div className="sims">
            {p.sims.map((s) => (
              <SimCard key={s.id} sim={s}>
                <span className="muted">
                  {plural(s.today, "SMS", "SMS")} today
                </span>
                {manage && (
                  <span className="row">
                    <button
                      className="link"
                      onClick={() =>
                        request("/console/sims/" + s.id, {
                          enabled: !s.enabled,
                        }).then(load)
                      }
                    >
                      {s.enabled ? "Turn off" : "Turn on"}
                    </button>
                    <button className="link" onClick={() => setSim(s)}>
                      Settings
                    </button>
                  </span>
                )}
              </SimCard>
            ))}
            {!p.sims.length && (
              <p className="muted">
                No SIM found. Check the SIM card and the app's permissions on
                the phone.
              </p>
            )}
          </div>
          {manage && (
            <div className="row">
              <Button
                kind="quiet"
                onClick={() =>
                  act(p, { action: p.paused ? "resume" : "pause" })
                }
              >
                {p.paused ? "Continue sending" : "Pause phone"}
              </Button>
              <Button kind="quiet" onClick={() => askRename(p)}>
                Rename
              </Button>
              <Button kind="quiet" onClick={() => askRemove(p)}>
                Disconnect
              </Button>
            </div>
          )}
        </section>
      ))}
      {connect && <Connect phones={phones} close={() => open(false)} />}
      {sim && (
        <SimSettings
          sim={sim}
          close={() => {
            setSim(undefined);
            load();
          }}
        />
      )}
      {rename && (
        <Dialog title="Rename phone" close={() => askRename(undefined)}>
          <Form
            action="Save"
            submit={async (d) => {
              await act(rename, { action: "rename", name: d.name });
              askRename(undefined);
            }}
          >
            <label className="field">
              Name
              <input
                name="name"
                defaultValue={rename.name}
                maxLength={60}
                required
                autoFocus
              />
            </label>
          </Form>
        </Dialog>
      )}
      {remove && (
        <Dialog
          title={`Disconnect ${remove.name}?`}
          close={() => askRemove(undefined)}
        >
          <p>
            It stops sending right away. Its reports stay, and you can connect
            it again later.
          </p>
          <Button
            kind="danger"
            className="wide"
            onClick={async () => {
              await act(remove, { action: "disconnect" });
              askRemove(undefined);
            }}
          >
            Disconnect
          </Button>
        </Dialog>
      )}
    </>
  );
}
