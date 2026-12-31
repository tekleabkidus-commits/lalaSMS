#!/usr/bin/env bash
# Runs the real app on an Android emulator against a local LalaSMS server.
# e2e.sh sending: everything that can go wrong while sending. e2e.sh release: the app exactly as phones get it.
# The emulator's modem accepts SMS without sending anything to a real person.
set -euo pipefail
cd "$(dirname "$0")/.."
app=et.lalasms.dev
export PATH="$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/emulator:$ANDROID_HOME/platform-tools:$PATH"
export ANDROID_AVD_HOME="${RUNNER_TEMP:-/tmp}/avds"; mkdir -p "$ANDROID_AVD_HOME"
[[ -w /dev/kvm ]] || sudo chown "$USER" /dev/kvm
image="system-images;android-${API:-35};google_apis;x86_64"
sdkmanager --install emulator platform-tools "$image" >/dev/null
avdmanager create avd --force --name phone --package "$image" --device pixel_5 <<< no >/dev/null
emulator -avd phone -port 5554 -no-window -noaudio -no-snapshot -no-boot-anim -gpu swiftshader_indirect -memory 3072 > /tmp/emulator.log 2>&1 &
helper() { php backend/tests/phone.php "$@"; }
finish() {
  code=$?
  if ((code)); then
    helper show || true
    adb logcat -d -s LalaSMS:V AndroidRuntime:E | tail -60 || true
    shot failure
  fi
  adb emu kill >/dev/null 2>&1 || true
  exit $code
}
# Pictures travel through the log as text, because that is the simplest thing to read back.
shot() { adb exec-out screencap -p > /tmp/s.png && convert /tmp/s.png -resize 30% -colors 64 /tmp/s.png 2>/dev/null; echo "SHOT $1 $(base64 -w0 /tmp/s.png)" || true; }
which convert >/dev/null || (sudo apt-get update && sudo apt-get install -y imagemagick) >/dev/null 2>&1 || true
trap finish EXIT
timeout 400 adb wait-for-device
until [[ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" == 1 ]]; do sleep 3; done
sleep 15

(cd backend && php artisan migrate:fresh --force >/dev/null)
(cd backend && exec env PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:8100 -t public > /tmp/server.log 2>&1) &
read -r username password < <(helper seed)

adb shell settings put system screen_off_timeout 1800000
adb shell settings put global hide_error_dialogs 1 # A slow emulator complains about itself

wait_done() { # send, seconds
  for ((i = 0; i < $2; i += 3)); do
    state=$(helper counts "$1")
    [[ "$state" == *" done" ]] && { echo "Send $1 finished after ${i}s: $state"; return; }
    sleep 3
  done
  echo "Send $1 not finished after $2s: $state"; return 1
}

if [[ "${1:-sending}" == sending ]]; then
adb install -g android/app/build/outputs/apk/debug/app-debug.apk
adb install -g android/app/build/outputs/apk/androidTest/debug/app-debug-androidTest.apk
adb shell am start -W -n $app/et.lalasms.MainActivity >/dev/null; sleep 6; shot connect
adb shell am instrument -w -e server http://10.0.2.2:8100 -e username "$username" -e password "$password" $app.test/androidx.test.runner.AndroidJUnitRunner | tee /tmp/unit.txt
grep -q 'OK (3 tests)' /tmp/unit.txt
adb shell am start -W -n $app/et.lalasms.MainActivity >/dev/null; sleep 8; shot setup
helper show

echo "== 1. Not the default SMS app: must stay under Android's limit, with no failures"
id=$(helper send 35 100 'Hello from the test')
wait_done "$id" 200
[[ "$state" == '{"sent":35} done' ]]

echo "== 2. Default SMS app, long Amharic text in several parts"
adb shell cmd role add-role-holder android.app.role.SMS $app
adb shell dumpsys deviceidle whitelist +$app >/dev/null
sleep 6; shot ready
id=$(helper send 12 200 "$(printf 'ሰላም ለሁሉም %.0s' {1..12})")
wait_done "$id" 260
[[ "$state" == '{"sent":12} done' ]]

echo "== 3. Screen off and app swiped away: sending goes on"
id=$(helper send 40 300 'Background')
sleep 5; shot sending
adb shell input keyevent KEYCODE_HOME; adb shell input keyevent KEYCODE_POWER
wait_done "$id" 200
[[ "$state" == '{"sent":40} done' ]]
adb shell input keyevent KEYCODE_WAKEUP; adb shell wm dismiss-keyguard

echo "== 4. Internet lost in the middle, then back: everything still goes out"
id=$(helper send 40 400 'Interrupted')
sleep 15
adb shell svc wifi disable; adb shell svc data disable
sleep 90; before=$(helper counts "$id"); echo "While offline: $before"
[[ "$before" != *" done" ]]
adb shell svc wifi enable; adb shell svc data enable
wait_done "$id" 260
[[ "$state" == '{"sent":40} done' ]]

echo "== 5. App killed in the middle, then opened again: nothing sent twice"
id=$(helper send 40 500 'Killed')
sleep 12
adb shell am force-stop $app; sleep 5
adb shell am start -W -n $app/et.lalasms.MainActivity >/dev/null
wait_done "$id" 330
python3 - "$state" <<'PY'
import json, sys
c = json.loads(sys.argv[1].split(' ')[0])
assert sum(c.values()) == 40 and set(c) <= {'sent', 'unconfirmed'} and c.get('unconfirmed', 0) <= 5, c
PY

echo "== 6. STOP reply blocks the number and lands in the inbox"
adb emu sms send +251911000777 "Hello, is this open?"
helper send 1 100 again >/dev/null; sleep 12
adb emu sms send +251900000101 STOP
sleep 12; helper show | grep -F 'blocked: +251900000101'
adb shell am start -a android.intent.action.SENDTO -d smsto:+251911000777 $app >/dev/null; sleep 5; shot chat
adb shell input keyevent KEYCODE_BACK; sleep 3; shot back
size=$(adb shell wm size | grep -oE '[0-9]+x[0-9]+' | tail -1); w=${size%x*}; h=${size#*x}
adb shell input tap $((w * 3 / 4)) $((h * 94 / 100)); sleep 4; shot inbox
echo "== 7. Phone restarted: sending works again without opening the app"
adb reboot; sleep 10; adb wait-for-device
until [[ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" == 1 ]]; do sleep 3; done
id=$(helper send 10 600 'After restart')
wait_done "$id" 240
[[ "$state" == '{"sent":10} done' ]]
else
echo "== 8. The release build, signed in by typing on the screen."
app=et.lalasms.trial
adb install -g android/app/build/outputs/apk/trial/app-trial.apk
adb shell input keyevent KEYCODE_WAKEUP; adb shell wm dismiss-keyguard; sleep 2
adb shell am start -W -n $app/et.lalasms.MainActivity >/dev/null; sleep 6
tap() { # text on the screen
  adb shell uiautomator dump /sdcard/ui.xml >/dev/null; adb shell cat /sdcard/ui.xml > /tmp/ui.xml
  adb shell input tap $(python3 - "$1" <<'PY'
import re, sys
x = open('/tmp/ui.xml', encoding='utf8').read()
m = re.search(r'text="%s"[^>]*bounds="\[(\d+),(\d+)\]\[(\d+),(\d+)\]"' % re.escape(sys.argv[1]), x)
if not m: sys.exit('Not on screen: ' + sys.argv[1])
a, b, c, d = map(int, m.groups()); print((a + c) // 2, (b + d) // 2)
PY
  ); sleep 2
}
tap "Use another server"
tap "Server address"; adb shell input keyevent KEYCODE_MOVE_END
for _ in $(seq 45); do echo "input keyevent 67"; done | adb shell
adb shell input text "http://10.0.2.2:8100"; adb shell input keyevent KEYCODE_BACK; sleep 1
tap "Username"; adb shell input text "$username"; adb shell input keyevent KEYCODE_BACK; sleep 1
tap "Password"; adb shell input text "$password"; adb shell input keyevent KEYCODE_BACK; sleep 1
shot typed
tap "Connect"; sleep 8; shot release
adb shell cmd role add-role-holder android.app.role.SMS $app
sleep 10
id=$(helper send 25 700 'Release')
wait_done "$id" 200
[[ "$state" == '{"sent":25} done' ]]
sleep 4; shot done
echo "== 9. A newer app on the server: the phone offers the update"
printf '{"code":999}' > backend/public/lalasms.json
sleep 25; adb shell uiautomator dump /sdcard/ui.xml >/dev/null; adb shell cat /sdcard/ui.xml > /tmp/ui.xml; grep -q "Download update" /tmp/ui.xml
shot update
fi
adb logcat -d -s AndroidRuntime:E | grep -A12 "Process: et.lalasms" && { echo "The app crashed"; exit 1; }
echo "All phone checks passed"
