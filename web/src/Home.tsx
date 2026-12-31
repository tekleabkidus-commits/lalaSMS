import { number, plural, type Phone, type Send } from "./api";
import { Button, go, Loading, useLive } from "./ui";
import { SendRow } from "./Reports";
import { HowToLink } from "./Front";

export function Home({ can, manage }: { can: boolean; manage: boolean }) {
  const { data, error } = useLive<{
    today: { sent: number; failed: number; unconfirmed: number };
    waiting: number;
    minute: number;
    phones: Phone[];
    sends: Send[];
  }>("/console/home", 4);
  if (!data) return <Loading error={error} />;
  const sims = data.phones.flatMap((p) =>
    p.sims.map((s) => ({ ...s, device: p.name })),
  );
  const ready = sims.filter((s) => s.state === "ready");
  const trouble = sims.filter((s) =>
    ["offline", "problem", "resting"].includes(s.state),
  );
  if (!data.phones.length)
    return (
      <div className="empty first">
        <h1>Connect your first phone</h1>
        <p>
          LalaSMS sends through the SIM cards in your own Android phones.
          Install the app on a phone and sign in with your phone username and
          password.
        </p>
        {manage && (
          <Button kind="main" onClick={() => go("phones")}>
            Connect a phone
          </Button>
        )}
        <p>
          <HowToLink>Watch how to install the app</HowToLink>
        </p>
      </div>
    );
  return (
    <>
      <div className="pulse">
        <h1>
          {data.waiting
            ? data.minute
              ? `Sending ${number(data.minute)} a minute`
              : `${plural(data.waiting, "text")} waiting to go`
            : ready.length
              ? `${plural(ready.length, "SIM")} ready to send`
              : "No SIM is ready"}
        </h1>
        <p>
          {data.waiting > 0 &&
            data.minute > 0 &&
            `${number(data.waiting)} left. `}
          Today: {number(data.today.sent)} sent
          {data.today.failed > 0 && `, ${number(data.today.failed)} failed`}
          {data.today.unconfirmed > 0 &&
            `, ${number(data.today.unconfirmed)} unconfirmed`}
          .
        </p>
        {can && (
          <Button kind="main" onClick={() => go("send")}>
            Send SMS
          </Button>
        )}
      </div>
      {trouble.length > 0 && (
        <section>
          <h2>Needs attention</h2>
          <ul className="list">
            {trouble.map((s) => (
              <li key={s.id}>
                <span className={"dot " + s.network} />
                <span className="grow">
                  <b>{s.device}</b> {s.operator}
                  <small className={"state " + s.state}>{s.note}</small>
                </span>
                {manage && <a href="#/phones">See phone</a>}
              </li>
            ))}
          </ul>
        </section>
      )}
      {data.sends.length > 0 && (
        <section>
          <h2>Running now</h2>
          <div className="rows">
            {data.sends.map((s) => (
              <SendRow key={s.id} send={s} />
            ))}
          </div>
        </section>
      )}
    </>
  );
}
