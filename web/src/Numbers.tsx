import { useState } from "react";
import { ArrowLeft, Download, Plus, Trash2 } from "lucide-react";
import {
  address,
  local,
  number,
  page as place,
  plural,
  request,
  when,
  type Check,
  type Group,
} from "./api";
import {
  Button,
  complain,
  Dialog,
  go,
  Loading,
  Pager,
  toast,
  useLive,
} from "./ui";
import { NumberInput, numbers } from "./Send";

function AddNumbers({
  title,
  named,
  action,
  save,
  close,
}: {
  title: string;
  named?: boolean;
  action: string;
  save: (f: FormData) => Promise<{ added: number }>;
  close: () => void;
}) {
  const [name, setName] = useState("");
  const [text, setText] = useState("");
  const [file, setFile] = useState<File>();
  const [check, setCheck] = useState<Check>();
  return (
    <Dialog title={title} close={close}>
      {named && (
        <label className="field">
          Group name
          <input
            autoFocus
            value={name}
            maxLength={80}
            placeholder="VIP players"
            onChange={(e) => setName(e.target.value)}
          />
        </label>
      )}
      <NumberInput
        text={text}
        file={file}
        change={(t, f) => {
          setText(t);
          setFile(f);
        }}
        result={setCheck}
      />
      <Button
        kind="main"
        className="wide"
        disabled={!check?.valid || (named && !name.trim())}
        onClick={async () => {
          const r = await save(numbers(text, file, named ? { name } : {}));
          toast(`${plural(r.added, "number")} added`);
          close();
        }}
      >
        {action}
        {check?.valid ? ` ${plural(check.valid, "number")}` : ""}
      </Button>
    </Dialog>
  );
}

export function Numbers({ can, part }: { can: boolean; part?: boolean }) {
  const { data, error, load } = useLive<{ groups: Group[]; blocked: number }>(
    "/console/groups",
  );
  const [add, open] = useState(false);
  return (
    <>
      <div className="row between top">
        {part ? <h2>Contact groups</h2> : <h1>Numbers</h1>}
        <Button kind="main" onClick={() => open(true)}>
          <Plus size={18} /> New group
        </Button>
      </div>
      {!data ? (
        <Loading error={error} />
      ) : (
        <>
          {!data.groups.length && (
            <div className="empty">
              <p>
                Make a group once, then send to it with one tap. Paste numbers
                or upload an Excel file. Names are not needed.
              </p>
            </div>
          )}
          <ul className="list big">
            {data.groups.map((g) => (
              <li key={g.id}>
                <a className="grow" href={place("numbers/" + g.id)}>
                  <b>{g.name}</b>
                  <small className="muted">{plural(g.numbers, "number")}</small>
                </a>
                {can ? (
                  <Button onClick={() => go("send?group=" + g.id)}>
                    Send SMS
                  </Button>
                ) : (
                  <a
                    className="btn"
                    href={address(`/console/groups/${g.id}/export`)}
                  >
                    <Download size={17} /> Download
                  </a>
                )}
              </li>
            ))}
            <li>
              <a className="grow" href={place("numbers/blocked")}>
                <b>Blocked numbers</b>
                <small className="muted">
                  {data.blocked
                    ? `${number(data.blocked)} never get an SMS`
                    : "People who reply STOP are added here"}
                </small>
              </a>
            </li>
          </ul>
        </>
      )}
      {add && (
        <AddNumbers
          title="New group"
          named
          action="Save"
          close={() => {
            open(false);
            load();
          }}
          save={(f) => request("/console/groups", f)}
        />
      )}
    </>
  );
}

export function GroupPage({ id }: { id: number | "blocked" }) {
  const blocked = id === "blocked";
  const base = blocked ? "/console/blocked" : "/console/groups/" + id;
  const [page, move] = useState(1);
  const [find, search] = useState("");
  const [add, open] = useState(false);
  const [remove, askRemove] = useState(false);
  const { data, error, load } = useLive<{
    name?: string;
    data: {
      id?: number;
      phone: string;
      reason?: string;
      created_at?: string;
    }[];
    total: number;
    last_page: number;
  }>(`${base}?page=${page}&find=${encodeURIComponent(find)}`);
  return (
    <>
      <a className="back" href={place("numbers")}>
        <ArrowLeft size={17} /> Numbers
      </a>
      <div className="row between top">
        <h1>{blocked ? "Blocked numbers" : data?.name || "…"}</h1>
        <div className="row">
          {!blocked && (
            <Button kind="danger" onClick={() => askRemove(true)}>
              Delete group
            </Button>
          )}
          {!blocked && (
            <a className="btn" href={address(base + "/export")}>
              <Download size={17} /> Download
            </a>
          )}
          <Button kind="main" onClick={() => open(true)}>
            <Plus size={18} /> Add numbers
          </Button>
        </div>
      </div>
      <input
        type="search"
        className="find"
        placeholder="Find a number"
        aria-label="Find a number"
        value={find}
        onChange={(e) => {
          search(e.target.value);
          move(1);
        }}
      />
      {!data ? (
        <Loading error={error} />
      ) : (
        <ul className="list">
          {data.data.map((n) => (
            <li key={n.phone}>
              <b className="num">{local(n.phone)}</b>
              <span className="grow muted">
                {n.reason && `${n.reason}, ${when(n.created_at!)}`}
              </span>
              <button
                className="icon"
                aria-label={(blocked ? "Unblock " : "Remove ") + local(n.phone)}
                onClick={() =>
                  request(
                    blocked ? `/console/blocked/${n.id}` : base,
                    blocked ? {} : { action: "remove", phone: n.phone },
                  ).then(load, complain)
                }
              >
                <Trash2 size={17} />
              </button>
            </li>
          ))}
          {!data.data.length && <li className="muted">No numbers found.</li>}
        </ul>
      )}
      {data && <Pager page={page} last={data.last_page} move={move} />}
      {add && (
        <AddNumbers
          title={blocked ? "Block numbers" : "Add numbers"}
          action={blocked ? "Block" : "Add"}
          close={() => {
            open(false);
            load();
          }}
          save={(f) => {
            if (!blocked) f.set("action", "add");
            return request(base, f);
          }}
        />
      )}
      {remove && (
        <Dialog title="Delete this group?" close={() => askRemove(false)}>
          <p>The numbers in it are removed. Past reports stay.</p>
          <Button
            kind="danger"
            className="wide"
            onClick={async () => {
              await request(base, { action: "delete" });
              go("numbers");
            }}
          >
            Delete group
          </Button>
        </Dialog>
      )}
    </>
  );
}
