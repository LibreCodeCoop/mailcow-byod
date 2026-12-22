<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow;

use Box\Mod\Servicemailcow\Domain\DomainName;
use Box\Mod\Servicemailcow\Domain\Resolver;
use Box\Mod\Servicemailcow\Domain\Store;
use Box\Mod\Servicemailcow\Mailcow\ApiClient;
use Box\Mod\Servicemailcow\Mailcow\MailcowException;
use Box\Mod\Servicemailcow\Mailcow\RejectedException;

/**
 * Regras entre o serviço vendido e o mailcow.
 *
 * O mailcow pode hospedar domínios que não são deste módulo. Por isso nenhuma
 * alteração é feita sem confirmar que o domínio remoto é o que criamos.
 */
final class Provisioner
{
    public const CHALLENGE_PREFIX = '_mail-verify.';

    /** @param list<string> $reserved domínios que nunca podem ser contratados */
    public function __construct(
        private readonly ApiClient $api,
        private readonly Store $store,
        private readonly Resolver $resolver,
        private readonly array $reserved = [],
        private readonly bool $restartSogo = false,
    ) {
    }

    public static function challenge(string $token): string
    {
        return 'mail-verify=' . $token;
    }

    public function addDomain(int $serviceId, Plan $plan, string $input): string
    {
        $domain = DomainName::normalize($input);
        if (DomainName::isReserved($domain, $this->reserved)) {
            throw new UserException('Este domínio não pode ser usado.');
        }

        return $this->store->locked($serviceId, function () use ($serviceId, $plan, $domain): string {
            $rows = $this->store->all($serviceId);
            if (in_array($domain, array_column($rows, 'domain'), true)) {
                throw new UserException('Este domínio já está na sua lista.');
            }
            if (count($rows) >= $plan->maxDomains) {
                throw new UserException("Seu plano permite até {$plan->maxDomains} domínio(s).");
            }
            $this->store->insert($serviceId, $domain, bin2hex(random_bytes(16)));

            return $domain;
        });
    }

    /** Confere o TXT e cria o domínio. Pode ser repetido com segurança após uma falha. */
    public function verifyDomain(int $serviceId, string $username, Plan $plan, int $domainId): void
    {
        $this->store->locked($serviceId, function () use ($serviceId, $username, $plan, $domainId): void {
            $row = $this->row($serviceId, $domainId);
            if ($row['status'] !== 'active') {
                $txt = array_map(trim(...), $this->resolver->txt(self::CHALLENGE_PREFIX . $row['domain']));
                if (!in_array(self::challenge($row['token']), $txt, true)) {
                    throw new UserException('O registro TXT de verificação ainda não foi encontrado. A propagação do DNS pode demorar.', UserException::DNS_PENDING);
                }
                if (!$this->store->claim($row['id'])) {
                    throw new UserException('Este domínio já está em uso em outro serviço.');
                }
                $this->create($row['id'], $row['domain'], $username, $plan);
            }
            $this->syncAdmin($username, $this->activeDomains($serviceId));
        });
    }

    public function removeDomain(int $serviceId, string $username, int $domainId): void
    {
        $this->store->locked($serviceId, function () use ($serviceId, $username, $domainId): void {
            $row = $this->row($serviceId, $domainId);
            $remote = $this->ownedRemote($row, $username);
            if ($remote !== null) {
                $this->assertEmpty($remote);
                $this->deleteRemote($row['domain'], $username, array_values(array_diff($this->activeDomains($serviceId), [$row['domain']])));
            }
            $this->store->delete($row['id']);
        });
    }

    /** Gera uma nova senha do painel. Ela é devolvida uma única vez e não é gravada. */
    public function resetPassword(int $serviceId, string $username): string
    {
        return $this->store->locked($serviceId, function () use ($serviceId, $username): string {
            $domains = $this->activeDomains($serviceId);
            if ($domains === []) {
                throw new UserException('Ative um domínio antes de gerar o acesso ao painel.');
            }
            $password = self::password();
            $this->syncAdmin($username, $domains, $password);

            return $password;
        });
    }

    /** Reaplica as permissões e devolve um código de acesso ao painel, de uso único. */
    public function loginToken(int $serviceId, string $username): string
    {
        return $this->store->locked($serviceId, function () use ($serviceId, $username): string {
            $domains = $this->activeDomains($serviceId);
            if ($domains === []) {
                throw new UserException('Ative um domínio antes de abrir o painel.');
            }
            $this->syncAdmin($username, $domains);

            return $this->api->loginToken($username);
        });
    }

    /** Bloqueia ou libera login, envio e recebimento. Nenhuma mensagem é apagada. */
    public function setEnabled(int $serviceId, string $username, bool $enabled): void
    {
        $this->store->locked($serviceId, function () use ($serviceId, $username, $enabled): void {
            $domains = [];
            foreach ($this->store->all($serviceId) as $row) {
                if ($this->ownedRemote($row, $username) !== null) {
                    $domains[] = $row['domain'];
                }
            }
            if ($domains === []) {
                return;
            }
            if (!$enabled && $this->api->domainAdmin($username) !== null) {
                $this->api->editDomainAdmin($username, $domains, false);
            }
            foreach ($domains as $domain) {
                $this->api->editDomain($domain, ['active' => $enabled ? '1' : '0']);
            }
            if ($enabled) {
                $this->syncAdmin($username, $domains);
            }
        });
    }

    /** Reaplica os limites, por exemplo depois de uma troca de plano. */
    public function applyPlan(int $serviceId, string $username, Plan $plan): int
    {
        return $this->store->locked($serviceId, function () use ($serviceId, $username, $plan): int {
            $count = 0;
            foreach ($this->store->all($serviceId) as $row) {
                if ($this->ownedRemote($row, $username) !== null) {
                    $this->api->editDomain($row['domain'], $plan->domainAttributes());
                    $this->api->limitDomain($row['domain'], $plan->rateValue, $plan->rateFrame);
                    ++$count;
                }
            }

            return $count;
        });
    }

    /** Remove tudo. Recusa antes de alterar qualquer coisa se ainda houver caixas. */
    public function destroy(int $serviceId, string $username): void
    {
        $this->store->locked($serviceId, function () use ($serviceId, $username): void {
            $rows = $this->store->all($serviceId);
            $remotes = [];
            foreach ($rows as $row) {
                $remote = $this->ownedRemote($row, $username);
                if ($remote !== null) {
                    $this->assertEmpty($remote);
                    $remotes[] = $row['domain'];
                }
            }
            foreach ($rows as $row) {
                if (in_array($row['domain'], $remotes, true)) {
                    $remotes = array_values(array_diff($remotes, [$row['domain']]));
                    $this->deleteRemote($row['domain'], $username, $remotes);
                }
                $this->store->delete($row['id']);
            }
        });
    }

    /** @return array<string, mixed> */
    public function row(int $serviceId, int $domainId): array
    {
        foreach ($this->store->all($serviceId) as $row) {
            if ($row['id'] === $domainId) {
                return $row;
            }
        }

        throw new UserException('Domínio não encontrado neste serviço.');
    }

    private function create(int $id, string $domain, string $username, Plan $plan): void
    {
        $remote = $this->api->domain($domain);
        if ($remote === null) {
            try {
                $this->api->addDomain($domain, $plan->domainAttributes() + [
                    'description' => $username, 'tags' => [$username], 'active' => '1',
                    'rl_value' => $plan->rateValue, 'rl_frame' => $plan->rateFrame,
                    'backupmx' => '0', 'relay_all_recipients' => '0', 'relay_unknown_only' => '0',
                    'restart_sogo' => $this->restartSogo ? '1' : '0',
                ]);
            } catch (RejectedException $e) {
                // Recusa parcial (ex.: DKIM) pode ter deixado o domínio criado.
                if ($this->api->domain($domain) === null) {
                    $this->store->release($id);
                }

                throw $e;
            }
            $remote = $this->api->domain($domain);
            if ($remote === null) {
                throw new MailcowException('O domínio não apareceu no mailcow após a criação.');
            }
        } elseif (!$this->isTagged($remote, $domain, $username)) {
            // Já existia por outro motivo: jamais adotar.
            $this->store->release($id);

            throw new UserException('Este domínio já existe no servidor de e-mail. Fale com o suporte.');
        }
        $this->store->activate($id, isset($remote['created']) ? (string) $remote['created'] : null);
    }

    /**
     * O domínio remoto, somente se for o que este serviço criou. A tag serve só
     * para criações sem confirmação, pois o cliente consegue apagá-la no painel;
     * depois disso a identidade é a data de criação.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private function ownedRemote(array $row, string $username): ?array
    {
        if ($row['status'] === 'pending') {
            return null;
        }
        $remote = $this->api->domain($row['domain']);
        if ($remote === null) {
            return null;
        }
        $owned = $row['status'] === 'active'
            ? ($remote['domain_name'] ?? null) === $row['domain'] && (string) ($remote['created'] ?? '') === (string) $row['remote_created']
            : $this->isTagged($remote, $row['domain'], $username);

        return $owned ? $remote : null;
    }

    /** @param array<string, mixed> $remote */
    private function isTagged(array $remote, string $domain, string $username): bool
    {
        // Para um domínio alias o mailcow devolve os dados do domínio de destino.
        return ($remote['domain_name'] ?? null) === $domain && in_array($username, (array) ($remote['tags'] ?? []), true);
    }

    /** @param array<string, mixed> $remote */
    private function assertEmpty(array $remote): void
    {
        if ((int) ($remote['mboxes_in_domain'] ?? 0) > 0) {
            throw new UserException("O domínio {$remote['domain_name']} ainda tem caixas de e-mail. Remova-as no painel antes.");
        }
    }

    /** @param list<string> $remaining */
    private function deleteRemote(string $domain, string $username, array $remaining): void
    {
        $admin = $this->api->domainAdmin($username);
        if ($admin !== null) {
            if ($remaining === []) {
                // Antes do domínio: sem nenhum domínio o mailcow não consegue mais
                // editar, remover nem recriar o administrador.
                $this->api->deleteDomainAdmin($username);
            } else {
                $this->api->editDomainAdmin($username, $remaining, (int) ($admin['active'] ?? 0) === 1);
            }
        }
        $this->api->deleteDomain($domain);
    }

    /** @return list<string> */
    private function activeDomains(int $serviceId): array
    {
        return array_values(array_column(array_filter($this->store->all($serviceId), static fn (array $r): bool => $r['status'] === 'active'), 'domain'));
    }

    /** @param list<string> $domains */
    private function syncAdmin(string $username, array $domains, #[\SensitiveParameter] ?string $password = null): void
    {
        if ($this->api->domainAdmin($username) === null) {
            $this->api->addDomainAdmin($username, $password ?? self::password(), $domains);
            $password = null;
        }
        $this->api->restrictDomainAdmin($username);
        $this->api->editDomainAdmin($username, $domains, true, $password);
    }

    private static function password(): string
    {
        // O sufixo garante as classes exigidas pela política de senha do mailcow.
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', 'xy'), '=') . '-aA7';
    }
}
