<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Fake;

/** Reproduz as regras da API do mailcow usadas pelo módulo (conferidas na versão instalada). */
final class FakeMailcow
{
    /** @var array<string, array<string, mixed>> */
    public array $domains = [];
    /** Tabela "admin": sobrevive à remoção dos domínios. @var array<string, array{password: string, active: int}> */
    public array $admins = [];
    /** Tabela "domain_admins". @var array<string, list<string>> */
    public array $links = [];
    /** @var array<string, list<string>> */
    public array $acl = [];
    /** @var array<string, string> */
    public array $limits = [];
    /** @var list<string> */
    public array $calls = [];
    /** @var array<string, array<mixed>> respostas forçadas por caminho */
    public array $fail = [];
    /** @var array<string, string> */
    public array $tokens = [];
    private int $clock = 0;

    /** @param array<mixed>|null $body */
    public function handle(string $method, string $path, ?array $body): array
    {
        $this->calls[] = $path;
        if (isset($this->fail[$path])) {
            return $this->fail[$path];
        }
        [$action, $type, $object] = explode('/', $path . '//');
        $attr = $body['attr'] ?? $body ?? [];
        $item = $body['items'][0] ?? $body[0] ?? null;

        return match ("$action/$type") {
            'get/status' => ['version' => 'fake'],
            'get/domain' => $this->domains[$object] ?? [],
            'get/dkim' => isset($this->domains[$object]) ? ['dkim_selector' => 'dkim', 'pubkey' => 'CHAVE', 'dkim_txt' => 'v=DKIM1;k=rsa;t=s;s=email;p=CHAVE'] : [],
            'get/domain-admin' => isset($this->links[$object]) ? ['username' => $object, 'active' => $this->admins[$object]['active'], 'selected_domains' => $this->links[$object]] : [],
            'add/domain' => $this->addDomain($attr),
            'edit/domain' => $this->editDomain($item, $attr),
            'delete/domain' => $this->deleteDomain($item),
            'edit/rl-domain' => $this->ok($this->limits[$item] = $attr['rl_value'] . '/' . $attr['rl_frame']),
            'add/sso' => $this->issueToken($attr['username'] ?? ''),
            'add/domain-admin' => $this->addAdmin($attr),
            'edit/domain-admin' => $this->editAdmin($item, $attr),
            'edit/da-acl' => $this->ok($this->acl[$item] = $attr['da_acl']),
            'delete/domain-admin' => $this->deleteAdmin($item),
            default => ['type' => 'error', 'msg' => 'route not found'],
        };
    }

    private function issueToken(string $user): array
    {
        if (!isset($this->links[$user])) {
            return $this->danger(['object_doesnt_exist', $user]);
        }
        $token = implode('-', str_split(strtoupper(bin2hex(random_bytes(15))), 6));
        $this->tokens[$token] = $user;

        return ['token' => $token];
    }

    /** O código vale uma vez e só para administrador ativo. */
    public function login(string $token): ?string
    {
        $user = $this->tokens[$token] ?? '';
        if (($this->admins[$user]['active'] ?? 0) !== 1) {
            return null;
        }
        unset($this->tokens[$token]);

        return $user;
    }

    private function addDomain(array $a): array
    {
        if (isset($this->domains[$a['domain']])) {
            return $this->danger(['domain_exists', $a['domain']]);
        }
        if ($a['defquota'] > $a['maxquota'] || $a['maxquota'] > $a['quota']) {
            return $this->danger('mailbox_quota_exceeds_domain_quota');
        }
        $this->put($a['domain'], ['tags' => $a['tags'], 'active' => (int) $a['active'], 'quota' => $a['quota'], 'mailboxes' => $a['mailboxes']]);
        $this->limits[$a['domain']] = $a['rl_value'] . '/' . $a['rl_frame'];

        return $this->ok();
    }

    public function put(string $domain, array $data = []): void
    {
        $this->domains[$domain] = $data + ['domain_name' => $domain, 'tags' => [], 'active' => 1, 'mboxes_in_domain' => 0,
            'created' => sprintf('2026-01-01 00:00:%02d', ++$this->clock)];
    }

    private function editDomain(string $domain, array $a): array
    {
        if (!isset($this->domains[$domain])) {
            return $this->danger('domain_invalid');
        }
        if (isset($a['active'])) {
            $a['active'] = (int) $a['active'];
        }
        unset($a['tags']);
        $this->domains[$domain] = $a + $this->domains[$domain];

        return $this->ok();
    }

    private function deleteDomain(string $domain): array
    {
        if (($this->domains[$domain]['mboxes_in_domain'] ?? 0) > 0) {
            return $this->danger(['domain_not_empty', $domain]);
        }
        unset($this->domains[$domain], $this->limits[$domain]);
        foreach ($this->links as $user => $domains) {
            $this->links[$user] = array_values(array_diff($domains, [$domain]));
            if ($this->links[$user] === []) {
                unset($this->links[$user]); // a linha em "admin" fica órfã
            }
        }

        return $this->ok();
    }

    private function addAdmin(array $a): array
    {
        if (isset($this->admins[$a['username']])) {
            return $this->danger(['object_exists', $a['username']]);
        }
        if ($a['password'] === '' || $a['password'] !== $a['password2']) {
            return $this->danger('password_mismatch');
        }
        $this->admins[$a['username']] = ['password' => $a['password'], 'active' => (int) $a['active']];
        $this->links[$a['username']] = $a['domains'];
        $this->acl[$a['username']] = ['ratelimit', 'domain_relayhost'];

        return $this->ok();
    }

    private function editAdmin(string $user, array $a): array
    {
        if (!isset($this->links[$user])) {
            return $this->danger('access_denied');
        }
        $this->links[$user] = $a['domains'];
        $this->admins[$user] = ['password' => $a['password'] ?: $this->admins[$user]['password'], 'active' => (int) $a['active']];

        return $this->ok();
    }

    private function deleteAdmin(string $user): array
    {
        if (!isset($this->links[$user])) {
            return $this->danger(['username_invalid', $user]);
        }
        unset($this->admins[$user], $this->links[$user], $this->acl[$user]);

        return $this->ok();
    }

    private function ok(mixed $ignored = null): array
    {
        return [['type' => 'success', 'msg' => 'ok']];
    }

    private function danger(string|array $message): array
    {
        return [['type' => 'danger', 'msg' => $message]];
    }
}
