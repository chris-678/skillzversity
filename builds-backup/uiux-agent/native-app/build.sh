#!/usr/bin/env bash
# Vera build, proven SDK-tools route (Gradle daemon handshake hangs in
# this VM, same as Aegis and Amara): aapt2, kotlinc embeddable, d8,
# zipalign, apksigner. Toolchain is reused from the Amara native app.
# Signing password is read from Vera_KS_PASS, never stored in this repo.
set -euo pipefail
cd "$(dirname "$0")"
: "${Vera_KS_PASS:?Set Vera_KS_PASS to the vera-debug.keystore password}"
VERSION="${1:-1.0.0}"
TC="$HOME/workspace/sales-agent/native-app/toolchain"
JAVA="$TC/jdk/bin/java"
export PATH="$TC/jdk/bin:$PATH"
BT="$TC/android-sdk/build-tools/34.0.0"
ANDROID_JAR="$TC/android-sdk/platforms/android-34/android.jar"
KOTLIN_JAR="$TC/gradle-8.7/lib/kotlin-compiler-embeddable-1.9.22.jar"
KOTLIN_STDLIB="$TC/gradle-8.7/lib/kotlin-stdlib-1.9.22.jar"
APP="VeraApp/app/src/main"
OUT="build"
rm -rf "$OUT" && mkdir -p "$OUT/gen" "$OUT/classes"

# 1. Resources + manifest (generates R.java)
"$BT/aapt2" compile --dir "$APP/res" -o "$OUT/res.zip"
"$BT/aapt2" link -o "$OUT/unsigned.apk" -I "$ANDROID_JAR" \
  --manifest "$APP/AndroidManifest.xml" --java "$OUT/gen" "$OUT/res.zip"

# 2. Kotlin compile against android.jar
"$JAVA" -cp "$KOTLIN_JAR:$KOTLIN_STDLIB:$TC/gradle-8.7/lib/trove4j-1.0.20200330.jar:$TC/gradle-8.7/lib/annotations-24.0.1.jar" \
  org.jetbrains.kotlin.cli.jvm.K2JVMCompiler \
  -classpath "$ANDROID_JAR:$KOTLIN_STDLIB" -d "$OUT/classes" \
  "$APP/java/com/skillzversity/vera/MainActivity.kt" \
  "$OUT/gen/com/skillzversity/vera/R.java"

# 3. Dex (app classes + Kotlin stdlib)
"$BT/d8" --lib "$ANDROID_JAR" --min-api 26 --output "$OUT" \
  $(find "$OUT/classes" -name '*.class') "$KOTLIN_STDLIB"

# 4. Add dex, align, sign with the dedicated Vera keystore
cd "$OUT" && zip -q unsigned.apk classes.dex && cd ..
"$BT/zipalign" -f -p 4 "$OUT/unsigned.apk" "$OUT/aligned.apk"
"$BT/apksigner" sign --ks vera-debug.keystore \
  --ks-pass "pass:$Vera_KS_PASS" --key-pass "pass:$Vera_KS_PASS" \
  --ks-key-alias androiddebugkey \
  --out "Vera-v$VERSION.apk" "$OUT/aligned.apk"
"$BT/apksigner" verify --verbose "Vera-v$VERSION.apk"
"$BT/aapt" dump badging "Vera-v$VERSION.apk" | head -5
ls -l "Vera-v$VERSION.apk"
sha256sum "Vera-v$VERSION.apk"
