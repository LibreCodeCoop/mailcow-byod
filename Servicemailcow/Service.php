<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow;

use Box\Mod\Product\Entity\Product;
use Box\Mod\Servicemailcow\Domain\CloudflareDns;
use Box\Mod\Servicemailcow\Domain\DbalStore;
use Box\Mod\Servicemailcow\Domain\DnsGuide;
use Box\Mod\Servicemailcow\Domain\DnsPlan;
use Box\Mod\Servicemailcow\Domain\DomainName;
use Box\Mod\Servicemailcow\Domain\SystemResolver;
use Box\Mod\Servicemailcow\Domain\ZoneResolver;
use Box\Mod\Servicemailcow\Mailcow\ApiClient;
use Box\Mod\Servicemailcow\Mailcow\MailcowException;
use FOSSBilling\InformationException;
use FOSSBilling\InjectionAwareInterface;

/**
 * Para tipos de serviço de terceiros o FOSSBilling chama create/activate/suspend...
 * com ($order, $service), e não os métodos action_* dos módulos nativos.
 */
class Service implements InjectionAwareInterface
{
    private const TABLE = 'service_mailcow';

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'manage' => ['type' => 'bool', 'display_name' => 'Gerenciar serviços mailcow', 'description' => 'Permite reaplicar limites e gerenciar domínios dos clientes.'],
            'manage_settings' => [],
        ];
    }

    public function install(): bool
    {
        $this->di['dbal']->executeStatement('CREATE TABLE IF NOT EXISTS service_mailcow (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT NOT NULL,
            username VARCHAR(64) NOT NULL,
            suspended TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uniq_service_mailcow_username (username),
            KEY idx_service_mailcow_client (client_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->di['dbal']->executeStatement("CREATE TABLE IF NOT EXISTS service_mailcow_domain (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            service_id BIGINT NOT NULL,
            domain VARCHAR(253) NOT NULL,
            token CHAR(32) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            active_domain VARCHAR(253) DEFAULT NULL,
            remote_created VARCHAR(32) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uniq_smd_service_domain (service_id, domain),
            UNIQUE KEY uniq_smd_active_domain (active_domain)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        return true;
    }

    /** As tabelas ligam clientes a domínios reais: só são apagadas se vazias. */
    public function uninstall(): bool
    {
        if ((int) $this->di['dbal']->fetchOne('SELECT COUNT(*) FROM service_mailcow') > 0) {
            throw new InformationException('Ainda há serviços mailcow. Exclua os pedidos antes de desinstalar.');
        }
        $this->di['dbal']->executeStatement('DROP TABLE IF EXISTS service_mailcow_domain');
        $this->di['dbal']->executeStatement('DROP TABLE IF EXISTS service_mailcow');

        return true;
    }

    // --- Carrinho e pedido ---

    public function clientSettableConfigKeys(): array
    {
        return ['period'];
    }

    public function attachOrderConfig(Product $product, array $data): array
    {
        $config = json_decode($product->getConfig() ?? '', true) ?? [];

        // O produto prevalece: limites nunca vêm da requisição.
        return array_merge($data, Plan::DEFAULTS, array_intersect_key($config, Plan::DEFAULTS));
    }

    public function validateOrderData(array &$data): bool
    {
        $this->guard(static fn (): Plan => Plan::fromConfig($data));

        return true;
    }

    // --- Ciclo de vida chamado pelo módulo Order ---

    public function create($order)
    {
        $now = date('Y-m-d H:i:s');
        $service = $this->di['db']->dispense(self::TABLE);
        $service->client_id = $order->client_id;
        // O sufixo evita colisão entre instalações que usem o mesmo mailcow.
        $service->username = 'fb-' . $order->id . '-' . bin2hex(random_bytes(4));
        $service->suspended = 0;
        $service->created_at = $now;
        $service->updated_at = $now;
        $this->di['db']->store($service);

        return $service;
    }

    public function activate($order, $service): bool
    {
        return $this->toggle($service, true);
    }

    /**
     * O Order volta o pedido suspenso para ativo na renovação sem chamar unsuspend.
     * Além disso, a primeira fatura de um pedido criado pela equipe chega como
     * renovação, antes de existir serviço: nesse caso ele é criado aqui.
     */
    public function renew($order, $service): bool
    {
        if (!$this->exists($service)) {
            $service = $this->create($order);
            $order->service_id = $service->id;
            $order->activated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($order);
        }

        return $this->toggle($service, true);
    }

    public function suspend($order, $service): bool
    {
        return $this->toggle($service, false);
    }

    public function unsuspend($order, $service): bool
    {
        return $this->toggle($service, true);
    }

    /** Cancelar só bloqueia: o cancelamento pode ser automático e não deve apagar e-mails. */
    public function cancel($order, $service): bool
    {
        return $this->toggle($service, false);
    }

    public function uncancel($order, $service): bool
    {
        return $this->toggle($service, true);
    }

    public function delete($order, $service): bool
    {
        if (!$this->exists($service)) {
            return true;
        }
        if ($this->domains($service) !== []) {
            $this->guard(fn () => $this->provisioner()->destroy((int) $service->id, $service->username));
        }
        $this->di['db']->trash($service);

        return true;
    }

    public function toApiArray($service, $deep = false, $identity = null): array
    {
        $config = $this->settings();

        return [
            'username' => $service->username,
            'suspended' => (bool) $service->suspended,
            'panel_url' => $config['api_url'],
            'limits' => $this->plan($service)->toArray(),
            'domains' => array_map(static fn (array $row): array => [
                'id' => $row['id'], 'domain' => $row['domain'], 'status' => $row['status'],
                'verify_host' => Provisioner::CHALLENGE_PREFIX . $row['domain'],
                'verify_value' => Provisioner::challenge($row['token']),
            ], $this->domains($service)),
        ];
    }

    // --- Operações das APIs ---

    public function addDomain($service, string $domain): string
    {
        return $this->guard(fn (): string => $this->provisioner()->addDomain((int) $service->id, $this->plan($service), $domain));
    }

    public function verifyDomain($service, int $id): bool
    {
        $this->guard(fn () => $this->provisioner()->verifyDomain((int) $service->id, $service->username, $this->plan($service), $id));

        return true;
    }

    public function removeDomain($service, int $id): bool
    {
        $this->guard(fn () => $this->provisioner()->removeDomain((int) $service->id, $service->username, $id));

        return true;
    }

    /** Endereço que abre o painel já conectado. Vale uma vez, por 30 segundos. */
    public function panelLogin($service): string
    {
        $token = $this->guard(fn (): string => $this->provisioner()->loginToken((int) $service->id, $service->username));

        return $this->settings()['api_url'] . '/domainadmin/mailbox?sso_token=' . rawurlencode($token);
    }

    /** @return array{username: string, password: string, url: string} */
    public function resetPanelPassword($service): array
    {
        $password = $this->guard(fn (): string => $this->provisioner()->resetPassword((int) $service->id, $service->username));

        return ['username' => $service->username, 'password' => $password, 'url' => $this->settings()['api_url']];
    }

    public function dnsRecords($service, int $id): array
    {
        return $this->guard(function () use ($service, $id): array {
            $row = $this->provisioner()->row((int) $service->id, $id);
            if ($row['status'] !== 'active') {
                throw new UserException('Verifique o domínio primeiro.');
            }

            return (new DnsGuide(new SystemResolver(), $this->settings()['mail_host']))->records($row['domain'], $this->api()->dkim($row['domain']));
        });
    }

    /** Mostra o que mudaria na zona do cliente, sem alterar nada. */
    public function previewDns($service, int $id, #[\SensitiveParameter] string $token): array
    {
        return $this->guard(function () use ($service, $id, $token): array {
            [$plan, , , $challenge] = $this->dnsPlan($service, $id, $token);
            $result = $plan->toArray();
            if ($challenge !== null) {
                array_unshift($result['changes'], ['action' => 'create', 'type' => 'TXT', 'host' => $challenge['host'], 'value' => $challenge['value'], 'before' => '', 'mx' => false]);
            }

            return $result;
        });
    }

    /**
     * Aplica o que a prévia mostrou. Em um domínio não verificado só publica o TXT
     * de posse e devolve "verify"; depois de verificar, a tela chama de novo.
     */
    public function applyDns($service, int $id, #[\SensitiveParameter] string $token, string $hash, bool $replaceMx): string
    {
        return $this->guard(function () use ($service, $id, $token, $hash, $replaceMx): string {
            [$plan, $cloudflare, $zoneId, $challenge, $active] = $this->dnsPlan($service, $id, $token);
            if (!hash_equals($plan->hash(), $hash)) {
                throw new UserException('Os registros do domínio mudaram desde a prévia. Veja a prévia de novo antes de aplicar.');
            }
            if (!$active) {
                $cloudflare->apply($zoneId, ['deletes' => [], 'patches' => [], 'posts' => $challenge === null ? [] : [DnsPlan::body($challenge)]]);

                return 'verify';
            }
            $cloudflare->apply($zoneId, $plan->operations($replaceMx));

            return 'done';
        });
    }

    public function applyPlan($service): int
    {
        return $this->guard(fn (): int => $this->provisioner()->applyPlan((int) $service->id, $service->username, $this->plan($service)));
    }

    public function testConnection(): string
    {
        return $this->guard(fn (): string => $this->api()->version());
    }

    // --- Configuração ---

    /** @return array{api_url: string, api_key: string, mail_host: string, reserved_domains: string, restart_sogo: bool} */
    public function settings(): array
    {
        $config = $this->di['mod_config']('servicemailcow');

        return [
            'api_url' => (string) ($config['api_url'] ?? ''),
            'api_key' => (string) ($config['api_key'] ?? ''),
            'mail_host' => (string) ($config['mail_host'] ?? ''),
            'reserved_domains' => (string) ($config['reserved_domains'] ?? ''),
            'restart_sogo' => (bool) ($config['restart_sogo'] ?? false),
        ];
    }

    public function saveSettings(array $data): bool
    {
        $current = $this->settings();
        $url = rtrim(trim((string) ($data['api_url'] ?? $current['api_url'])), '/');
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $local = $host === 'localhost' || str_ends_with($host, '.test');
        if ($host === '' || isset($parts['user']) || !empty($parts['path']) || isset($parts['query'])
            || !(($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && $local))) {
            throw new InformationException('Informe o endereço do mailcow com https:// e sem caminho.');
        }

        $newKey = trim((string) ($data['api_key'] ?? ''));
        if ($newKey === '' && $url !== $current['api_url'] && $current['api_key'] !== '') {
            throw new InformationException('Informe a chave novamente ao mudar o endereço do mailcow.');
        }
        $key = $newKey !== '' ? $newKey : $current['api_key'];
        if (!preg_match('/^[A-Za-z0-9-]+$/D', $key)) {
            throw new InformationException('Informe a chave da API do mailcow (letras, números e hífen).');
        }

        return $this->guard(function () use ($data, $url, $key): bool {
            $reserved = array_map(DomainName::normalize(...), $this->lines((string) ($data['reserved_domains'] ?? '')));

            return $this->di['mod_service']('extension')->setConfig([
                'ext' => 'mod_servicemailcow',
                'api_url' => $url,
                'api_key' => $key,
                'mail_host' => DomainName::normalize((string) ($data['mail_host'] ?? '')),
                'reserved_domains' => implode("\n", $reserved),
                'restart_sogo' => !empty($data['restart_sogo']),
            ]);
        });
    }

    // --- Internos ---

    private function toggle($service, bool $enabled): bool
    {
        if (!$this->exists($service)) {
            if (!$enabled) {
                return true; // nada a bloquear
            }

            throw new InformationException('O pedido não tem um serviço mailcow associado.');
        }
        if ($this->domains($service) !== []) {
            $this->guard(fn () => $this->provisioner()->setEnabled((int) $service->id, $service->username, $enabled));
        }
        $service->suspended = $enabled ? 0 : 1;
        $service->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($service);

        return true;
    }

    /** @return array{DnsPlan, CloudflareDns, string, array<string, mixed>|null, bool} */
    private function dnsPlan($service, int $id, #[\SensitiveParameter] string $token): array
    {
        $row = $this->provisioner()->row((int) $service->id, $id);
        $domain = $row['domain'];
        $active = $row['status'] === 'active';
        // A variável de ambiente existe para os testes; o cliente não tem como mudar o destino do token.
        $cloudflare = new CloudflareDns($this->di['http_client'], trim($token), getenv('SERVICEMAILCOW_CLOUDFLARE_API') ?: CloudflareDns::API);
        $zone = $cloudflare->zone($domain);
        $current = new ZoneResolver($cloudflare->records($zone['id']));
        // Antes da verificação o domínio não existe no mailcow e ainda não há chave.
        $dkim = $active ? $this->api()->dkim($domain)
            : ['dkim_selector' => 'dkim', 'pubkey' => '-', 'dkim_txt' => 'v=DKIM1 (chave gerada depois da verificação)'];
        $plan = new DnsPlan((new DnsGuide($current, $this->settings()['mail_host']))->records($domain, $dkim), $current, $zone['name']);

        $challenge = ['type' => 'TXT', 'host' => Provisioner::CHALLENGE_PREFIX . $domain, 'value' => Provisioner::challenge($row['token'])];
        if ($active || in_array($challenge['value'], $current->txt($challenge['host']), true)) {
            $challenge = null;
        }

        return [$plan, $cloudflare, $zone['id'], $challenge, $active];
    }

    private function exists($service): bool
    {
        return is_object($service) && (int) $service->id > 0;
    }

    private function domains($service): array
    {
        return (new DbalStore($this->di['dbal']))->all((int) $service->id);
    }

    private function plan($service): Plan
    {
        $config = $this->di['dbal']->fetchOne("SELECT config FROM client_order WHERE service_type = 'mailcow' AND service_id = ?", [(int) $service->id]);

        return $this->guard(static fn (): Plan => Plan::fromConfig(json_decode((string) $config, true) ?: []));
    }

    private function api(): ApiClient
    {
        $config = $this->settings();
        if ($config['api_url'] === '' || $config['api_key'] === '') {
            throw new MailcowException('O módulo mailcow ainda não foi configurado.');
        }

        return new ApiClient($this->di['http_client'], $config['api_url'], $config['api_key'], $this->di['cache']);
    }

    private function provisioner(): Provisioner
    {
        $config = $this->settings();

        return new Provisioner($this->api(), new DbalStore($this->di['dbal']), new SystemResolver(),
            [...$this->lines($config['reserved_domains']), $config['mail_host']], $config['restart_sogo']);
    }

    /** @return list<string> */
    private function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/[\s,;]+/', $text) ?: [])));
    }

    /** Converte erros internos em mensagens próprias para o FOSSBilling, sem expor detalhes ao cliente. */
    private function guard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UserException $e) {
            throw new InformationException($e->getMessage(), null, $e->getCode());
        } catch (MailcowException $e) {
            $this->di['logger']->error('servicemailcow: ' . $e->getMessage());

            throw new InformationException('O servidor de e-mail não concluiu a operação. Tente de novo; se persistir, fale com o suporte.');
        }
    }
}
