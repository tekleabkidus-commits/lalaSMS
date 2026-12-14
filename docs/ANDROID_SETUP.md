# Android 0.3.0

**Staging now sends real SMS.** Use [the phone pilot guide](PILOT.md) before installing it. The instructions below describe the simulation builds.

Use JDK 21, Android SDK platform 35 and Build Tools 35.0.0. Set ANDROID_HOME. Minimum API 29. Gradle 8.11.1 uses a distribution checksum. Debug and staging use separate application IDs and debug signing. Enter the correct server at enrollment for each build. Only HTTPS is accepted. The release build is unsigned.

```sh
cd android
./gradlew :app:testDebugUnitTest :app:assembleDebug :app:assembleStaging :app:assembleRelease :app:assembleDebugAndroidTest
./gradlew :app:connectedDebugAndroidTest
adb install -r app/build/outputs/apk/debug/app-debug.apk
```

The last two commands require an authorized device or emulator. In the tenant portal, open **Devices → Enroll device** as a tenant owner or administrator, enter the phone name and immediately transfer the one-time code to the app. Enter the trusted HTTPS origin without a trailing path, enroll within 10 minutes, grant phone state permission and choose **Discover SIMs**, then **Sync now**. Verify the reported operator and slot manually. Approve policies separately. Both local and remote pauses start enabled. Revocation invalidates sync. Re-enroll after clearing local app storage only after preserving required journal evidence.

The release adds Android Keystore protection, battery and subscription inventory, subscription-specific segment preview, WorkManager, local SQLite history and server release notices. Debug and release omit SMS permissions and transport. Release notices display metadata and do not install packages. Physical reboot behavior, single/dual SIMs, delivery callbacks and carrier compatibility remain unverified.

## Signing ceremony

After review, bump versionCode and versionName and rebuild. Keep the release key outside this repo in the operator vault. Supply only the keystore path and alias as environment variables. Use the interactive password prompts.

```sh
cd android/app/build/outputs/apk/release
tools="$ANDROID_HOME/build-tools/35.0.0"
"$tools/zipalign" -f -p 4 app-release-unsigned.apk aligned.apk
"$tools/apksigner" sign --ks "$KEYSTORE_PATH" --ks-key-alias "$KEY_ALIAS" --out lala-release.apk aligned.apk
"$tools/apksigner" verify --verbose --print-certs lala-release.apk
"$tools/aapt" dump permissions lala-release.apk
sha256sum lala-release.apk > SHA256SUMS
```

Compare the certificate fingerprint to the approved identity. Keep the checksum, source commit, release notes and acceptance evidence together. Record only verified metadata in App releases. No production key or signed production APK is included.
