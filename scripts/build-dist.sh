#!/usr/bin/env bash
# Baut ein sauberes WARP Engine Standalone Distributionspaket.
# SICHERHEITS-GATE: Bricht hart ab, falls private Masterserver-Dateien (control/, *.pem, *.key, *.sqlite) enthalten wären.

set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/dist/warp-standalone"

rm -rf "$DIST"
mkdir -p "$DIST/bin" "$DIST/bridge" "$DIST/sdk/js" "$DIST/examples" "$DIST/docs"

cargo build --manifest-path "$ROOT/Cargo.toml" --bin warp --release --offline

cp "$ROOT/target/release/warp" "$DIST/bin/warp"
cp "$ROOT/bridge/warp_bridge.php" "$DIST/bridge/"
cp "$ROOT/bridge/install.php" "$DIST/bridge/"
cp "$ROOT/sdk/js/engine.js" "$DIST/sdk/js/"
cp -R "$ROOT/examples/tasks-app" "$DIST/examples/"
cp "$ROOT/README.md" "$DIST/"

# Sicherheits-Gate: Niemals private Schlüssel, Datenbanken oder control/ ausliefern!
LEAKS=$(find "$DIST" \( -name "*.pem" -o -name "*.key" -o -name "*.sqlite" -o -name "*.db" -o -name ".env*" -o -path "*/control/*" \) | wc -l | tr -d ' ')
if [ "$LEAKS" -ne 0 ]; then
  echo "ABBRUCH: Sensible/private Dateien im Distributionspaket erkannt!" >&2
  rm -rf "$DIST"
  exit 1
fi

echo "WARP Engine Standalone Paket erfolgreich erstellt: $DIST"
