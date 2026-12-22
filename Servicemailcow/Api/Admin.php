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

class Admin extends \FOSSBilling\Api\AbstractApi
{
    /** Configuração sem revelar a chave da API. */
    public function settings_get(array $data = []): array
    {
        $this->checkPermissions('servicemailcow', 'manage_settings');
        $settings = $this->getService()->settings();
        $settings['has_key'] = $settings['api_key'] !== '';
        unset($settings['api_key']);

        return $settings;
    }

    public function settings_save(array $data): bool
    {
        $this->checkPermissions('servicemailcow', 'manage_settings');

        return $this->getService()->saveSettings($data);
    }

    public function connection_test(array $data = []): string
    {
        $this->checkPermissions('servicemailcow', 'manage_settings');

        return $this->getService()->testConnection();
    }

    #[RequiredParams(['order_id' => 'Informe o pedido'])]
    public function plan_apply(array $data): int
    {
        $this->checkPermissions('servicemailcow', 'manage');
        $order = $this->getDi()['em']->getRepository(Order::class)->findOneBy(['id' => (int) $data['order_id'], 'serviceType' => 'mailcow']);
        $service = $order instanceof Order ? $this->getDi()['mod_service']('order')->getOrderService($order) : null;
        if (!is_object($service)) {
            throw new InformationException('Serviço não encontrado.');
        }

        return $this->getService()->applyPlan($service);
    }
}
