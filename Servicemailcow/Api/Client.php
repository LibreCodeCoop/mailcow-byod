<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Api;

use Box\Mod\Order\Entity\Order;
use FOSSBilling\InformationException;
use FOSSBilling\Validation\Api\RequiredParams;

class Client extends \FOSSBilling\Api\AbstractApi
{
    #[RequiredParams(['order_id' => 'Informe o pedido', 'domain' => 'Informe o domínio'])]
    public function domain_add(array $data): string
    {
        return $this->getService()->addDomain($this->ownService($data), (string) $data['domain']);
    }

    #[RequiredParams(['order_id' => 'Informe o pedido', 'id' => 'Informe o domínio'])]
    public function domain_verify(array $data): bool
    {
        return $this->getService()->verifyDomain($this->ownService($data), (int) $data['id']);
    }

    #[RequiredParams(['order_id' => 'Informe o pedido', 'id' => 'Informe o domínio'])]
    public function domain_remove(array $data): bool
    {
        return $this->getService()->removeDomain($this->ownService($data), (int) $data['id']);
    }

    #[RequiredParams(['order_id' => 'Informe o pedido', 'id' => 'Informe o domínio'])]
    public function domain_records(array $data): array
    {
        return $this->getService()->dnsRecords($this->ownService($data), (int) $data['id']);
    }

    /** O token do Cloudflare é usado só nesta requisição e não é gravado. */
    #[RequiredParams(['order_id' => 'Informe o pedido', 'id' => 'Informe o domínio', 'token' => 'Informe o token do Cloudflare'])]
    public function dns_preview(#[\SensitiveParameter] array $data): array
    {
        return $this->getService()->previewDns($this->ownService($data), (int) $data['id'], $this->text($data['token']));
    }

    #[RequiredParams(['order_id' => 'Informe o pedido', 'id' => 'Informe o domínio', 'token' => 'Informe o token do Cloudflare', 'hash' => 'Veja a prévia antes de aplicar'])]
    public function dns_apply(#[\SensitiveParameter] array $data): string
    {
        return $this->getService()->applyDns($this->ownService($data), (int) $data['id'], $this->text($data['token']),
            $this->text($data['hash']), filter_var($data['replace_mx'] ?? false, FILTER_VALIDATE_BOOL));
    }

    #[RequiredParams(['order_id' => 'Informe o pedido'])]
    public function panel_password(array $data): array
    {
        return $this->getService()->resetPanelPassword($this->ownService($data));
    }

    #[RequiredParams(['order_id' => 'Informe o pedido'])]
    public function panel_login(array $data): string
    {
        return $this->getService()->panelLogin($this->ownService($data));
    }

    private function text(#[\SensitiveParameter] mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** O serviço do pedido, somente se for do cliente autenticado e estiver ativo. */
    private function ownService(array $data): object
    {
        $order = $this->getDi()['em']->getRepository(Order::class)->findOneBy([
            'id' => (int) $data['order_id'],
            'clientId' => $this->getIdentity()->id,
            'serviceType' => 'mailcow',
        ]);
        if (!$order instanceof Order) {
            throw new InformationException('Pedido não encontrado.');
        }
        $orders = $this->getDi()['mod_service']('order');
        $orders->assertOrderUsable($order);
        $service = $orders->getOrderService($order);
        if ($order->getStatus() !== Order::STATUS_ACTIVE || !is_object($service)) {
            throw new InformationException('O pedido não está ativo.');
        }

        return $service;
    }
}
