#!/usr/bin/env bash
# Instala los hooks de scripts/git-hooks/ en este clon (opcional para cada persona).
#
#   scripts/instalar-hooks.sh
#
# El hook pre-push exige que el autor de los commits sea el correo de git
# configurado al momento de instalar.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

correo=$(git config user.email || true)
[[ -n $correo ]] || { echo "Error: configura git user.email antes de instalar." >&2; exit 1; }

destino=$(git rev-parse --git-path hooks)
mkdir -p "$destino"
for hook in commit-msg pre-push; do
    if [[ -f $destino/$hook ]] && ! cmp -s "scripts/git-hooks/$hook" "$destino/$hook"; then
        cp "$destino/$hook" "$destino/$hook.anterior"
    fi
    install -m 755 "scripts/git-hooks/$hook" "$destino/$hook"
done
git config hooks.autorEmail "$correo"

echo "Hooks instalados en $destino"
