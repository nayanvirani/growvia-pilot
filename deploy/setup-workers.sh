#!/usr/bin/env bash
# Runs the background jobs, the AI agent and the scheduler as background services that start with the machine.
# Run once, as the user who owns the project, without sudo: bash deploy/setup-workers.sh
set -euo pipefail

[[ $EUID -ne 0 ]] || { echo "Run without sudo, as the user who owns the project."; exit 1; }

APP="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP="$(command -v php)"
UNITS="$HOME/.config/systemd/user"
NAMES=(growvia-pilot-queue growvia-pilot-agent growvia-pilot-scheduler)

mkdir -p "$UNITS"
for name in "${NAMES[@]}"; do
    sed -e "s|@APP@|$APP|" -e "s|@PHP@|$PHP|" "$APP/deploy/$name.service" > "$UNITS/$name.service"
done
systemctl --user daemon-reload
systemctl --user enable --quiet "${NAMES[@]}"
systemctl --user restart "${NAMES[@]}"

# Without lingering, services of a user stop when that user logs out.
if [[ "$(loginctl show-user "$USER" -p Linger --value 2>/dev/null)" != yes ]]; then
    loginctl enable-linger "$USER" || echo "Run this once so the services start at boot: sudo loginctl enable-linger $USER"
fi

sleep 3
for name in "${NAMES[@]}"; do
    systemctl --user is-active --quiet "$name" || { echo "$name did not start. See: journalctl --user -u $name"; exit 1; }
done
echo "Ready: background jobs are running and start with the machine."
