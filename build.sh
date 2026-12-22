#!/bin/sh
# Gera dist/Servicemailcow-<versão>.zip a partir do último commit, com o manifest.json na raiz.
set -eu
cd "$(dirname "$0")"
if [ -n "$(git status --porcelain -- Servicemailcow LICENSE)" ]; then
    echo "Há mudanças sem commit no módulo ou na licença. Faça o commit antes de gerar o ZIP." >&2
    exit 1
fi
version=$(sed -n 's/^ *"version": *"\([^"]*\)".*/\1/p' Servicemailcow/manifest.json)
[ -n "$version" ] || { echo "Versão não encontrada no manifest.json" >&2; exit 1; }
mkdir -p dist
git archive --format=zip --add-file=LICENSE -o "dist/Servicemailcow-$version.zip" HEAD:Servicemailcow
echo "dist/Servicemailcow-$version.zip"
