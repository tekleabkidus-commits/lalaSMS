#!/usr/bin/env bash
# Temporary: takes real screen pictures for the how-to video.
set -uo pipefail
cd "$(dirname "$0")/.."
export PATH="$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/emulator:$ANDROID_HOME/platform-tools:$PATH"
export ANDROID_AVD_HOME="$RUNNER_TEMP/avds"; mkdir -p "$ANDROID_AVD_HOME"
sudo chown "$USER" /dev/kvm
image="system-images;android-35;google_apis_playstore;x86_64"
sdkmanager --install emulator platform-tools "$image" >/dev/null
avdmanager create avd --force --name phone --package "$image" --device pixel_5 <<< no >/dev/null
emulator -avd phone -port 5554 -no-window -noaudio -no-snapshot -no-boot-anim -gpu swiftshader_indirect -memory 4096 -cores 4 > /tmp/emulator.log 2>&1 &
which cwebp >/dev/null || (sudo apt-get update && sudo apt-get install -y webp) >/dev/null 2>&1
helper() { php backend/tests/phone.php "$@"; }
dump() { adb shell uiautomator dump /sdcard/ui.xml >/dev/null 2>&1; adb shell cat /sdcard/ui.xml > /tmp/ui.xml; }
shot() { # picture and the places of all words on it
  adb exec-out screencap -p > /tmp/s.png; cwebp -quiet -q 82 /tmp/s.png -o /tmp/s.webp; echo "SHOT $1 $(base64 -w0 /tmp/s.webp)"
  dump; python3 - "$1" <<'PY'
import re,sys
x=open('/tmp/ui.xml',encoding='utf8',errors='replace').read()
for n in re.findall(r'<node [^>]*>',x):
    g=lambda k:(re.search(r' %s="([^"]*)"'%k,n) or [0,''])[1]
    t=g('text') or g('content-desc')
    if t: print('TEXT',sys.argv[1],g('bounds'),g('class').split('.')[-1],'on' if g('checked')=='true' else '',t[:110])
PY
}
tap() { # any of these words, on text or description; 0 when found
  dump; p=$(python3 - "$@" <<'PY'
import re,sys
x=open('/tmp/ui.xml',encoding='utf8',errors='replace').read()
for w in sys.argv[1:]:
    for n in re.findall(r'<node [^>]*>',x):
        g=lambda k:(re.search(r' %s="([^"]*)"'%k,n) or [0,''])[1]
        if w.lower() in (g('text').lower(),g('content-desc').lower()):
            a,b,c,d=map(int,re.findall(r'\d+',g('bounds'))); print((a+c)//2,(b+d)//2); sys.exit()
sys.exit(1)
PY
  ) || { echo "MISS $*"; return 1; }
  echo "TAP $* at $p"; adb shell input tap $p; sleep "${WAIT:-3}"
}
timeout 400 adb wait-for-device
until [[ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" == 1 ]]; do sleep 3; done
sleep 40
adb shell settings put system screen_off_timeout 1800000; adb shell settings put global hide_error_dialogs 1
adb shell cmd uimode night no; adb shell input keyevent KEYCODE_WAKEUP; adb shell wm dismiss-keyguard
# A clean status bar
adb shell settings put global sysui_demo_allowed 1
demo() { adb shell am broadcast -a com.android.systemui.demo -e command "$@" >/dev/null; }
demo enter; demo clock -e hhmm 1000; demo battery -e level 90 -e plugged false; demo notifications -e visible false; demo network -e wifi show -e level 4 -e fully true
(cd backend && php artisan migrate:fresh --force >/dev/null)
(cd backend && exec env PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:8100 -t public > /tmp/server.log 2>&1) &
read -r username password < <(helper seed)

echo "== Play Protect"
adb shell am start -n com.android.vending/com.google.android.finsky.protect.activity.PlayProtectActivity; sleep 8; shot pp-a
adb shell am start -a com.google.android.gms.settings.VERIFY_APPS_SETTINGS; sleep 8; shot pp-b
tap "Settings" "Play Protect settings" && shot pp-settings
adb shell input keyevent KEYCODE_HOME; sleep 2
adb shell am start -n com.android.vending/.AssetBrowserActivity; sleep 12; shot play-home

echo "== Download in Chrome"
adb shell input keyevent KEYCODE_HOME; sleep 2
adb shell am start -a android.intent.action.VIEW -d http://10.0.2.2:8100/app; sleep 12; shot chrome-first
WAIT=6 tap "Use without an account" "Accept & continue" "Continue without an account"; shot chrome-2
tap "No thanks" "Got it" "Not now" "No, thanks"; shot chrome-3
adb shell am start -a android.intent.action.VIEW -d http://10.0.2.2:8100/app; sleep 8; shot chrome-download
WAIT=6 tap "Download anyway" "Download" "Keep" "Continue"; shot chrome-after
WAIT=6 tap "Open" "Open file"; shot chrome-open
WAIT=5 tap "Settings"; shot unknown-settings
WAIT=3 tap "Allow from this source"; shot unknown-on
adb shell input keyevent KEYCODE_BACK; sleep 4; shot install
WAIT=8 tap "Install"; shot installing; sleep 12; shot install-after
tap "More details" && shot install-more
WAIT=12 tap "Install anyway" "Install without scanning"; shot installed
adb shell pm list packages | grep lalasms
adb install android/app/build/outputs/apk/trial/app-trial.apk >/dev/null 2>&1

echo "== App info"
if ! adb shell pm list packages | grep -q 'et.lalasms$'; then adb push backend/public/lalasms.apk /data/local/tmp/l.apk; adb shell pm install -i com.android.chrome --install-reason 4 -r /data/local/tmp/l.apk; fi
adb shell am start -W -n et.lalasms/et.lalasms.MainActivity; sleep 8; shot app-first
adb shell am start -a android.settings.APPLICATION_DETAILS_SETTINGS -d package:et.lalasms; sleep 5; shot info-a
tap "More options" && shot info-menu-a; adb shell input keyevent KEYCODE_BACK; sleep 1
adb shell cmd appops set et.lalasms ACCESS_RESTRICTED_SETTINGS deny; adb shell cmd appops get et.lalasms | head -20
adb shell am force-stop com.android.settings; adb shell am start -a android.settings.APPLICATION_DETAILS_SETTINGS -d package:et.lalasms; sleep 5; shot info-b
tap "More options" && shot info-menu
tap "Allow restricted settings" && shot info-allowed
adb shell am start -a android.settings.MANAGE_DEFAULT_APPS_SETTINGS; sleep 5; shot defaults

echo "== The app itself"
a=et.lalasms.trial
adb shell am start -W -n $a/et.lalasms.MainActivity; sleep 8; shot connect
tap "Use another server"
tap "Server address"; adb shell input keyevent KEYCODE_MOVE_END
for _ in $(seq 45); do echo "input keyevent 67"; done | adb shell
adb shell input text "http://10.0.2.2:8100"; adb shell input keyevent KEYCODE_BACK; sleep 1
tap "Username"; adb shell input text "$username"; adb shell input keyevent KEYCODE_BACK; sleep 1
tap "Password"; adb shell input text "$password"; adb shell input keyevent KEYCODE_BACK; sleep 1; shot typed
WAIT=8 tap "Connect"; shot step1
WAIT=5 tap "Continue"; shot role
tap "LalaSMS" "LalaSMS trial"; shot role-picked
WAIT=5 tap "Set as default"; shot step2
WAIT=5 tap "Continue"; shot perm1
for i in 2 3 4; do tap "Allow" && shot perm$i; done
WAIT=5 tap "Continue"; shot battery
WAIT=8 tap "Allow"; shot ready
adb emu kill
