#!/bin/sh
# Sobe o ambiente descartável, testa e remove tudo no fim.
set -eu
cd "$(dirname "$0")"
trap 'status=$?; [ "$status" -eq 0 ] || docker compose logs --tail 60 app; docker compose down -v >/dev/null 2>&1' EXIT
docker compose down -v >/dev/null 2>&1 || true
docker compose up -d --quiet-pull --wait db
docker compose up -d --quiet-pull
php run.php
chrome=$(command -v google-chrome || command -v google-chrome-stable || command -v chromium || true)
if [ -n "$chrome" ]; then node browser.mjs "$chrome"; else echo "AVISO: Chrome não encontrado, teste de navegador pulado"; fi
# O token do Cloudflare não pode sobrar no banco, nos arquivos nem nos logs do FOSSBilling.
leaks=$( { docker compose exec -T db mariadb-dump -ufb -pfb fb; docker compose exec -T app grep -rahoF token-de-teste-do-cloudflare /var/www/html/data /tmp || true; docker compose logs app; } | grep -c token-de-teste-do-cloudflare || true)
if [ "$leaks" -eq 0 ]; then echo "  ok  token não foi gravado"; else echo "FALHA token gravado ($leaks)"; exit 1; fi
