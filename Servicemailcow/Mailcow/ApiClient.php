<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Mailcow;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class ApiClient
{
    /** Após um 401 paramos de chamar: o fail2ban do mailcow baniria o IP do FOSSBilling. */
    private const AUTH_COOLDOWN = 900;

    /**
     * Permissões do administrador de domínio. O padrão do mailcow inclui
     * "ratelimit", que deixaria o cliente alterar o próprio limite de envio.
     * "alias_domains" permitiria incluir domínios sem verificação de posse.
     */
    public const DOMAIN_ADMIN_ACL = [
        'syncjobs', 'quarantine', 'login_as', 'sogo_access', 'app_passwds', 'bcc_maps',
        'filters', 'spam_policy', 'protocol_access', 'smtp_ip_access', 'alias_external_goto',
    ];

    private readonly string $baseUrl;

    public function __construct(
        private readonly HttpClientInterface $http,
        string $baseUrl,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function version(): string
    {
        $data = $this->get('status/version');

        return (string) ($data['version'] ?? throw new MailcowException('Resposta sem versão do mailcow.'));
    }

    /** @return array<string, mixed>|null */
    public function domain(string $domain): ?array
    {
        $data = $this->get('domain/' . rawurlencode($domain));

        return $data === [] ? null : $data;
    }

    /** @param array<string, mixed> $attributes */
    public function addDomain(string $domain, array $attributes): void
    {
        $this->post('add/domain', ['domain' => $domain] + $attributes);
    }

    /** @param array<string, mixed> $attributes */
    public function editDomain(string $domain, array $attributes): void
    {
        // O mailcow lê "tags" sem verificar se existe e só acrescenta as enviadas.
        $this->post('edit/domain', ['items' => [$domain], 'attr' => $attributes + ['tags' => []]]);
    }

    public function deleteDomain(string $domain): void
    {
        $this->post('delete/domain', [$domain]);
    }

    public function limitDomain(string $domain, int $value, string $frame): void
    {
        $this->post('edit/rl-domain', ['items' => [$domain], 'attr' => ['rl_value' => $value, 'rl_frame' => $frame]]);
    }

    /** @return array<string, mixed> */
    public function dkim(string $domain): array
    {
        return $this->get('dkim/' . rawurlencode($domain));
    }

    /** @return array<string, mixed>|null */
    public function domainAdmin(string $username): ?array
    {
        $data = $this->get('domain-admin/' . rawurlencode($username));

        return $data === [] ? null : $data;
    }

    /** @param list<string> $domains */
    public function addDomainAdmin(string $username, #[\SensitiveParameter] string $password, array $domains): void
    {
        // Criado inativo: só é liberado depois que a ACL restrita for aplicada.
        $this->post('add/domain-admin', [
            'username' => $username, 'password' => $password, 'password2' => $password,
            'domains' => $domains, 'active' => '0',
        ]);
    }

    public function restrictDomainAdmin(string $username): void
    {
        $this->post('edit/da-acl', ['items' => [$username], 'attr' => ['da_acl' => self::DOMAIN_ADMIN_ACL]]);
    }

    /** @param list<string> $domains */
    public function editDomainAdmin(string $username, array $domains, bool $active, #[\SensitiveParameter] ?string $password = null): void
    {
        $this->post('edit/domain-admin', ['items' => [$username], 'attr' => [
            'username_new' => $username, 'domains' => $domains, 'active' => $active ? '1' : '0',
            'password' => $password ?? '', 'password2' => $password ?? '',
        ]]);
    }

    /** Código de uso único, válido por 30 segundos, que abre o painel sem senha. Exige administrador ativo. */
    public function loginToken(string $username): string
    {
        $data = $this->request('POST', 'add/sso/domain-admin', ['username' => $username]);
        $token = $data['token'] ?? null;
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9-]{16,128}$/D', $token)) {
            throw new RejectedException('O mailcow não emitiu o acesso ao painel: ' . $this->message(is_array($data[0] ?? null) ? $data[0] : $data));
        }

        return $token;
    }

    public function deleteDomainAdmin(string $username): void
    {
        $this->post('delete/domain-admin', [$username]);
    }

    /** @return array<string, mixed> */
    private function get(string $path): array
    {
        $data = $this->request('GET', 'get/' . $path);
        if (($data['type'] ?? null) === 'error') {
            throw new MailcowException('mailcow: ' . $this->message($data));
        }

        return $data;
    }

    /** @param array<mixed> $body */
    private function post(string $path, array $body): void
    {
        $data = $this->request('POST', $path, $body);
        $results = isset($data['type']) ? [$data] : $data;
        $succeeded = false;
        foreach ($results as $result) {
            $type = is_array($result) ? ($result['type'] ?? null) : null;
            if ($type === 'danger' || $type === 'error') {
                throw new RejectedException('mailcow: ' . $this->message($result));
            }
            $succeeded = $succeeded || $type === 'success';
        }
        if (!$succeeded) {
            throw new MailcowException('O mailcow não confirmou a operação ' . $path . '.');
        }
    }

    /**
     * @param array<mixed>|null $body
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $blocked = $this->cache?->getItem('servicemailcow_auth_' . hash('sha256', $this->baseUrl . $this->apiKey));
        if ($blocked?->isHit()) {
            throw new MailcowException('A chave da API foi recusada há pouco. Novas tentativas ficam suspensas por 15 minutos para evitar banimento do IP.');
        }

        $options = ['headers' => ['X-API-Key' => $this->apiKey, 'Accept' => 'application/json'], 'timeout' => 30, 'max_duration' => 60, 'max_redirects' => 0];
        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->http->request($method, $this->baseUrl . '/api/v1/' . $path, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new MailcowException('Falha de comunicação com o mailcow: ' . $e->getMessage(), 0, $e);
        }

        if ($status === 401) {
            if ($blocked !== null) {
                $this->cache->save($blocked->set(true)->expiresAfter(self::AUTH_COOLDOWN));
            }

            throw new MailcowException('O mailcow recusou a chave da API ou o IP de origem (HTTP 401).');
        }
        if ($status === 403) {
            throw new RejectedException('A chave da API do mailcow não tem permissão de escrita (HTTP 403).');
        }
        if ($status !== 200) {
            throw new MailcowException('Resposta inesperada do mailcow (HTTP ' . $status . ').');
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new MailcowException('O mailcow não devolveu JSON válido.');
        }

        return $data;
    }

    /** @param array<string, mixed> $result */
    private function message(array $result): string
    {
        $message = $result['msg'] ?? 'erro sem descrição';

        return is_array($message) ? implode(' ', array_map(static fn ($m): string => is_scalar($m) ? (string) $m : '?', $message)) : (string) $message;
    }
}
