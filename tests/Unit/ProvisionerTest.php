<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Unit;

use Box\Mod\Servicemailcow\Mailcow\ApiClient;
use Box\Mod\Servicemailcow\Mailcow\MailcowException;
use Box\Mod\Servicemailcow\Mailcow\RejectedException;
use Box\Mod\Servicemailcow\Plan;
use Box\Mod\Servicemailcow\Provisioner;
use Box\Mod\Servicemailcow\UserException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Fake\FakeMailcow;
use Tests\Fake\FakeResolver;
use Tests\Fake\MemoryStore;

final class ProvisionerTest extends TestCase
{
    private const USER = 'fb-1-abc';

    private FakeMailcow $mailcow;
    private MemoryStore $store;
    private FakeResolver $dns;
    private Provisioner $provisioner;
    private Plan $plan;

    protected function setUp(): void
    {
        $this->mailcow = new FakeMailcow();
        $this->store = new MemoryStore();
        $this->dns = new FakeResolver();
        $this->plan = Plan::fromConfig(['max_domains' => 2]);
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $path = substr((string) parse_url($url, PHP_URL_PATH), strlen('/api/v1/'));
            $body = is_string($options['body'] ?? null) && $options['body'] !== '' ? json_decode($options['body'], true) : null;
            $data = $this->mailcow->handle($method, $path, $body);

            return new MockResponse($data === [] ? '{}' : json_encode($data));
        });
        $this->provisioner = new Provisioner(new ApiClient($http, 'https://mail.test', 'k'), $this->store, $this->dns, ['librecode.coop', 'mail.test']);
    }

    private function add(string $domain, int $service = 1): int
    {
        $this->provisioner->addDomain($service, $this->plan, $domain);
        $row = $this->store->rows[array_key_last($this->store->rows)];
        $this->dns->txt['_mail-verify.' . $domain][] = Provisioner::challenge($row['token']);

        return $row['id'];
    }

    private function activate(string $domain): int
    {
        $id = $this->add($domain);
        $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);

        return $id;
    }

    public function testNothingIsCreatedWithoutProofOfOwnership(): void
    {
        $id = $this->add('cliente.com');
        $this->dns->txt = ['_mail-verify.cliente.com' => ['mail-verify=errado']];

        try {
            $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);
            self::fail('Domínio aceito sem prova de posse');
        } catch (UserException) {
            self::assertSame([], $this->mailcow->calls);
        }
    }

    public function testVerifiedDomainIsCreatedWithPlanLimitsAndRestrictedAdmin(): void
    {
        $this->activate('cliente.com');

        self::assertSame(10240, $this->mailcow->domains['cliente.com']['quota']);
        self::assertSame('500/d', $this->mailcow->limits['cliente.com']);
        self::assertSame(['cliente.com'], $this->mailcow->links[self::USER]);
        self::assertSame(1, $this->mailcow->admins[self::USER]['active']);
        foreach (['ratelimit', 'alias_domains', 'unlimited_quota', 'extend_sender_acl', 'domain_relayhost', 'mailbox_relayhost'] as $forbidden) {
            self::assertNotContains($forbidden, $this->mailcow->acl[self::USER]);
        }
    }

    public function testAdminStaysInactiveWhenAclCannotBeRestricted(): void
    {
        $this->mailcow->fail['edit/da-acl'] = [['type' => 'danger', 'msg' => 'x']];
        $id = $this->add('cliente.com');

        try {
            $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);
            self::fail('Falha da ACL ignorada');
        } catch (RejectedException) {
            self::assertSame(0, $this->mailcow->admins[self::USER]['active']);
        }

        unset($this->mailcow->fail['edit/da-acl']);
        $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);
        self::assertSame(1, $this->mailcow->admins[self::USER]['active']);
    }

    public function testPanelLoginNeedsActiveDomainAndRestoresRestrictions(): void
    {
        try {
            $this->provisioner->loginToken(1, self::USER);
            self::fail('Acesso sem domínio');
        } catch (UserException) {
            self::assertSame([], $this->mailcow->tokens);
        }

        $this->activate('cliente.com');
        $this->mailcow->acl[self::USER] = ['ratelimit'];
        $token = $this->provisioner->loginToken(1, self::USER);
        self::assertNotContains('ratelimit', $this->mailcow->acl[self::USER]);
        self::assertSame([self::USER, null], [$this->mailcow->login($token), $this->mailcow->login($token)]);
    }

    public function testPreexistingDomainIsNeverAdopted(): void
    {
        $this->mailcow->put('alheio.com');
        $before = $this->mailcow->domains;
        $id = $this->add('alheio.com');

        try {
            $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);
            self::fail('Domínio alheio adotado');
        } catch (UserException) {
            self::assertSame('pending', $this->store->rows[$id]['status']);
        }
        $this->provisioner->removeDomain(1, self::USER, $id);
        self::assertSame($before, $this->mailcow->domains);
    }

    public function testReservedDomainsAndSubdomainsAreRefused(): void
    {
        foreach (['librecode.coop', 'x.librecode.coop', 'mail.test'] as $domain) {
            try {
                $this->provisioner->addDomain(1, $this->plan, $domain);
                self::fail($domain . ' aceito');
            } catch (UserException) {
            }
        }
        self::assertSame('naolibrecode.coop', $this->provisioner->addDomain(1, $this->plan, 'naolibrecode.coop'));
    }

    public function testDomainLimitAndDuplicates(): void
    {
        $this->add('a.com');
        try {
            $this->provisioner->addDomain(1, $this->plan, 'A.com.');
            self::fail('Duplicado aceito');
        } catch (UserException) {
        }
        $this->add('b.com');
        $this->expectException(UserException::class);
        $this->provisioner->addDomain(1, $this->plan, 'c.com');
    }

    public function testPendingClaimDoesNotBlockTheRealOwner(): void
    {
        $squatter = $this->add('cliente.com', 2);
        $this->dns->txt = [];
        $this->activate('cliente.com');
        $this->dns->txt['_mail-verify.cliente.com'][] = Provisioner::challenge($this->store->rows[$squatter]['token']);

        $this->expectException(UserException::class);
        $this->provisioner->verifyDomain(2, 'fb-2-xyz', $this->plan, $squatter);
    }

    public function testUnconfirmedCreationIsResumed(): void
    {
        $id = $this->add('cliente.com');
        $this->mailcow->fail['add/domain'] = ['resposta estranha'];
        try {
            $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);
            self::fail();
        } catch (MailcowException) {
            self::assertSame('provisioning', $this->store->rows[$id]['status']);
        }

        // A criação aconteceu apesar da resposta perdida.
        $this->mailcow->put('cliente.com', ['tags' => [self::USER]]);
        $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);
        self::assertSame('active', $this->store->rows[$id]['status']);
    }

    public function testRejectedCreationReleasesTheName(): void
    {
        $id = $this->add('cliente.com');
        $this->mailcow->fail['add/domain'] = [['type' => 'danger', 'msg' => 'x']];
        try {
            $this->provisioner->verifyDomain(1, self::USER, $this->plan, $id);
            self::fail();
        } catch (RejectedException) {
            self::assertSame('pending', $this->store->rows[$id]['status']);
        }
    }

    public function testSuspendAndResume(): void
    {
        $this->activate('a.com');
        $this->activate('b.com');
        // O cliente pode apagar a tag no painel; isso não pode impedir o bloqueio.
        $this->mailcow->domains['a.com']['tags'] = [];

        $this->provisioner->setEnabled(1, self::USER, false);
        self::assertSame([0, 0], array_column($this->mailcow->domains, 'active'));
        self::assertSame(0, $this->mailcow->admins[self::USER]['active']);

        $this->provisioner->setEnabled(1, self::USER, true);
        self::assertSame([1, 1], array_column($this->mailcow->domains, 'active'));
        self::assertSame(1, $this->mailcow->admins[self::USER]['active']);
        self::assertSame(['a.com', 'b.com'], $this->mailcow->links[self::USER]);
    }

    public function testDomainRecreatedByStaffIsLeftAlone(): void
    {
        $this->activate('a.com');
        unset($this->mailcow->domains['a.com']);
        $this->mailcow->put('a.com');

        $this->provisioner->setEnabled(1, self::USER, false);
        $this->provisioner->destroy(1, self::USER);
        self::assertSame(1, $this->mailcow->domains['a.com']['active']);
    }

    public function testRemovingLastDomainDoesNotOrphanTheAdmin(): void
    {
        $id = $this->activate('a.com');
        $this->provisioner->removeDomain(1, self::USER, $id);
        self::assertSame([], $this->mailcow->admins);

        $this->activate('a.com');
        self::assertSame(1, $this->mailcow->admins[self::USER]['active']);
    }

    public function testRemovingOneDomainKeepsTheOthers(): void
    {
        $id = $this->activate('a.com');
        $this->activate('b.com');
        $this->provisioner->removeDomain(1, self::USER, $id);
        self::assertSame(['b.com'], array_keys($this->mailcow->domains));
        self::assertSame(['b.com'], $this->mailcow->links[self::USER]);
    }

    public function testDestroyChangesNothingWhileMailboxesExist(): void
    {
        $this->activate('a.com');
        $this->activate('b.com');
        $this->mailcow->domains['b.com']['mboxes_in_domain'] = 1;
        $before = [$this->mailcow->domains, $this->mailcow->admins, $this->store->rows];
        try {
            $this->provisioner->destroy(1, self::USER);
            self::fail('Domínio com caixas removido');
        } catch (UserException) {
            self::assertSame($before, [$this->mailcow->domains, $this->mailcow->admins, $this->store->rows]);
        }

        $this->mailcow->domains['b.com']['mboxes_in_domain'] = 0;
        $this->provisioner->destroy(1, self::USER);
        self::assertSame([[], [], []], [$this->mailcow->domains, $this->mailcow->admins, $this->store->rows]);
    }

    public function testCannotTouchDomainOfAnotherService(): void
    {
        $id = $this->activate('a.com');
        $this->expectException(UserException::class);
        $this->provisioner->removeDomain(2, 'fb-2-xyz', $id);
    }

    public function testPasswordReset(): void
    {
        $this->activate('a.com');
        $password = $this->provisioner->resetPassword(1, self::USER);
        self::assertSame($password, $this->mailcow->admins[self::USER]['password']);
        self::assertMatchesRegularExpression('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^a-zA-Z\d]).{20,}$/', $password);
    }

    public function testApplyPlan(): void
    {
        $this->activate('a.com');
        $bigger = Plan::fromConfig(['domain_quota_mb' => 20480, 'rate_value' => 9, 'rate_frame' => 'h']);
        self::assertSame(1, $this->provisioner->applyPlan(1, self::USER, $bigger));
        self::assertSame(20480, $this->mailcow->domains['a.com']['quota']);
        self::assertSame('9/h', $this->mailcow->limits['a.com']);
    }
}
