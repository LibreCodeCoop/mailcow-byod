<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

/**
 * Registros DNS que o cliente precisa publicar, com a situação atual de cada um.
 *
 * São os mesmos da tela "Registros DNS" do mailcow, que não existe na API: ela os
 * calcula a partir do MAILCOW_HOSTNAME (inc/ajax/dns_diagnostics.php). Só o DKIM
 * vem da API. Para SPF e DMARC o mailcow não sugere valor; os daqui são nossos.
 * Registros SRV de portas fora do padrão não são contemplados.
 */
final class DnsGuide
{
    public function __construct(private readonly Resolver $resolver, private readonly string $mailHost)
    {
    }

    /**
     * @param array<string, mixed> $dkim resposta de get/dkim
     *
     * @return list<array{type: string, host: string, value: string, ok: bool|null, note: string, priority?: int}>
     */
    public function records(string $domain, array $dkim): array
    {
        $rootTxt = $this->resolver->txt($domain);
        $spf = array_values(array_filter($rootTxt, static fn (string $t): bool => (bool) preg_match('/^v=spf1(\s|$)/i', $t)));
        $mx = $this->resolver->mx($domain);
        $dmarc = array_filter($this->resolver->txt('_dmarc.' . $domain), static fn (string $t): bool => stripos($t, 'v=DMARC1') === 0);

        $records = [
            ['type' => 'MX', 'host' => $domain, 'priority' => 10, 'value' => $this->mailHost, 'ok' => $mx === [$this->mailHost],
                'note' => count($mx) > 1 ? 'Há outros servidores MX: parte das mensagens pode ir para eles.' : ''],
            ['type' => 'TXT', 'host' => $domain] + $this->spf($spf),
        ];
        if (!empty($dkim['dkim_selector']) && !empty($dkim['pubkey'])) {
            $host = $dkim['dkim_selector'] . '._domainkey.' . $domain;
            $records[] = ['type' => 'TXT', 'host' => $host, 'value' => $this->dkimText($dkim),
                'ok' => $this->hasKey($this->resolver->txt($host), (string) $dkim['pubkey']), 'note' => ''];
        }
        $records[] = ['type' => 'TXT', 'host' => '_dmarc.' . $domain, 'value' => 'v=DMARC1; p=none', 'ok' => count($dmarc) === 1, 'note' => ''];
        foreach (['autodiscover', 'autoconfig'] as $name) {
            $host = $name . '.' . $domain;
            $records[] = ['type' => 'CNAME', 'host' => $host, 'value' => $this->mailHost,
                'ok' => $this->resolver->cname($host) === [$this->mailHost] ? true : null,
                'note' => 'Configuração automática dos aplicativos. No Cloudflare, use "Somente DNS".'];
        }
        $host = '_autodiscover._tcp.' . $domain;
        $records[] = ['type' => 'SRV', 'host' => $host, 'priority' => 0, 'value' => $this->mailHost,
            'ok' => in_array($this->mailHost . ' 443', $this->resolver->srv($host), true) ? true : null,
            'note' => 'Configuração automática do Outlook. Peso 0, porta 443.'];

        return $records;
    }

    /**
     * Só pode haver um SPF: se já existe, sugere o mesmo registro com "mx" incluído.
     *
     * @param list<string> $found
     *
     * @return array{value: string, ok: bool, note: string}
     */
    private function spf(array $found): array
    {
        if ($found === []) {
            return ['value' => 'v=spf1 mx ~all', 'ok' => false, 'note' => ''];
        }
        if (count($found) > 1) {
            return ['value' => 'v=spf1 mx ~all', 'ok' => false,
                'note' => 'Há ' . count($found) . ' registros SPF e só pode existir um. Junte os serviços que você usa em um único registro que contenha "mx" e apague os outros.'];
        }
        if ($this->spfAllows($found[0])) {
            return ['value' => $found[0], 'ok' => true, 'note' => ''];
        }

        return ['value' => (string) preg_replace('/^v=spf1/i', 'v=spf1 mx', $found[0]), 'ok' => false,
            'note' => 'Você já tem um SPF. Edite o registro existente para este valor em vez de criar outro.'];
    }

    /** @param array<string, mixed> $dkim */
    private function dkimText(array $dkim): string
    {
        // Com SPLIT_DKIM_255 o mailcow devolve "parte 1" "parte 2".
        $text = trim(str_replace('" "', '', (string) ($dkim['dkim_txt'] ?? '')), '"');

        return $text !== '' ? $text : 'v=DKIM1;k=rsa;t=s;s=email;p=' . $dkim['pubkey'];
    }

    private function spfAllows(string $spf): bool
    {
        $terms = preg_split('/\s+/', strtolower($spf)) ?: [];

        return array_intersect($terms, ['mx', '+mx', 'a:' . $this->mailHost, '+a:' . $this->mailHost]) !== [];
    }

    /** @param list<string> $records */
    private function hasKey(array $records, string $key): bool
    {
        foreach ($records as $record) {
            if (preg_match('/(?:^|;)\s*p=([^;]*)/', $record, $m) && preg_replace('/\s+/', '', $m[1]) === $key) {
                return true;
            }
        }

        return false;
    }
}
