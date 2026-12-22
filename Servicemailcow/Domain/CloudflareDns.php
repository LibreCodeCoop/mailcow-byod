<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

use Box\Mod\Servicemailcow\UserException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Acesso à zona DNS do cliente com um token dele. O token nunca é gravado nem registrado em log. */
final class CloudflareDns
{
    public const API = 'https://api.cloudflare.com/client/v4';
    private const MAX_PAGES = 20;

    public function __construct(
        private readonly HttpClientInterface $http,
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $baseUrl = self::API,
    ) {
        if (!preg_match('/^[A-Za-z0-9_-]{20,200}$/D', $token)) {
            throw new UserException('O token do Cloudflare parece incompleto. Copie-o de novo.');
        }
    }

    /** @return array{id: string, name: string} a zona do domínio ou, para um subdomínio, a do domínio acima dele */
    public function zone(string $domain): array
    {
        for ($name = $domain; str_contains($name, '.'); $name = substr($name, strpos($name, '.') + 1)) {
            $zone = $this->request('GET', '/zones?name=' . rawurlencode($name))['result'][0] ?? null;
            if (!is_array($zone) || ($zone['name'] ?? null) !== $name) {
                continue;
            }
            if (($zone['status'] ?? null) !== 'active') {
                throw new UserException("O domínio {$name} está na conta, mas o Cloudflare ainda não responde por ele. Conclua a ativação lá primeiro.");
            }

            return ['id' => (string) $zone['id'], 'name' => $name];
        }

        throw new UserException("Este token não dá acesso ao domínio {$domain}. Confira o domínio escolhido ao criar o token.");
    }

    /** @return list<array<string, mixed>> */
    public function records(string $zoneId): array
    {
        $records = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $data = $this->request('GET', '/zones/' . rawurlencode($zoneId) . '/dns_records?per_page=500&page=' . $page);
            array_push($records, ...array_values((array) ($data['result'] ?? [])));
            if ($page >= (int) ($data['result_info']['total_pages'] ?? 1)) {
                return $records;
            }
        }

        throw new UserException('O domínio tem registros demais para a configuração automática. Use a configuração manual.');
    }

    /**
     * O Cloudflare aplica o lote inteiro ou nada, nesta ordem: deletes, patches e posts.
     *
     * @param array{deletes: list<array>, patches: list<array>, posts: list<array>} $operations
     */
    public function apply(string $zoneId, array $operations): void
    {
        $operations = array_filter($operations);
        if ($operations !== []) {
            $this->request('POST', '/zones/' . rawurlencode($zoneId) . '/dns_records/batch', $operations);
        }
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $options = ['headers' => ['Authorization' => 'Bearer ' . $this->token, 'Accept' => 'application/json'], 'timeout' => 20, 'max_duration' => 40, 'max_redirects' => 0];
        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->http->request($method, $this->baseUrl . $path, $options);
            $status = $response->getStatusCode();
            $data = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface) {
            throw new UserException('Não foi possível falar com o Cloudflare. Tente de novo em instantes.');
        }

        $error = is_array($data) ? ($data['errors'][0] ?? []) : [];
        if ($status === 401 || $status === 403 || in_array((int) ($error['code'] ?? 0), [6003, 9109, 10000], true)) {
            throw new UserException('O Cloudflare recusou o token. Ele precisa das permissões Zona: Ler e DNS: Editar para este domínio.');
        }
        if ($status !== 200 || !is_array($data) || ($data['success'] ?? false) !== true) {
            $message = trim(str_replace(['<', '>'], '', (string) ($error['message'] ?? '')));

            throw new UserException('O Cloudflare não concluiu a operação' . ($message !== '' ? ': ' . mb_substr($message, 0, 200) : ' (HTTP ' . $status . ').'));
        }

        return $data;
    }
}
