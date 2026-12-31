import { useState, type ReactNode } from "react";
import { Download, Play } from "lucide-react";
import { request } from "./api";
import { Dialog, Form } from "./ui";

const VIDEO = "/how-to-install.mp4";

function Video({ close }: { close: () => void }) {
  return (
    <Dialog title="How to install the app" close={close}>
      <video
        className="howto"
        src={VIDEO}
        poster="/how-to-install.jpg"
        controls
        autoPlay
        playsInline
      />
      <a
        className="btn wide"
        href={VIDEO}
        download="LalaSMS how to install.mp4"
      >
        <Download size={17} /> Download video
      </a>
    </Dialog>
  );
}

/** Opens the how-to video on top of the page. */
export function HowToLink({ children }: { children: ReactNode }) {
  const [open, set] = useState(false);
  return (
    <>
      <button type="button" className="link" onClick={() => set(true)}>
        {children}
      </button>
      {open && <Video close={() => set(false)} />}
    </>
  );
}

const Brand = () => (
  <a className="brand" href="#/">
    <img src="/lala.svg" alt="" width={36} height={36} />
    LalaSMS
  </a>
);

const app = (
  <a className="btn" href="/app">
    <Download size={17} /> Download app
  </a>
);

/** What a visitor sees before signing in: the first page, sign in, or register. */
export function Front({ hash, done }: { hash: string; done: () => void }) {
  const page = hash.replace(/^#\/?/, "").split("?")[0];
  const token = new URLSearchParams(location.search).get("token");
  if (page || token)
    return (
      <Enter
        key={page}
        register={page === "register"}
        token={token}
        done={done}
      />
    );
  return <Welcome />;
}

function Welcome() {
  const [watch, open] = useState(false);
  return (
    <div className="front">
      <header>
        <Brand />
        {app}
      </header>
      <main>
        <h1>Send SMS to everyone, through your own phones</h1>
        <p>
          Connect as many Android phones and SIM cards as you have. Write one
          message, and they all send it together.
        </p>
        <div className="pair">
          <a className="btn main" href="#/login">
            Sign in
          </a>
          <a className="btn" href="#/register">
            Register
          </a>
        </div>
      </main>
      <footer>
        <div>
          <h2>How to install the app</h2>
          <p>
            Every tap from download to ready, with what to do when Play Protect
            or Android stops you. 2 minutes, in English and Amharic.
          </p>
          <div className="row">
            <button className="btn lime" onClick={() => open(true)}>
              <Play size={17} /> Watch
            </button>
            <a
              className="btn"
              href={VIDEO}
              download="LalaSMS how to install.mp4"
            >
              <Download size={17} /> Download video
            </a>
          </div>
        </div>
        <button
          className="poster"
          aria-label="Watch the how-to video"
          onClick={() => open(true)}
        >
          <img src="/how-to-install.jpg" alt="" width={360} height={640} />
          <span>
            <Play size={26} aria-hidden />
          </span>
        </button>
      </footer>
      {watch && <Video close={() => open(false)} />}
    </div>
  );
}

function Enter({
  register,
  token,
  done,
}: {
  register: boolean;
  token: string | null;
  done: () => void;
}) {
  const [mode, set] = useState<"in" | "forgot" | "sent">("in");
  return (
    <main className="login">
      <Brand />
      {token ? (
        <NewPassword token={token} />
      ) : register ? (
        <Register done={done} />
      ) : mode === "sent" ? (
        <p>If this email has an account, a reset link is on its way.</p>
      ) : mode === "forgot" ? (
        <Form
          key="forgot"
          action="Send reset link"
          submit={async (d) => {
            await request("/forgot", d);
            set("sent");
          }}
        >
          <label className="field">
            Email
            <input name="email" type="email" required autoComplete="username" />
          </label>
        </Form>
      ) : (
        <>
          <h1>Sign in</h1>
          <SignIn done={done} />
          <button className="link" onClick={() => set("forgot")}>
            Forgot password?
          </button>
        </>
      )}
      <footer>
        {register || token || mode !== "in" ? (
          <a href="#/login" onClick={() => set("in")}>
            Sign in
          </a>
        ) : (
          <a href="#/register">Register</a>
        )}
        <HowToLink>How-to video</HowToLink>
        <a href="/app">Download app</a>
      </footer>
    </main>
  );
}

function SignIn({ done }: { done: () => void }) {
  return (
    <Form
      action="Sign in"
      submit={async (d) => {
        try {
          await request("/login", d);
        } catch (e) {
          throw /unauth|401/i.test((e as Error).message)
            ? Error("Wrong email, password or code.")
            : e;
        }
        done();
      }}
    >
      <label className="field">
        Email
        <input name="email" type="email" required autoComplete="username" />
      </label>
      <label className="field">
        Password
        <input
          name="password"
          type="password"
          required
          autoComplete="current-password"
        />
      </label>
      <details>
        <summary>I use two-step sign-in</summary>
        <label className="field">
          6-digit code
          <input name="otp" inputMode="numeric" autoComplete="one-time-code" />
        </label>
      </details>
    </Form>
  );
}

function Register({ done }: { done: () => void }) {
  return (
    <>
      <h1>Register your company</h1>
      <Form
        action="Create account"
        submit={async (d) => {
          await request("/register", d);
          done();
        }}
      >
        <label className="field">
          Company name
          <input
            name="name"
            required
            maxLength={100}
            autoComplete="organization"
          />
        </label>
        <label className="field">
          Email
          <input name="email" type="email" required autoComplete="username" />
        </label>
        <label className="field">
          Your new password
          <input
            name="password"
            type="password"
            minLength={10}
            required
            autoComplete="new-password"
          />
          <small className="muted">
            At least 10 characters. You sign in with it.
          </small>
        </label>
        <label className="field">
          Registration password
          <input
            name="code"
            required
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
          />
          <small className="muted">The one LalaSMS gave you.</small>
        </label>
        <p className="muted">
          The LalaSMS owner can see your messages, numbers and reports, and can
          open your account to help you.
        </p>
      </Form>
    </>
  );
}

function NewPassword({ token }: { token: string }) {
  return (
    <Form
      action="Set new password"
      submit={async (d) => {
        await request("/reset", {
          ...d,
          token,
          email: new URLSearchParams(location.search).get("email"),
          password_confirmation: d.password,
        });
        location.href = "/";
      }}
    >
      <label className="field">
        New password
        <input
          name="password"
          type="password"
          minLength={10}
          required
          autoComplete="new-password"
        />
        <small className="muted">At least 10 characters</small>
      </label>
    </Form>
  );
}
